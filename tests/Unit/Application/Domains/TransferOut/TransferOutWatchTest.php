<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\TransferOut;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\TransferOut\LockRequest;
use PaxofiCloud\Application\Domains\TransferOut\NewLockRequest;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutStatus;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutWatch;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainLocks;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedLocker;
use PHPUnit\Framework\TestCase;

/** The lock sweep (THREAT-MODEL-PROVISIONING.md PV-280, PV-281; PV-T136). */
final class TransferOutWatchTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string ME = 'd1000000000000000000000000000001';

    private InMemoryDomainLocks $store;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private MutableClock $clock;

    protected function setUp(): void
    {
        $this->store = new InMemoryDomainLocks();
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com');
        $this->store->ownerContacts[self::ACCOUNT] = ['email' => 'owner@example.ng', 'name' => 'Ada Okafor'];
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-19T09:00:00Z'));
    }

    private function watch(ScriptedLocker $locker): TransferOutWatch
    {
        return new TransferOutWatch($this->store, $this->clock, [$locker], $this->outbox, AuditFixtures::trail($this->audit));
    }

    private function unlocked(): void
    {
        $id = (string) $this->store->add(new NewLockRequest(self::DOMAIN, self::ACCOUNT, LockRequest::UNLOCK, self::ME, $this->clock->now()), ['domainnameapi:simulated'], 5, 86400)->requestId;
        $this->store->succeed($id, $this->clock->now());
    }

    /** @return list<array{kind: string, actor: ?string}> */
    private function openLocks(): array
    {
        return array_values(array_map(
            static fn (array $r): array => ['kind' => $r['kind'], 'actor' => $r['actor']],
            array_filter($this->store->requests, static fn (array $r): bool => $r['state'] === JobState::Queued),
        ));
    }

    public function testANewDomainIsLockedByTheWorkerOnceAndNotAtARegistrarWithoutLockCalls(): void
    {
        $this->store->domain('f1000000000000000000000000000002', self::ACCOUNT, 'real.com', 'go54', false);
        $watch = $this->watch(new ScriptedLocker());

        self::assertSame(1, $watch->runOnce());
        self::assertSame([['kind' => 'lock', 'actor' => null]], $this->openLocks());
        self::assertSame(0, $watch->runOnce(), 'at most every 15 minutes');
        $this->clock->advance('+16 minutes');
        self::assertSame(0, $watch->runOnce(), 'an open lock is not queued again');
    }

    public function testAPendingTransferOutIsAnnouncedOnceAndHoldsTheRelock(): void
    {
        $this->unlocked();
        $this->clock->advance('+8 days');
        $locker = new ScriptedLocker(statuses: [TransferOutStatus::pending(), TransferOutStatus::pending()]);
        $watch = $this->watch($locker);

        $watch->runOnce();
        self::assertSame([AuditEventType::DOMAIN_TRANSFER_OUT_STARTED], $this->audit->types());
        self::assertSame(EmailTemplates::DOMAIN_TRANSFER_OUT, $this->outbox->queued[0]['template']);
        self::assertSame('started', $this->outbox->queued[0]['parameters']['outcome'] ?? null);
        self::assertSame([], $this->openLocks(), 'no re-lock while a transfer out is pending');

        $this->clock->advance('+7 hours');
        $watch->runOnce();
        self::assertCount(1, $this->outbox->queued, 'announced once');
    }

    public function testADepartureIsRecordedAndTheOwnerTold(): void
    {
        $this->unlocked();
        $this->watch(new ScriptedLocker(statuses: [TransferOutStatus::gone()]))->runOnce();

        self::assertNotNull($this->store->transfers[self::DOMAIN]['left']);
        self::assertSame([AuditEventType::DOMAIN_TRANSFER_OUT_COMPLETED], $this->audit->types());
        self::assertSame('left', $this->outbox->queued[0]['parameters']['outcome'] ?? null);
        self::assertNull($this->store->state(self::ACCOUNT, self::DOMAIN, $this->clock->now()), 'PV-282: gone from customer actions');
    }

    public function testAnUnlockedDomainIsLockedAgainAfterSevenDays(): void
    {
        $this->unlocked();
        $locker = new ScriptedLocker();
        $watch = $this->watch($locker);
        $this->clock->advance('+6 days');
        $watch->runOnce();
        self::assertSame([], $this->openLocks(), 'not before 7 days');
        self::assertSame([['status', 'example.com']], $locker->calls);

        $this->clock->advance('+2 days');
        $watch->runOnce();
        self::assertSame([['kind' => 'lock', 'actor' => null]], $this->openLocks());
        self::assertSame([], $this->outbox->queued);
    }

    public function testStatusIsReadAtMostEverySixHours(): void
    {
        $this->unlocked();
        $locker = new ScriptedLocker();
        $watch = $this->watch($locker);
        $watch->runOnce();
        $this->clock->advance('+1 hour');
        $watch->runOnce();
        self::assertCount(1, $locker->calls);
        $this->clock->advance('+6 hours');
        $watch->runOnce();
        self::assertCount(2, $locker->calls);
    }
}
