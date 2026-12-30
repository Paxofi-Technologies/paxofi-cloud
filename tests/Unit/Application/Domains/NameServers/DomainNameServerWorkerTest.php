<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\NameServers;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Application\Domains\Dns\Cleanup\DepartedZone;
use PaxofiCloud\Application\Domains\Dns\Cleanup\LeftoverZones;
use PaxofiCloud\Application\Domains\Dns\OurNameServers;
use PaxofiCloud\Application\Domains\NameServers\ClaimedNameServerChange;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerChanger;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerWorker;
use PaxofiCloud\Application\Domains\NameServers\NewNameServerChange;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainNameServerStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryZoneCleanupStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedDnsZones;
use PaxofiCloud\Tests\Support\ScriptedNameServerChanger;
use PHPUnit\Framework\TestCase;

/** The provider worker runs name server changes (THREAT-MODEL-PROVISIONING.md PV-170 to PV-173; PV-T99). */
final class DomainNameServerWorkerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';

    private InMemoryDomainPrivacyStore $domains;
    private InMemoryDomainNameServerStore $store;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;

    protected function setUp(): void
    {
        $this->domains = new InMemoryDomainPrivacyStore();
        $this->domains->domain(self::DOMAIN, self::ACCOUNT, 'example.com', 'domainnameapi');
        $this->store = new InMemoryDomainNameServerStore($this->domains);
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-14T09:00:00Z'));
    }

    /** @param list<string> $hosts */
    private function queue(array $hosts = ['ns1.host.net', 'ns2.host.net'], string $actor = 'd1000000000000000000000000000001'): string
    {
        return (string) $this->store->add(new NewNameServerChange(self::DOMAIN, self::ACCOUNT, $hosts, $actor, $this->clock->now()), 5, 86400)->changeId;
    }

    /**
     * @param list<DomainNameServerChanger> $changers
     * @param list<DnsZones> $zones
     */
    private function worker(array $changers, ?RecordingLogger $logger = null, array $zones = [], ?LeftoverZones $leftovers = null): DomainNameServerWorker
    {
        return new DomainNameServerWorker($this->store, $this->clock, $changers, AuditFixtures::trail($this->audit), null, $logger, $zones, $leftovers);
    }

    private function state(string $id): JobState
    {
        return $this->domains->nameServerChanges[$id]['state'];
    }

    public function testASuccessBecomesTheCurrentList(): void
    {
        $id = $this->queue();
        $changer = new ScriptedNameServerChanger('domainnameapi', false, [JobOutcome::succeeded()]);

        self::assertSame(1, $this->worker([$changer])->runOnce());

        self::assertSame([['example.com', ['ns1.host.net', 'ns2.host.net']]], $changer->calls);
        self::assertSame(JobState::Succeeded, $this->state($id));
        $domain = $this->domains->find(self::ACCOUNT, self::DOMAIN);
        self::assertNotNull($domain);
        self::assertSame(['ns1.host.net', 'ns2.host.net'], $domain->nameServers);
        self::assertSame(AuditEventType::DOMAIN_NAMESERVERS_CHANGE_SUCCEEDED, $this->audit->events[0]->type);
    }

    public function testARegistryRefusalFailsForTheCustomerAndKeepsTheOldList(): void
    {
        $id = $this->queue();
        $this->worker([new ScriptedNameServerChanger('domainnameapi', false, [JobOutcome::failed('nameservers_refused')])])->runOnce();

        self::assertSame(JobState::Failed, $this->state($id));
        self::assertSame('nameservers_refused', $this->domains->nameServerChanges[$id]['code']);
        $domain = $this->domains->find(self::ACCOUNT, self::DOMAIN);
        self::assertNotNull($domain);
        self::assertNull($domain->nameServers, 'PV-173: a refused change is never shown as current');
        self::assertSame(AuditEventType::DOMAIN_NAMESERVERS_CHANGE_FAILED, $this->audit->events[0]->type);
    }

    /** PV-398: a domain is never sent to our name servers before its zone is there. */
    public function testOurNameServersNeedTheZoneFirst(): void
    {
        $refused = JobOutcome::needsStaff('writes_disabled');
        foreach ([
            'dns_unavailable' => [[], JobState::NeedsStaff],
            'dns_zone_failed' => [[new ScriptedDnsZones(false, [], $refused)], JobState::NeedsStaff],
            'dns_zone_pending' => [[new ScriptedDnsZones(false, [], JobOutcome::retry('transport'))], JobState::RetryWait],
        ] as $code => [$zones, $state]) {
            $this->setUp();
            $id = $this->queue(OurNameServers::HOSTS);
            $changer = new ScriptedNameServerChanger('domainnameapi', false, [JobOutcome::succeeded()]);
            $this->worker([$changer], null, [new ScriptedDnsZones(true, []), ...$zones])->runOnce();
            self::assertSame([[], $state, $code], [$changer->calls, $this->state($id), $this->domains->nameServerChanges[$id]['code']]);
        }

        $this->setUp();
        $id = $this->queue(OurNameServers::HOSTS);
        $zones = new ScriptedDnsZones(false, []);
        $this->worker([new ScriptedNameServerChanger('domainnameapi', false, [JobOutcome::succeeded()])], null, [$zones])->runOnce();
        self::assertSame([['example.com'], JobState::Succeeded], [$zones->zonesCreated, $this->state($id)]);
    }

    public function testOtherNameServersNeedNoZone(): void
    {
        $id = $this->queue();
        $zones = new ScriptedDnsZones(false, []);
        $this->worker([new ScriptedNameServerChanger('domainnameapi', false, [JobOutcome::succeeded()])], null, [$zones])->runOnce();
        self::assertSame([[], JobState::Succeeded], [$zones->zonesCreated, $this->state($id)]);
    }

    /** PV-396: no customer asked for it, so a refusal is for staff. */
    public function testARefusalOfTheSystemsOwnChangeGoesToStaff(): void
    {
        $id = $this->queue(OurNameServers::HOSTS, ClaimedNameServerChange::SYSTEM);
        $this->worker([new ScriptedNameServerChanger('domainnameapi', false, [JobOutcome::failed('nameservers_refused')])], null, [new ScriptedDnsZones(false, [])])->runOnce();
        self::assertSame(JobState::NeedsStaff, $this->state($id));
        self::assertSame(AuditEventType::DOMAIN_NAMESERVERS_CHANGE_NEEDS_STAFF, $this->audit->events[0]->type);
    }

    public function testRetriesWaitThenStaffDecide(): void
    {
        $id = $this->queue();
        $changer = new ScriptedNameServerChanger('domainnameapi', false, array_fill(0, 5, JobOutcome::retry('provider_error')));
        $worker = $this->worker([$changer]);

        foreach (DomainNameServerWorker::WAITS as $attempt => $wait) {
            $worker->runOnce();
            self::assertSame(JobState::RetryWait, $this->state($id), 'attempt ' . $attempt);
            self::assertSame(0, $worker->runOnce(), 'not due yet');
            $this->clock->advance('+' . $wait . ' seconds');
        }
        $worker->runOnce();

        self::assertSame(JobState::NeedsStaff, $this->state($id));
        self::assertCount(5, $changer->calls);
        self::assertSame(AuditEventType::DOMAIN_NAMESERVERS_CHANGE_NEEDS_STAFF, $this->audit->events[0]->type);
    }

    public function testARealDomainNeverReachesTheSimulatorNorASimulatedOneARealRegistrar(): void
    {
        $id = $this->queue();
        $simulator = new ScriptedNameServerChanger('domainnameapi', true, [JobOutcome::succeeded()]);
        $this->worker([$simulator])->runOnce();

        self::assertSame([], $simulator->calls);
        self::assertSame(JobState::NeedsStaff, $this->state($id));
        self::assertSame('registrar_unsupported', $this->domains->nameServerChanges[$id]['code']);
    }

    public function testAnExceptionIsRetriedAndLoggedByClassOnly(): void
    {
        $id = $this->queue();
        $logger = new RecordingLogger();
        $this->worker([new ScriptedNameServerChanger('domainnameapi', false, [new \RuntimeException('ns1.host.net secret')])], $logger)->runOnce();

        self::assertSame(JobState::RetryWait, $this->state($id));
        self::assertSame('handler_error', $this->domains->nameServerChanges[$id]['code']);
        self::assertStringNotContainsString('secret', (string) json_encode($logger->records));
    }

    public function testALostLeaseIsRetried(): void
    {
        $id = $this->queue();
        $this->store->claim($this->clock->now(), DomainNameServerWorker::LEASE_SECONDS);
        $this->clock->advance('+601 seconds');
        $changer = new ScriptedNameServerChanger('domainnameapi', false, [JobOutcome::succeeded()]);
        $this->worker([$changer])->runOnce();

        self::assertSame(JobState::Succeeded, $this->state($id));
        self::assertSame(2, $this->domains->nameServerChanges[$id]['attempts']);
    }

    /** PV-400: a name that came back is sent to an empty zone, never to its earlier holder's. */
    public function testTheEarlierHoldersZoneIsRemovedBeforeTheDomainIsSentToUs(): void
    {
        $departed = new InMemoryZoneCleanupStore();
        $departed->depart(new DepartedZone(str_repeat('9', 32), self::ACCOUNT, 'example.com', false, $this->clock->now()->modify('-2 days'), true, false, true));
        $leftovers = new LeftoverZones($departed, AuditFixtures::trail(new InMemoryAuditLog()), $this->clock);
        $id = $this->queue(OurNameServers::HOSTS);
        $stuck = new ScriptedDnsZones(false, [], deleteZone: JobOutcome::retry('transport'));
        $this->worker([new ScriptedNameServerChanger('domainnameapi', false, [])], null, [$stuck], $leftovers)->runOnce();
        self::assertSame([[], JobState::RetryWait], [$stuck->zonesCreated, $this->state($id)], 'not sent to us while the old zone is there');

        $this->clock->advance('+1 hour');
        $zones = new ScriptedDnsZones(false, []);
        $this->worker([new ScriptedNameServerChanger('domainnameapi', false, [JobOutcome::succeeded()])], null, [$zones], $leftovers)->runOnce();
        self::assertSame([['example.com'], ['example.com'], JobState::Succeeded], [$zones->zonesDeleted, $zones->zonesCreated, $this->state($id)]);
    }
}
