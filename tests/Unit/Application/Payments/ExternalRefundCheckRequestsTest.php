<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\ExternalRefundStore;
use PaxofiCloud\Application\Payments\ExternalRefundCheck;
use PaxofiCloud\Application\Payments\ExternalRefundCheckRequests;
use PaxofiCloud\Application\Payments\ExternalRefundCheckThrottled;
use PaxofiCloud\Application\Payments\GatewayRefund;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** "Check the gateway for refunds" (payments §13.3, ER-7, PT-70, PT-71). */
final class ExternalRefundCheckRequestsTest extends TestCase
{
    private const string FINANCE = 'f0000000000000000000000000000000';
    private const string SUPPORT = 'b0000000000000000000000000000000';
    private const string REFERENCE = 'PXC-01JF0000000000000000000000';
    private const string ATTEMPT = 'a0000000000000000000000000000001';
    private const string ACCOUNT = 'c0000000000000000000000000000001';

    private InMemoryAuditLog $audit;
    private ScriptedRateLimiter $limiter;
    private RequestStore $store;
    private ExternalRefundCheckRequests $requests;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::FINANCE, 'active', StaffRole::Finance);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $this->audit = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
        $this->store = new RequestStore();
        $trail = AuditFixtures::trail($this->audit);
        $this->requests = new ExternalRefundCheckRequests($this->store, new StaffAuthorizer($directory, $trail), $this->limiter, $trail, new FixedClock(new \DateTimeImmutable('2026-12-10T16:30:00Z')));
    }

    public function testFinanceQueuesACheckAndItIsAudited(): void
    {
        self::assertSame('queued', $this->requests->request(self::FINANCE, self::REFERENCE, AuditFixtures::client()));

        self::assertSame([self::REFERENCE], $this->store->requested, 'the web tier only makes the check due; it calls no gateway');
        self::assertSame([AuditEventType::REFUND_EXTERNAL_CHECK_REQUESTED], $this->audit->types());
        self::assertSame(['actor' => self::FINANCE, 'payment' => self::ATTEMPT], $this->audit->events[0]->details);
        self::assertSame(self::ACCOUNT, $this->audit->events[0]->accountId);
    }

    public function testStaffWithoutRefundIssueAreRefused(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        try {
            $this->requests->request(self::SUPPORT, self::REFERENCE, AuditFixtures::client());
        } finally {
            self::assertSame([], $this->store->requested);
        }
    }

    public function testUnknownMalformedAndIneligiblePaymentsAreRefusedWithoutAnAuditEntry(): void
    {
        self::assertSame('not_found', $this->requests->request(self::FINANCE, 'nope', AuditFixtures::client()));
        self::assertSame([], $this->store->requested, 'a malformed reference never reaches the store');

        $this->store->answer = 'not_found';
        self::assertSame('not_found', $this->requests->request(self::FINANCE, self::REFERENCE, AuditFixtures::client()));
        $this->store->answer = 'not_eligible';
        self::assertSame('not_eligible', $this->requests->request(self::FINANCE, self::REFERENCE, AuditFixtures::client()));
        self::assertSame([], $this->audit->types());
    }

    public function testTheTwentyFirstRequestInAnHourIsThrottled(): void
    {
        for ($i = 0; $i < ExternalRefundCheckRequests::REQUESTS_PER_HOUR; $i++) {
            $this->requests->request(self::FINANCE, self::REFERENCE, AuditFixtures::client());
        }
        try {
            $this->requests->request(self::FINANCE, self::REFERENCE, AuditFixtures::client());
            self::fail('Expected the request to be throttled.');
        } catch (ExternalRefundCheckThrottled $e) {
            self::assertSame(3600, $e->retryAfter);
        }
        self::assertCount(20, $this->store->requested);
    }
}

/** Answers requestCheck as scripted; nothing else is used here. */
final class RequestStore implements ExternalRefundStore
{
    /** @var list<string> */
    public array $requested = [];
    /** @var 'queued'|'not_found'|'not_eligible' */
    public string $answer = 'queued';

    public function requestCheck(string $reference, \DateTimeImmutable $now): array
    {
        $this->requested[] = $reference;

        return $this->answer === 'not_found'
            ? ['outcome' => 'not_found', 'attempt_id' => null, 'account_id' => null]
            : ['outcome' => $this->answer, 'attempt_id' => 'a0000000000000000000000000000001', 'account_id' => 'c0000000000000000000000000000001'];
    }

    public function dueChecks(\DateTimeImmutable $now, int $limit): array
    {
        return [];
    }

    public function ourRefunds(string $attemptId): array
    {
        return [];
    }

    public function reopenOurs(string $refundId, string $gatewayRefundId, \DateTimeImmutable $now): bool
    {
        throw new \LogicException('not used');
    }

    public function record(ExternalRefundCheck $check, GatewayRefund $refund, \DateTimeImmutable $now): string
    {
        return 'same';
    }

    public function reschedule(string $attemptId, int $checksDone, ?\DateTimeImmutable $nextAt, string $result, ?string $error, \DateTimeImmutable $checkedAt): void
    {
    }

    public function claimUnverifiedAlert(string $attemptId, \DateTimeImmutable $now): bool
    {
        return false;
    }
}
