<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\OrderCompensationStore;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Payments\Compensation;
use PaxofiCloud\Application\Payments\CompensationOutcome;
use PaxofiCloud\Application\Payments\OrderCompensations;
use PaxofiCloud\Application\Payments\RefundCustomerNotice;
use PaxofiCloud\Application\Payments\RefundOutcome;
use PaxofiCloud\Application\Payments\RefundStaffNotices;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\RefundDestination;
use PaxofiCloud\Domain\Payments\RefundReason;
use PaxofiCloud\Domain\Payments\RefundState;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedProvisioningAlertStore;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PaxofiCloud\Tests\Support\StubRefundStore;
use PHPUnit\Framework\TestCase;

/** Automatic refund of undelivered lines (THREAT-MODEL-PROVISIONING.md PV-33 to PV-40). The money rules are in CompensationIntegrationTest. */
final class OrderCompensationsTest extends TestCase
{
    private const string ORDER = 'cccccccccccccccccccccccccccccccc';
    private const string ACCOUNT = 'dddddddddddddddddddddddddddddddd';
    private const string REFUND = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

    private ScriptedCompensationStore $store;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private RecordingLogger $logger;
    private OrderCompensations $compensations;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(str_repeat('b', 32), 'active', StaffRole::Billing);
        $directory->profiles[str_repeat('b', 32)] = ['email' => 'billing@paxofi.example', 'full_name' => 'Bola Ade'];
        $refunds = new StubRefundStore();
        $this->store = new ScriptedCompensationStore();
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $this->logger = new RecordingLogger();
        $this->compensations = new OrderCompensations(
            $this->store,
            AuditFixtures::trail($this->audit),
            new MutableClock(new \DateTimeImmutable('2026-12-11T10:00:00Z')),
            $this->logger,
            new RefundStaffNotices($refunds, $directory, $this->outbox, $this->logger),
            new RefundCustomerNotice($refunds, $this->outbox, $this->logger),
        );
    }

    private static function refund(RefundState $state, bool $needsApproval, ?string $creditNote): RefundOutcome
    {
        return new RefundOutcome(
            self::REFUND,
            self::ACCOUNT,
            $state,
            $needsApproval,
            Money::of(1_075_000, 'NGN'),
            RefundDestination::Gateway,
            RefundReason::ProvisioningFailed,
            null,
            $creditNote === null ? null : str_repeat('f', 32),
            $creditNote,
        );
    }

    public function testAnApprovedRefundIsRecordedAsTheSystemAndTheCustomerIsEmailed(): void
    {
        $this->store->results[self::ORDER] = new Compensation(self::ORDER, self::ACCOUNT, CompensationOutcome::Requested, null, self::refund(RefundState::Approved, false, 'CN-2026-000007'));

        self::assertSame(1, $this->compensations->runOnce());

        self::assertSame(
            [AuditEventType::PROVISIONING_COMPENSATED, AuditEventType::REFUND_REQUESTED, AuditEventType::REFUND_APPROVED, AuditEventType::CREDIT_NOTE_ISSUED],
            $this->audit->types(),
        );
        foreach ($this->audit->events as $event) {
            self::assertSame('system', $event->details['actor']);
            self::assertSame(self::ACCOUNT, $event->accountId);
        }
        $compensated = $this->audit->events[0]->details;
        self::assertSame(['actor' => 'system', 'order' => self::ORDER, 'outcome' => 'requested', 'refund' => self::REFUND, 'amount_minor' => 1_075_000, 'currency' => 'ngn'], $compensated);
        self::assertSame('provisioning_failed', $this->audit->events[1]->details['reason']);

        $templates = array_column($this->outbox->queued, 'template', 'to');
        self::assertSame(EmailTemplates::REFUND_APPROVED, $templates['owner@example.ng'] ?? null, 'the customer hears with the credit note');
        self::assertArrayHasKey('billing@paxofi.example', $templates, 'billing hears too');
        $customer = array_values(array_filter($this->outbox->queued, static fn (array $q): bool => $q['to'] === 'owner@example.ng'))[0];
        self::assertSame('CN-2026-000007', $customer['parameters']['credit_note']);
        $billing = array_values(array_filter($this->outbox->queued, static fn (array $q): bool => $q['to'] === 'billing@paxofi.example'))[0];
        self::assertSame('requested', $billing['parameters']['event']);
        self::assertSame('', $billing['parameters']['actor_name'], 'no staff member asked for it');
        self::assertSame('1', $billing['parameters']['automatic']);
    }

    public function testARefundWaitingForApprovalTellsStaffButNotTheCustomerYet(): void
    {
        $this->store->results[self::ORDER] = new Compensation(self::ORDER, self::ACCOUNT, CompensationOutcome::Requested, null, self::refund(RefundState::PendingApproval, true, null));

        self::assertSame(1, $this->compensations->runOnce());

        self::assertSame([AuditEventType::PROVISIONING_COMPENSATED, AuditEventType::REFUND_REQUESTED], $this->audit->types());
        self::assertSame(['billing@paxofi.example'], array_column($this->outbox->queued, 'to'));
        self::assertSame('awaiting_approval', $this->outbox->queued[0]['parameters']['event']);
    }

    public function testAnOrderForStaffIsAuditedAndLoggedWithoutMoney(): void
    {
        $this->store->results[self::ORDER] = new Compensation(self::ORDER, self::ACCOUNT, CompensationOutcome::NeedsStaff, Compensation::REFUND_EXISTS);

        self::assertSame(1, $this->compensations->runOnce());

        self::assertSame([AuditEventType::PROVISIONING_COMPENSATED], $this->audit->types());
        self::assertSame(['actor' => 'system', 'order' => self::ORDER, 'outcome' => 'needs_staff', 'code' => 'refund_exists'], $this->audit->events[0]->details);
        self::assertSame([], $this->outbox->queued);
        self::assertSame('compensation.needs_staff', $this->logger->records[0]['message'] ?? null);
    }

    /** Provisioning PV-41 b, PV-42 b: Billing hears about a compensation that needs staff. */
    public function testAnOrderForStaffAlertsBilling(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(str_repeat('b', 32), 'active', StaffRole::Billing);
        $directory->profiles[str_repeat('b', 32)] = ['email' => 'billing@paxofi.example', 'full_name' => 'Bola Ade'];
        $numbers = new FixedProvisioningAlertStore();
        $numbers->numbers[self::ORDER] = 'PXO-2026-000007';
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-11T10:00:00Z'));
        $refunds = new StubRefundStore();
        $compensations = new OrderCompensations(
            $this->store,
            AuditFixtures::trail($this->audit),
            $clock,
            $this->logger,
            new RefundStaffNotices($refunds, $directory, $this->outbox, $this->logger),
            new RefundCustomerNotice($refunds, $this->outbox, $this->logger),
            new ProvisioningStaffAlerts($numbers, $directory, $this->outbox, new InMemoryRedis(), new ScriptedRateLimiter(), AuditFixtures::trail($this->audit), $clock, $this->logger),
        );
        $this->store->results[self::ORDER] = new Compensation(self::ORDER, self::ACCOUNT, CompensationOutcome::NeedsStaff, Compensation::REFUND_EXISTS);

        self::assertSame(1, $compensations->runOnce());

        self::assertSame([AuditEventType::PROVISIONING_COMPENSATED, AuditEventType::PROVISIONING_STAFF_ALERT], $this->audit->types());
        self::assertSame(['billing@paxofi.example'], array_column($this->outbox->queued, 'to'));
        self::assertSame(['compensation', 'PXO-2026-000007', 'refund_exists'], [
            $this->outbox->queued[0]['parameters']['alert'],
            $this->outbox->queued[0]['parameters']['order'],
            $this->outbox->queued[0]['parameters']['code'],
        ]);
    }

    public function testAnOrderAlreadyCompensatedOrNoLongerDueRecordsNothing(): void
    {
        $this->store->results[self::ORDER] = new Compensation(self::ORDER, self::ACCOUNT, CompensationOutcome::NothingLeft, created: false);
        $this->store->results[str_repeat('1', 32)] = null;

        self::assertSame(0, $this->compensations->runOnce());

        self::assertSame([], $this->audit->types());
        self::assertSame([], $this->outbox->queued);
    }

    public function testAFailingOrderDoesNotStopTheOthers(): void
    {
        $this->store->results[str_repeat('1', 32)] = new \RuntimeException('deadlock');
        $this->store->results[self::ORDER] = new Compensation(self::ORDER, self::ACCOUNT, CompensationOutcome::NothingLeft);

        self::assertSame(1, $this->compensations->runOnce());

        self::assertSame('compensation.failed', $this->logger->records[0]['message']);
        self::assertSame(['order' => str_repeat('1', 32), 'error' => \RuntimeException::class], $this->logger->records[0]['context']);
        self::assertSame([AuditEventType::PROVISIONING_COMPENSATED], $this->audit->types());
    }

    public function testEachPassTakesAFewOrdersWithAFreshRefundId(): void
    {
        self::assertSame(0, $this->compensations->runOnce());
        self::assertSame(OrderCompensations::BATCH, $this->store->limit);

        $this->store->results[self::ORDER] = new Compensation(self::ORDER, self::ACCOUNT, CompensationOutcome::NothingLeft);
        $this->compensations->runOnce();
        $this->compensations->runOnce();
        self::assertCount(2, $this->store->refundIds);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $this->store->refundIds[0]);
        self::assertNotSame($this->store->refundIds[0], $this->store->refundIds[1]);
    }
}

final class ScriptedCompensationStore implements OrderCompensationStore
{
    /** @var array<string, Compensation|\Throwable|null> by order id, in the order they are due */
    public array $results = [];
    public int $limit = 0;
    /** @var list<string> */
    public array $refundIds = [];

    public function dueForCompensation(int $limit): array
    {
        $this->limit = $limit;

        return array_slice(array_map('strval', array_keys($this->results)), 0, $limit);
    }

    public function compensate(string $orderId, string $refundId, \DateTimeImmutable $now): ?Compensation
    {
        $this->refundIds[] = $refundId;
        $result = $this->results[$orderId] ?? null;
        if ($result instanceof \Throwable) {
            throw $result;
        }

        return $result;
    }
}
