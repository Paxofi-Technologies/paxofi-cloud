<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Dns;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Application\Domains\Dns\Cleanup\DepartedZone;
use PaxofiCloud\Application\Domains\Dns\Cleanup\LeftoverZones;
use PaxofiCloud\Application\Domains\Dns\DnsChangeWorker;
use PaxofiCloud\Application\Domains\Dns\DnsEdit;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDnsZoneStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryZoneCleanupStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedDnsZones;
use PHPUnit\Framework\TestCase;

/** The provider worker sends queued DNS changes (domain management threat model DM-1, DM-4). */
final class DnsChangeWorkerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string ME = 'd1000000000000000000000000000001';

    private InMemoryDomainPrivacyStore $domains;
    private InMemoryDnsZoneStore $store;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;

    protected function setUp(): void
    {
        $this->domains = new InMemoryDomainPrivacyStore();
        $this->domains->domain(self::DOMAIN, self::ACCOUNT, 'example.com', 'domainnameapi', simulated: true);
        $this->store = new InMemoryDnsZoneStore($this->domains);
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-15T09:00:00Z'));
    }

    private function queue(string $value = '192.0.2.1', string $name = 'www'): string
    {
        $record = DnsRecord::parse(['name' => $name, 'type' => 'A', 'value' => $value], 'example.com');
        $result = $this->store->apply(DnsEdit::add(self::DOMAIN, self::ACCOUNT, self::ME, $record, $this->clock->now()), 500, 120, 3600);
        self::assertNotSame([], $result->changeIds, $result->result);

        return $result->changeIds[0];
    }

    /** @param list<DnsZones> $providers */
    private function worker(array $providers, ?RecordingLogger $logger = null, ?LeftoverZones $leftovers = null): DnsChangeWorker
    {
        return new DnsChangeWorker($this->store, $this->clock, $providers, AuditFixtures::trail($this->audit), null, $logger, $leftovers);
    }

    private function state(string $id): JobState
    {
        return $this->store->changes[$id]['state'];
    }

    public function testTheWholeRecordSetIsSentAsItStandsWhenTheChangeRuns(): void
    {
        $first = $this->queue('192.0.2.2');
        $second = $this->queue('192.0.2.1');
        $provider = new ScriptedDnsZones(true, [JobOutcome::succeeded(), JobOutcome::succeeded()]);

        self::assertSame(2, $this->worker([$provider])->runOnce());

        self::assertSame(['example.com', 'example.com'], $provider->zonesCreated);
        // Both runs send the current set, sorted, so a change that ran late cannot undo a newer one.
        self::assertSame(['example.com', 'www', 'A', ['192.0.2.1', '192.0.2.2']], $provider->calls[0]);
        self::assertSame($provider->calls[0], $provider->calls[1]);
        self::assertSame([JobState::Succeeded, JobState::Succeeded], [$this->state($first), $this->state($second)]);
        $event = $this->audit->events[0];
        self::assertSame(AuditEventType::DOMAIN_DNS_CHANGE_SUCCEEDED, $event->type);
        self::assertSame(['change' => $first, 'domain' => self::DOMAIN, 'type' => 'a', 'attempt' => 1], $event->details);
    }

    /** PV-400: the first record of a name that came back goes into an empty zone. */
    public function testTheEarlierHoldersZoneIsRemovedBeforeTheFirstRecord(): void
    {
        $departed = new InMemoryZoneCleanupStore();
        $departed->depart(new DepartedZone(str_repeat('9', 32), self::ACCOUNT, 'example.com', true, $this->clock->now()->modify('-2 days'), true, false, true));
        $leftovers = new LeftoverZones($departed, AuditFixtures::trail(new InMemoryAuditLog()), $this->clock);
        $id = $this->queue();
        $stuck = new ScriptedDnsZones(true, [], deleteZone: JobOutcome::retry('transport'));
        $this->worker([$stuck], leftovers: $leftovers)->runOnce();
        self::assertSame(JobState::RetryWait, $this->state($id));
        self::assertSame([[], []], [$stuck->zonesCreated, $stuck->calls], 'nothing is written while the old zone is there');

        $this->clock->advance('+1 hour');
        $provider = new ScriptedDnsZones(true, [JobOutcome::succeeded()]);
        $this->worker([$provider], leftovers: $leftovers)->runOnce();
        self::assertSame(JobState::Succeeded, $this->state($id));
        self::assertSame([['example.com'], ['example.com']], [$provider->zonesDeleted, $provider->zonesCreated]);
    }

    public function testADeletedSetIsSentEmpty(): void
    {
        $this->queue();
        $this->worker([new ScriptedDnsZones(true, [JobOutcome::succeeded()])])->runOnce();
        $recordId = (string) array_key_first($this->store->records);
        $this->store->apply(DnsEdit::delete(self::DOMAIN, self::ACCOUNT, self::ME, $recordId, $this->clock->now()), 500, 120, 3600);
        $provider = new ScriptedDnsZones(true, [JobOutcome::succeeded()]);

        $this->worker([$provider])->runOnce();

        self::assertSame([['example.com', 'www', 'A', []]], $provider->calls);
    }

    public function testARefusalFailsForTheCustomer(): void
    {
        $id = $this->queue();
        $this->worker([new ScriptedDnsZones(true, [JobOutcome::failed('dns_refused')])])->runOnce();

        self::assertSame(JobState::Failed, $this->state($id));
        self::assertSame('dns_refused', $this->store->changes[$id]['code']);
        self::assertSame(AuditEventType::DOMAIN_DNS_CHANGE_FAILED, $this->audit->events[0]->type);
        self::assertSame('dns_refused', $this->audit->events[0]->details['code'] ?? null);
    }

    public function testRetriesWaitThenStaffDecide(): void
    {
        $id = $this->queue();
        $provider = new ScriptedDnsZones(true, array_fill(0, 5, JobOutcome::retry('transport')));
        $worker = $this->worker([$provider]);

        foreach (DnsChangeWorker::WAITS as $attempt => $wait) {
            $worker->runOnce();
            self::assertSame(JobState::RetryWait, $this->state($id), 'attempt ' . $attempt);
            self::assertSame(0, $worker->runOnce(), 'not due yet');
            $this->clock->advance('+' . $wait . ' seconds');
        }
        $worker->runOnce();

        self::assertSame(JobState::NeedsStaff, $this->state($id));
        self::assertCount(5, $provider->calls);
        self::assertSame(AuditEventType::DOMAIN_DNS_CHANGE_NEEDS_STAFF, $this->audit->events[0]->type);
    }

    public function testAZoneThatCannotBeCreatedSendsNoRecords(): void
    {
        $id = $this->queue();
        $provider = new ScriptedDnsZones(true, [JobOutcome::succeeded()], JobOutcome::retry('transport'));
        $this->worker([$provider])->runOnce();

        self::assertSame([], $provider->calls);
        self::assertSame(JobState::RetryWait, $this->state($id));
    }

    public function testASimulatedDomainNeverReachesARealProviderNorARealDomainTheSimulator(): void
    {
        $id = $this->queue();
        $real = new ScriptedDnsZones(false, [JobOutcome::succeeded()]);
        $this->worker([$real])->runOnce();

        self::assertSame([], $real->calls);
        self::assertSame(JobState::NeedsStaff, $this->state($id));
        self::assertSame('dns_provider_unsupported', $this->store->changes[$id]['code']);

        // A change queued while the domain was simulated, run after it became real, is not sent to the simulator.
        $other = $this->queue('192.0.2.9', 'api');
        $this->domains->domains[self::DOMAIN]['simulated'] = false;
        $simulator = new ScriptedDnsZones(true, [JobOutcome::succeeded()]);
        $this->worker([$simulator])->runOnce();
        self::assertSame([], $simulator->calls);
        self::assertSame(JobState::NeedsStaff, $this->state($other));
    }

    public function testAnExceptionIsRetriedAndLoggedByClassOnly(): void
    {
        $id = $this->queue();
        $logger = new RecordingLogger();
        $this->worker([new ScriptedDnsZones(true, [new \RuntimeException('www.example.com 192.0.2.1 secret')])], $logger)->runOnce();

        self::assertSame(JobState::RetryWait, $this->state($id));
        self::assertSame('handler_error', $this->store->changes[$id]['code']);
        $logged = (string) json_encode($logger->records);
        self::assertStringContainsString('domain_dns.change_error', $logged);
        self::assertStringNotContainsString('secret', $logged);
        self::assertStringNotContainsString('example.com', $logged);
    }

    public function testOneSetRunsOneChangeAtATime(): void
    {
        $this->queue('192.0.2.1');
        $this->queue('192.0.2.2');
        $this->store->claim($this->clock->now(), DnsChangeWorker::LEASE_SECONDS);

        self::assertNull($this->store->claim($this->clock->now(), DnsChangeWorker::LEASE_SECONDS), 'the second waits for the first');
    }

    public function testALostLeaseIsRetried(): void
    {
        $id = $this->queue();
        $this->store->claim($this->clock->now(), DnsChangeWorker::LEASE_SECONDS);
        $this->clock->advance('+601 seconds');
        $this->worker([new ScriptedDnsZones(true, [JobOutcome::succeeded()])])->runOnce();

        self::assertSame(JobState::Succeeded, $this->state($id));
        self::assertSame(2, $this->store->changes[$id]['attempts']);
    }
}
