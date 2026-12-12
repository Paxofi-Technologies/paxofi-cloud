<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Provisioning\FraudRelease;
use PaxofiCloud\Application\Provisioning\FraudReleaseRefused;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryProvisioningJobStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Releasing an order held for fraud review (THREAT-MODEL-PROVISIONING.md §4.7, PV-60 to PV-64; PV-T38, PV-T42). */
final class FraudReleaseTest extends TestCase
{
    private const string OPERATOR = 'b1000000000000000000000000000001';
    private const string BILLING = 'b2000000000000000000000000000002';
    private const string ORDER = 'c1000000000000000000000000000001';
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string GOOD_CODE = '123456';

    private InMemoryProvisioningJobStore $jobs;
    private InMemoryAuditLog $audit;
    private ScriptedRateLimiter $limiter;
    /** @var list<string> */
    private array $codesChecked = [];

    protected function setUp(): void
    {
        $this->jobs = new InMemoryProvisioningJobStore();
        $this->jobs->paid(self::ORDER, [1 => 'domain_register', 2 => 'domain_register'], flagged: true);
        $this->jobs->orders[self::ORDER] = ['account' => self::ACCOUNT] + $this->jobs->orders[self::ORDER];
        $this->jobs->start(self::ORDER, new \DateTimeImmutable('2026-12-12T08:00:00Z'));
        $this->audit = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
    }

    private function service(): FraudRelease
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::OPERATOR, 'active', StaffRole::ProvisioningOperator);
        $directory->add(self::BILLING, 'active', StaffRole::Billing);
        $trail = AuditFixtures::trail($this->audit);

        return new FraudRelease(
            new StaffAuthorizer($directory, $trail),
            $this->jobs,
            $this->limiter,
            function (string $staffId, string $code, ClientContext $client): bool {
                $this->codesChecked[] = $code;

                return $code === self::GOOD_CODE;
            },
            new FixedClock(new \DateTimeImmutable('2026-12-12T09:00:00Z')),
            $trail,
        );
    }

    /** @param array<string, mixed> $overrides */
    private function release(array $overrides = [], string $staffId = self::OPERATOR): int
    {
        return $this->service()->release($staffId, AuditFixtures::client(), [...['order_id' => self::ORDER, 'reason' => 'customer_confirmed', 'code' => self::GOOD_CODE], ...$overrides]);
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (FraudReleaseRefused $e) {
            return $e->reason;
        }
        self::fail('Expected a refusal.');
    }

    /** @return list<\PaxofiCloud\Application\Audit\AuditEvent> */
    private function events(string $type): array
    {
        return array_values(array_filter($this->audit->events, static fn ($e): bool => $e->type === $type));
    }

    public function testAReleaseStartsTheHeldOrderAndIsAudited(): void
    {
        self::assertSame(OrderStatus::FraudReview, $this->jobs->orders[self::ORDER]['status']);
        self::assertSame([], $this->jobs->jobs, 'PV-3: nothing while held');

        self::assertSame(2, $this->release());

        self::assertSame(OrderStatus::Fulfilling, $this->jobs->orders[self::ORDER]['status']);
        self::assertSame([JobState::Queued, JobState::Queued], array_column($this->jobs->jobs, 'state'));
        $released = $this->events(AuditEventType::ORDER_FRAUD_RELEASED);
        self::assertCount(1, $released);
        self::assertSame(['actor' => self::OPERATOR, 'order' => self::ORDER, 'reason' => 'customer_confirmed', 'jobs' => 2], $released[0]->details);
        self::assertSame(self::ACCOUNT, $released[0]->accountId);
    }

    public function testASecondReleaseIsRefusedAndAddsNoJobs(): void
    {
        // PV-T40: the order is no longer held.
        $this->release();
        self::assertSame(FraudReleaseRefused::NOT_HELD, $this->refusal(fn () => $this->release()));
        self::assertCount(2, $this->jobs->jobs);
        $refused = $this->events(AuditEventType::ORDER_FRAUD_RELEASE_REFUSED);
        self::assertSame(['actor' => self::OPERATOR, 'reason' => 'not_held', 'order' => self::ORDER], $refused[0]->details);
        self::assertSame(self::ACCOUNT, $refused[0]->accountId);
    }

    public function testAnOrderWithAnOpenRefundOrAnUnpaidInvoiceStaysHeld(): void
    {
        // PV-61, PV-T39: a rejection refund on its way blocks the release.
        $this->jobs->orders[self::ORDER] = ['open_refund' => true] + $this->jobs->orders[self::ORDER];
        self::assertSame(FraudReleaseRefused::REFUND_OPEN, $this->refusal(fn () => $this->release()));
        $this->jobs->orders[self::ORDER] = ['open_refund' => false] + $this->jobs->orders[self::ORDER];
        $this->jobs->orders[self::ORDER] = ['invoice_paid' => false] + $this->jobs->orders[self::ORDER];
        self::assertSame(FraudReleaseRefused::NOT_PAID, $this->refusal(fn () => $this->release()));

        self::assertSame(OrderStatus::FraudReview, $this->jobs->orders[self::ORDER]['status']);
        self::assertSame([], $this->jobs->jobs);
    }

    public function testAnUnknownOrderIsNotFound(): void
    {
        self::assertSame(FraudReleaseRefused::NOT_FOUND, $this->refusal(fn () => $this->release(['order_id' => 'f0000000000000000000000000000000'])));
        self::assertNull($this->events(AuditEventType::ORDER_FRAUD_RELEASE_REFUSED)[0]->accountId);
    }

    public function testMembersWithoutTheProvisioningRoleAreRefusedBeforeAnything(): void
    {
        try {
            $this->release(staffId: self::BILLING);
            self::fail('Expected a permission refusal.');
        } catch (StaffPermissionDenied) {
        }
        self::assertSame(OrderStatus::FraudReview, $this->jobs->orders[self::ORDER]['status']);
        self::assertSame([], $this->codesChecked);
    }

    public function testAWrongCodeChangesNothingAndIsAudited(): void
    {
        self::assertSame(FraudReleaseRefused::STEP_UP, $this->refusal(fn () => $this->release(['code' => '000000'])));
        self::assertSame(OrderStatus::FraudReview, $this->jobs->orders[self::ORDER]['status']);
        self::assertSame(['actor' => self::OPERATOR, 'reason' => 'step_up_failed', 'order' => self::ORDER], $this->events(AuditEventType::ORDER_FRAUD_RELEASE_REFUSED)[0]->details);
    }

    public function testAMalformedRequestNeverSpendsACode(): void
    {
        foreach ([['reason' => 'because'], ['reason' => 7], ['order_id' => 'nope'], ['extra' => 'x']] as $overrides) {
            self::assertSame(FraudReleaseRefused::INVALID, $this->refusal(fn () => $this->release($overrides)));
        }
        self::assertSame([], $this->codesChecked);
        self::assertSame(['actor' => self::OPERATOR, 'reason' => 'invalid'], $this->events(AuditEventType::ORDER_FRAUD_RELEASE_REFUSED)[0]->details);
    }

    public function testReleasesAndCodeTriesAreLimitedPerMember(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(FraudReleaseRefused::STEP_UP, $this->refusal(fn () => $this->release(['code' => '000000'])));
        }
        self::assertSame(FraudReleaseRefused::THROTTLED, $this->refusal(fn () => $this->release()));
        self::assertCount(5, $this->codesChecked, 'the sixth try within 15 minutes is not checked');

        $this->limiter->hits = ['staff:fraud_release:' . self::OPERATOR => FraudRelease::RELEASES_PER_HOUR];
        self::assertSame(FraudReleaseRefused::THROTTLED, $this->refusal(fn () => $this->release()));
    }

    public function testTheReasonsAreTheFixedList(): void
    {
        self::assertSame(['customer_confirmed', 'payment_confirmed', 'known_customer', 'other'], array_column(FraudRelease::reasons(), 'code'));
    }
}
