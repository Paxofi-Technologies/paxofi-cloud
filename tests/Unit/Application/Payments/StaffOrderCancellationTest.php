<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Payments\StaffCancelRefused;
use PaxofiCloud\Application\Payments\StaffOrderCancellation;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryInvoiceExpiryStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Staff cancel an unpaid order (THREAT-MODEL-PAYMENTS.md §14, SC-1 to SC-3, PT-73 to PT-76). */
final class StaffOrderCancellationTest extends TestCase
{
    private const string BILLING = 'b1000000000000000000000000000001';
    private const string SUPPORT = 'b2000000000000000000000000000002';
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string ORDER = 'c1000000000000000000000000000001';
    private const string INVOICE = 'd1000000000000000000000000000001';
    private const string GOOD_CODE = '123456';

    private InMemoryInvoiceExpiryStore $orders;
    private InMemoryAuditLog $audit;
    private ScriptedRateLimiter $limiter;
    private RecordingOutbox $outbox;
    private RecordingLogger $logger;
    /** @var list<string> */
    private array $codesChecked = [];

    protected function setUp(): void
    {
        $this->orders = new InMemoryInvoiceExpiryStore();
        $this->orders->add(self::INVOICE, self::ORDER, self::ACCOUNT, new \DateTimeImmutable('2026-12-13T10:00:00Z'));
        $this->orders->contexts[self::ORDER] = [
            'account_id' => self::ACCOUNT,
            'order_number' => 'PXO-2026-000009',
            'invoice_number' => 'PXC-2026-000009',
            'owner_email' => 'owner@example.test',
            'owner_name' => 'Ada Obi',
        ];
        $this->audit = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
        $this->outbox = new RecordingOutbox();
        $this->logger = new RecordingLogger();
    }

    private function service(): StaffOrderCancellation
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::BILLING, 'active', StaffRole::Billing);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $trail = AuditFixtures::trail($this->audit);

        return new StaffOrderCancellation(
            new StaffAuthorizer($directory, $trail),
            $this->orders,
            $this->limiter,
            function (string $staffId, string $code, ClientContext $client): bool {
                $this->codesChecked[] = $code;

                return $code === self::GOOD_CODE;
            },
            new FixedClock(new \DateTimeImmutable('2026-12-10T18:00:00Z')),
            $trail,
            $this->outbox,
            $this->logger,
        );
    }

    /** @param array<string, mixed> $overrides */
    private function cancel(string $staffId = self::BILLING, array $overrides = []): void
    {
        $this->service()->cancel($staffId, AuditFixtures::client(), [...['order_id' => self::ORDER, 'reason' => 'duplicate_order', 'code' => self::GOOD_CODE], ...$overrides]);
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (StaffCancelRefused $e) {
            return $e->reason;
        }
        self::fail('Expected a refusal.');
    }

    public function testBillingCancelsAnUnpaidOrderTheCustomersWayAuditedWithTheReason(): void
    {
        $this->cancel();

        self::assertSame('cancelled', $this->orders->invoices[self::INVOICE]['status']);
        self::assertSame([self::INVOICE], $this->orders->reversed, 'the issue entry is reversed (SC-1)');
        $cancelled = array_values(array_filter($this->audit->events, static fn ($e): bool => $e->type === AuditEventType::ORDER_CANCELLED));
        self::assertCount(1, $cancelled);
        self::assertSame(['actor' => self::BILLING, 'order' => self::ORDER, 'reason' => 'duplicate_order'], $cancelled[0]->details);
        self::assertSame(self::ACCOUNT, $cancelled[0]->accountId);
    }

    public function testTheOwnerIsEmailedWithoutTheStaffReason(): void
    {
        $this->cancel(overrides: ['reason' => 'suspected_fraud']);

        self::assertCount(1, $this->outbox->queued);
        self::assertSame('owner@example.test', $this->outbox->queued[0]['to']);
        self::assertSame(EmailTemplates::ORDER_CANCELLED_BY_STAFF, $this->outbox->queued[0]['template']);
        self::assertSame(['name' => 'Ada Obi', 'order' => 'PXO-2026-000009', 'invoice' => 'PXC-2026-000009'], $this->outbox->queued[0]['parameters'], 'no reason reaches the customer (PT-76)');
    }

    public function testStaffWithoutRefundIssueAreRefusedBeforeAnything(): void
    {
        try {
            $this->cancel(self::SUPPORT);
            self::fail('Expected a permission refusal.');
        } catch (StaffPermissionDenied) {
        }
        self::assertSame('unpaid', $this->orders->invoices[self::INVOICE]['status']);
        self::assertSame([], $this->codesChecked);
    }

    public function testAWrongCodeCancelsNothing(): void
    {
        self::assertSame(StaffCancelRefused::STEP_UP, $this->refusal(fn () => $this->cancel(overrides: ['code' => '000000'])));
        self::assertSame('unpaid', $this->orders->invoices[self::INVOICE]['status']);
        self::assertSame([], $this->outbox->queued);
        self::assertContains(AuditEventType::ORDER_CANCEL_REFUSED, $this->audit->types());
    }

    public function testAMalformedRequestNeverSpendsACode(): void
    {
        foreach ([['reason' => 'because'], ['order_id' => 'nope'], ['extra' => 'x']] as $overrides) {
            self::assertSame(StaffCancelRefused::INVALID, $this->refusal(fn () => $this->cancel(overrides: $overrides)));
        }
        self::assertSame([], $this->codesChecked);
    }

    public function testAPaymentOnItsWayOrAPaidInvoiceIsNeverCancelled(): void
    {
        $this->orders->invoices[self::INVOICE]['open'] = true;
        self::assertSame(StaffCancelRefused::PAYMENT_IN_PROGRESS, $this->refusal(fn () => $this->cancel()));

        $this->orders->add(self::INVOICE, self::ORDER, self::ACCOUNT, new \DateTimeImmutable('2026-12-13T10:00:00Z'));
        $this->orders->paidConcurrently = self::INVOICE;
        self::assertSame(StaffCancelRefused::NOT_CANCELLABLE, $this->refusal(fn () => $this->cancel()));
        self::assertSame([], $this->orders->reversed);
        self::assertSame([], $this->outbox->queued);
    }

    public function testAnUnknownOrderIsNotFound(): void
    {
        self::assertSame(StaffCancelRefused::NOT_FOUND, $this->refusal(fn () => $this->cancel(overrides: ['order_id' => 'f0000000000000000000000000000000'])));
    }

    public function testCancelsAndCodeTriesAreLimitedPerMember(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(StaffCancelRefused::STEP_UP, $this->refusal(fn () => $this->cancel(overrides: ['code' => '000000'])));
        }
        self::assertSame(StaffCancelRefused::THROTTLED, $this->refusal(fn () => $this->cancel()));
        self::assertCount(5, $this->codesChecked, 'the sixth try within 15 minutes is not checked');
    }

    public function testAFailedEmailDoesNotUndoTheCancel(): void
    {
        $this->orders->contexts[self::ORDER]['owner_email'] = null;
        $this->cancel();

        self::assertSame('cancelled', $this->orders->invoices[self::INVOICE]['status']);
        self::assertSame([], $this->outbox->queued);
        self::assertNotSame([], $this->logger->records);
    }
}
