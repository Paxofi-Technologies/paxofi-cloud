<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Privacy;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyChanger;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyWorker;
use PaxofiCloud\Application\Domains\Privacy\NewPrivacyChange;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedPrivacyChanger;
use PHPUnit\Framework\TestCase;

/** The provider worker runs privacy changes (THREAT-MODEL-PROVISIONING.md PV-118, PV-119, PV-126; PV-T74, PV-T76). */
final class DomainPrivacyWorkerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';

    private InMemoryDomainPrivacyStore $store;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;

    protected function setUp(): void
    {
        $this->store = new InMemoryDomainPrivacyStore();
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com');
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-14T09:00:00Z'));
    }

    private function queue(WhoisPrivacy $privacy = WhoisPrivacy::Public): string
    {
        $result = $this->store->add(new NewPrivacyChange(self::DOMAIN, self::ACCOUNT, $privacy, NewPrivacyChange::CUSTOMER, 'd1000000000000000000000000000001', null, $privacy === WhoisPrivacy::Public ? $this->clock->now() : null, $this->clock->now()), 5, 86400);

        return (string) $result->changeId;
    }

    /** @param list<JobOutcome|\Throwable> $script */
    private function changer(array $script, string $provider = 'spaceship', bool $simulated = false): ScriptedPrivacyChanger
    {
        return new ScriptedPrivacyChanger($provider, $simulated, $script);
    }

    /** @param list<DomainPrivacyChanger> $changers */
    private function worker(array $changers, ?RecordingLogger $logger = null): DomainPrivacyWorker
    {
        return new DomainPrivacyWorker($this->store, $this->clock, $changers, AuditFixtures::trail($this->audit), null, $logger);
    }

    public function testASuccessfulChangeBecomesTheDomainsPrivacy(): void
    {
        $id = $this->queue();
        $changer = $this->changer([JobOutcome::succeeded()]);

        self::assertSame(1, $this->worker([$changer])->runOnce());

        self::assertSame([['example.com', WhoisPrivacy::Public]], $changer->calls);
        self::assertSame(JobState::Succeeded, $this->store->changes[$id]['state']);
        self::assertSame(WhoisPrivacy::Public, $this->store->find(self::ACCOUNT, self::DOMAIN)?->privacy);
        self::assertSame(AuditEventType::DOMAIN_PRIVACY_CHANGE_SUCCEEDED, $this->audit->events[0]->type);
        self::assertSame(['change' => $id, 'domain' => self::DOMAIN, 'privacy' => 'public', 'attempt' => 1], $this->audit->events[0]->details);
    }

    public function testRetriesWaitTwoMinutesTenMinutesAnHourAndSixHoursThenStaff(): void
    {
        $id = $this->queue();
        $changer = $this->changer(array_fill(0, 5, JobOutcome::retry('provider_error')));
        $worker = $this->worker([$changer]);
        foreach ([120, 600, 3600, 21600] as $wait) {
            self::assertSame(1, $worker->runOnce());
            self::assertSame(JobState::RetryWait, $this->store->changes[$id]['state']);
            self::assertEquals($this->clock->now()->modify('+' . $wait . ' seconds'), $this->store->changes[$id]['next']);
            self::assertSame(0, $worker->runOnce(), 'not due yet');
            $this->clock->advance('+' . $wait . ' seconds');
        }
        self::assertSame(1, $worker->runOnce());

        self::assertSame(JobState::NeedsStaff, $this->store->changes[$id]['state']);
        self::assertSame('provider_error', $this->store->changes[$id]['code']);
        self::assertSame(5, $this->store->changes[$id]['attempts']);
        self::assertCount(5, $changer->calls);
        self::assertSame(AuditEventType::DOMAIN_PRIVACY_CHANGE_NEEDS_STAFF, $this->audit->events[0]->type);
    }

    public function testARefusalGoesToStaffAndIsNeverSentAgainOrAsTheOtherPrivacy(): void
    {
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com', registered: WhoisPrivacy::Public);
        $id = $this->queue(WhoisPrivacy::Private);
        $changer = $this->changer([JobOutcome::needsStaff('privacy_refused')]);
        $worker = $this->worker([$changer]);

        $worker->runOnce();
        $this->clock->advance('+1 day');
        $worker->runOnce();

        self::assertSame([['example.com', WhoisPrivacy::Private]], $changer->calls);
        self::assertSame(JobState::NeedsStaff, $this->store->changes[$id]['state']);
        self::assertSame(WhoisPrivacy::Public, $this->store->find(self::ACCOUNT, self::DOMAIN)?->privacy, 'the old privacy is shown');
        self::assertSame(['change' => $id, 'code' => 'privacy_refused', 'domain' => self::DOMAIN], $this->audit->events[0]->details);
    }

    public function testSimulatedAndRealDomainsNeverCross(): void
    {
        $id = $this->queue();
        $simulator = $this->changer([JobOutcome::succeeded()], 'spaceship', true);

        $this->worker([$simulator])->runOnce();

        self::assertSame([], $simulator->calls, 'a real domain never reaches the simulator');
        self::assertSame(JobState::NeedsStaff, $this->store->changes[$id]['state']);
        self::assertSame('registrar_unsupported', $this->store->changes[$id]['code']);

        $this->store->domain('f2000000000000000000000000000002', self::ACCOUNT, 'simulated.com', simulated: true);
        $result = $this->store->add(new NewPrivacyChange('f2000000000000000000000000000002', self::ACCOUNT, WhoisPrivacy::Public, NewPrivacyChange::CUSTOMER, 'd1000000000000000000000000000001', null, $this->clock->now(), $this->clock->now()), 5, 86400);
        $real = $this->changer([JobOutcome::succeeded()]);
        $this->worker([$real, $simulator])->runOnce();
        self::assertSame([], $real->calls, 'a simulated domain never reaches a real registrar');
        self::assertSame(JobState::Succeeded, $this->store->changes[(string) $result->changeId]['state']);
    }

    public function testAnExceptionIsRetriedAndLoggedWithoutItsMessage(): void
    {
        $id = $this->queue();
        $logger = new RecordingLogger();
        $this->worker([$this->changer([new \RuntimeException('secret provider text')])], $logger)->runOnce();

        self::assertSame(JobState::RetryWait, $this->store->changes[$id]['state']);
        self::assertSame('handler_error', $this->store->changes[$id]['code']);
        self::assertStringNotContainsString('secret provider text', (string) json_encode($logger->records));
    }

    public function testALostLeaseIsRetriedAndOnTheLastAttemptGoesToStaff(): void
    {
        $id = $this->queue();
        $this->store->claim($this->clock->now(), DomainPrivacyWorker::LEASE_SECONDS);
        $this->clock->advance('+11 minutes');
        $worker = $this->worker([$this->changer([JobOutcome::succeeded()])]);

        $worker->runOnce();
        self::assertSame(JobState::Succeeded, $this->store->changes[$id]['state'], 'reclaimed, then sent again: setting a level twice is harmless');

        $id = $this->queue(WhoisPrivacy::Private);
        $this->store->changes[$id] = ['attempts' => 4] + $this->store->changes[$id];
        $this->store->claim($this->clock->now(), DomainPrivacyWorker::LEASE_SECONDS);
        $this->clock->advance('+11 minutes');
        $this->worker([])->runOnce();
        self::assertSame(JobState::NeedsStaff, $this->store->changes[$id]['state']);
        self::assertSame('worker_lost', $this->store->changes[$id]['code']);
    }

    public function testAWorkerThatLostItsLeaseRecordsNothing(): void
    {
        $id = $this->queue();
        $claimed = $this->store->claim($this->clock->now(), 600);
        self::assertNotNull($claimed);
        $this->store->changes[$id] = ['token' => 'someone-else'] + $this->store->changes[$id];

        self::assertFalse($this->store->finish($claimed, JobState::Succeeded, null, null, $this->clock->now()));
        self::assertSame(JobState::Running, $this->store->changes[$id]['state']);
    }
}
