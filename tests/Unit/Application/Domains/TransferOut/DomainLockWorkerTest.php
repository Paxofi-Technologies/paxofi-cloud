<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\TransferOut;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\TransferOut\DomainLockWorker;
use PaxofiCloud\Application\Domains\TransferOut\DomainLocker;
use PaxofiCloud\Application\Domains\TransferOut\LockRequest;
use PaxofiCloud\Application\Domains\TransferOut\NewLockRequest;
use PaxofiCloud\Application\Domains\TransferOut\TransferCodeRead;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainLocks;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedLocker;
use PHPUnit\Framework\TestCase;

/** The provider worker runs lock and transfer code requests (THREAT-MODEL-PROVISIONING.md PV-277, PV-278, PV-286; PV-T135). */
final class DomainLockWorkerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string ME = 'd1000000000000000000000000000001';
    private const string CODE = 'Xy7!secret-code';

    private InMemoryDomainLocks $store;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private RecordingLogger $logger;
    private MutableClock $clock;

    protected function setUp(): void
    {
        $this->store = new InMemoryDomainLocks();
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com');
        $this->store->ownerContacts[self::ACCOUNT] = ['email' => 'owner@example.ng', 'name' => 'Ada Okafor'];
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $this->logger = new RecordingLogger();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-19T09:00:00Z'));
    }

    private function queue(string $kind): string
    {
        return (string) $this->store->add(new NewLockRequest(self::DOMAIN, self::ACCOUNT, $kind, self::ME, $this->clock->now()), ['domainnameapi:simulated'], 5, 86400)->requestId;
    }

    /** @param list<DomainLocker> $lockers */
    private function worker(array $lockers): DomainLockWorker
    {
        return new DomainLockWorker($this->store, $this->clock, $lockers, $this->outbox, AuditFixtures::trail($this->audit), null, $this->logger);
    }

    public function testAnUnlockIsSentAndRecorded(): void
    {
        $id = $this->queue(LockRequest::UNLOCK);
        $locker = new ScriptedLocker();

        self::assertSame(1, $this->worker([$locker])->runOnce());

        self::assertSame([['unlock', 'example.com']], $locker->calls);
        self::assertSame(JobState::Succeeded, $this->store->requests[$id]['state']);
        self::assertSame([AuditEventType::DOMAIN_LOCK_REQUEST_SUCCEEDED], $this->audit->types());
    }

    public function testTheCodeGoesOnlyIntoTheOwnersEmailAndNowhereElse(): void
    {
        $id = $this->queue(LockRequest::AUTH_CODE);
        $this->worker([new ScriptedLocker(codes: [TransferCodeRead::code(self::CODE)])])->runOnce();

        self::assertSame(JobState::Succeeded, $this->store->requests[$id]['state']);
        self::assertCount(1, $this->outbox->queued);
        self::assertSame('owner@example.ng', $this->outbox->queued[0]['to']);
        self::assertSame(EmailTemplates::DOMAIN_TRANSFER_CODE, $this->outbox->queued[0]['template']);
        self::assertSame(['name' => 'Ada Okafor', 'domain' => 'example.com', 'code' => self::CODE], $this->outbox->queued[0]['parameters']);
        // PV-278: not in the store, the audit or the log.
        self::assertStringNotContainsString(self::CODE, serialize($this->store->requests));
        self::assertStringNotContainsString(self::CODE, serialize($this->audit->events));
        self::assertStringNotContainsString(self::CODE, serialize($this->logger->records));
        self::assertStringNotContainsString(self::CODE, print_r(TransferCodeRead::code(self::CODE), true));
    }

    public function testWithoutAVerifiedOwnerNoCodeIsReadAndStaffAreTold(): void
    {
        unset($this->store->ownerContacts[self::ACCOUNT]);
        $id = $this->queue(LockRequest::AUTH_CODE);
        $locker = new ScriptedLocker();
        $this->worker([$locker])->runOnce();

        self::assertSame([], $locker->calls);
        self::assertSame(JobState::NeedsStaff, $this->store->requests[$id]['state']);
        self::assertSame('owner_email_missing', $this->store->requests[$id]['code']);
        self::assertSame([], $this->outbox->queued);
        self::assertSame([AuditEventType::DOMAIN_LOCK_REQUEST_NEEDS_STAFF], $this->audit->types());
    }

    public function testATransportProblemIsRetriedLaterAndAnUnreadableCodeGoesToStaff(): void
    {
        $id = $this->queue(LockRequest::LOCK);
        $this->worker([new ScriptedLocker(locks: [JobOutcome::retry('transport')])])->runOnce();
        self::assertSame(JobState::RetryWait, $this->store->requests[$id]['state']);
        self::assertEquals(new \DateTimeImmutable('2026-12-19T09:02:00Z'), $this->store->requests[$id]['next']);

        $code = $this->queue(LockRequest::AUTH_CODE);
        $this->worker([new ScriptedLocker(codes: [TransferCodeRead::code('has space in it')])])->runOnce();
        self::assertSame(JobState::NeedsStaff, $this->store->requests[$code]['state']);
        self::assertSame([], $this->outbox->queued);
    }

    public function testARealDomainNeverReachesTheSimulator(): void
    {
        $this->store->domains[self::DOMAIN]['simulated'] = false;
        $id = (string) $this->store->add(new NewLockRequest(self::DOMAIN, self::ACCOUNT, LockRequest::UNLOCK, self::ME, $this->clock->now()), ['domainnameapi:real'], 5, 86400)->requestId;
        $simulator = new ScriptedLocker();
        $this->worker([$simulator])->runOnce();

        self::assertSame([], $simulator->calls);
        self::assertSame('registrar_unsupported', $this->store->requests[$id]['code']);
    }
}
