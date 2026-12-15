<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Restore;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Application\Domains\Restore\DomainRestoreRefused;
use PaxofiCloud\Application\Domains\Restore\DomainRestoreRequests;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\FixedProvisioningAlertStore;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryDomainRestoreRequestStore;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md §4.28: PV-227 to PV-234, PV-T116, PV-T117. */
final class DomainRestoreRequestsTest extends TestCase
{
    private const string ALICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ALICE_ID = '11111111111111111111111111111111';
    private const string BOB = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string DOMAIN = 'd0000000000000000000000000000001';
    private const string BOBS_DOMAIN = 'd0000000000000000000000000000002';
    private const string ORDER = 'c1000000000000000000000000000001';

    private InMemoryDomainPrivacyStore $domains;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private ScriptedRateLimiter $limiter;
    private MutableClock $clock;

    protected function setUp(): void
    {
        // Expired 1 Nov; grace (30 days) ends 1 Dec; redemption (30 days) ends 31 Dec.
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-14T12:00:00Z'));
        $this->domains = new InMemoryDomainPrivacyStore();
        $this->domains->domain(self::DOMAIN, self::ALICE, 'alice-shop.com', 'spaceship', order: self::ORDER);
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-11-01T00:00:00Z');
        $this->domains->domain(self::BOBS_DOMAIN, self::BOB, 'bob-shop.com', 'spaceship');
        $this->domains->expiry[self::BOBS_DOMAIN] = new \DateTimeImmutable('2026-11-01T00:00:00Z');
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $this->limiter = new ScriptedRateLimiter();
    }

    private function service(): DomainRestoreRequests
    {
        $logger = new RecordingLogger();
        $trail = new AuditTrail($this->audit, $this->clock, $logger);
        $store = new FixedProvisioningAlertStore();
        $store->numbers[self::ORDER] = 'PXO-2026-000042';
        $directory = new InMemoryStaffDirectory();
        $directory->add(str_repeat('op', 16), 'active', StaffRole::ProvisioningOperator);
        $directory->profiles[str_repeat('op', 16)] = ['email' => 'operator@example.test', 'full_name' => 'Olu Operator'];
        $alerts = new ProvisioningStaffAlerts($store, $directory, $this->outbox, new InMemoryRedis(), new ScriptedRateLimiter(), $trail, $this->clock, $logger);

        return new DomainRestoreRequests($this->domains, new InMemoryDomainRestoreRequestStore($this->domains), $this->limiter, $alerts, $trail, $this->clock);
    }

    /** @return array{domain: OwnedDomain, replayed: bool} */
    private function ask(string $domain = self::DOMAIN): array
    {
        return $this->service()->request(self::ALICE_ID, self::ALICE, $domain, ClientContext::ip('192.0.2.10'));
    }

    private function refusedWith(string $reason, string $domain = self::DOMAIN): void
    {
        try {
            $this->ask($domain);
            self::fail('the restore request should have been refused');
        } catch (DomainRestoreRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public function testARequestInRedemptionIsRecordedAuditedAndSentToStaff(): void
    {
        $result = $this->ask();

        self::assertFalse($result['replayed']);
        self::assertEquals($this->clock->now(), $result['domain']->restoreRequestedAt);
        self::assertSame('2026-12-14T12:00:00+00:00', $result['domain']->toArray()['restore']['requested_at']);
        self::assertSame(self::ALICE_ID, $this->domains->restoreRequests[self::DOMAIN]['actor']);
        $events = array_values(array_filter($this->audit->events, static fn (AuditEvent $e): bool => $e->type === AuditEventType::DOMAIN_RESTORE_REQUESTED));
        self::assertCount(1, $events);
        self::assertSame(['domain' => self::DOMAIN], $events[0]->details, 'PV-233: the domain id only');
        self::assertCount(1, $this->outbox->queued);
        self::assertSame(EmailTemplates::ORDER_NEEDS_STAFF, $this->outbox->queued[0]['template']);
        self::assertSame('restore_request', $this->outbox->queued[0]['parameters']['alert']);
        self::assertSame('PXO-2026-000042', $this->outbox->queued[0]['parameters']['order']);
    }

    public function testASecondRequestReturnsTheFirstAndSendsNothing(): void
    {
        $this->ask();
        $this->clock->advance('+600 seconds');
        $again = $this->ask();

        self::assertTrue($again['replayed']);
        self::assertSame('2026-12-14T12:00:00+00:00', $again['domain']->toArray()['restore']['requested_at'], 'PV-230: the first request');
        self::assertCount(1, $this->outbox->queued);
        self::assertCount(1, array_filter($this->audit->events, static fn (AuditEvent $e): bool => $e->type === AuditEventType::DOMAIN_RESTORE_REQUESTED));
        self::assertSame(1, array_sum($this->limiter->hits), 'a replay is not counted');
    }

    public function testARenewalStartsAFreshTerm(): void
    {
        $this->ask();
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2027-11-01T00:00:00Z');

        self::assertNull($this->domains->find(self::ALICE, self::DOMAIN)?->restoreRequestedAt, 'PV-230: requests belong to an expiry');
    }

    public function testAnotherAccountsDomainOrAnUnknownIdIsNotFound(): void
    {
        $this->refusedWith(DomainRestoreRefused::NOT_FOUND, self::BOBS_DOMAIN);
        $this->refusedWith(DomainRestoreRefused::NOT_FOUND, 'd0000000000000000000000000000009');
        $this->refusedWith(DomainRestoreRefused::MALFORMED, 'not-an-id');
        self::assertSame([], $this->domains->restoreRequests);
        self::assertSame([], $this->outbox->queued);
    }

    public function testOfferedOnlyInRedemptionOrInGraceWhereLateRenewalIsNotOnline(): void
    {
        // Spaceship renews online in grace (PV-142): no restore yet.
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-12-01T00:00:00Z');
        $this->refusedWith(DomainRestoreRefused::NOT_OFFERED);

        // Active and expiring domains are not offered.
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2027-01-01T00:00:00Z');
        $this->refusedWith(DomainRestoreRefused::NOT_OFFERED);

        // Past redemption: gone.
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-10-01T00:00:00Z');
        $this->refusedWith(DomainRestoreRefused::NOT_OFFERED);
        self::assertSame([], $this->outbox->queued);

        // Namecheap does not renew after expiry (PV-159): offered in grace.
        $this->domains->domain(self::DOMAIN, self::ALICE, 'alice-shop.com', 'namecheap', order: self::ORDER);
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-12-01T00:00:00Z');
        self::assertFalse($this->ask()['replayed']);
    }

    public function testTheExtensionsRedemptionDaysDecide(): void
    {
        $this->domains->redemptionDays[self::DOMAIN] = 10;

        $this->refusedWith(DomainRestoreRefused::NOT_OFFERED);
    }

    public function testTenRequestsAnHourPerAccount(): void
    {
        $this->limiter->hits['domain-restore:' . hash('sha256', self::ALICE)] = DomainRestoreRequests::PER_HOUR;

        try {
            $this->ask();
            self::fail('the eleventh request should have been refused');
        } catch (DomainRestoreRefused $e) {
            self::assertSame(DomainRestoreRefused::TOO_MANY, $e->reason);
            self::assertSame(3600, $e->retryAfter);
        }
        self::assertSame([], $this->domains->restoreRequests);
    }
}
