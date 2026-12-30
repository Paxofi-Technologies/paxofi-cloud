<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Dns;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Application\Contracts\RegistryNameServers;
use PaxofiCloud\Application\Domains\Dns\Cleanup\DepartedZone;
use PaxofiCloud\Application\Domains\Dns\Cleanup\DnsZoneCleanup;
use PaxofiCloud\Application\Domains\Dns\Cleanup\PaxofiHosts;
use PaxofiCloud\Application\Domains\Dns\Cleanup\RegistryDelegation;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Dns\Simulated\SimulatedRegistryNameServers;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryZoneCleanupStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedDnsZones;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING §4.41 (PV-348 to PV-354) / PV-T161, PV-T162; domain management G-2, DM-16, DM-T10. */
final class DnsZoneCleanupTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';

    private InMemoryZoneCleanupStore $store;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private ScriptedDnsZones $zones;
    /** @var array<string, RegistryDelegation> */
    private array $answers = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryZoneCleanupStore();
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2027-01-20T09:00:00Z'));
        $this->zones = new ScriptedDnsZones(false, []);
    }

    private function cleanup(?DnsZones $zones = null, ?RecordingLogger $logger = null): DnsZoneCleanup
    {
        $answers = &$this->answers;
        $registry = new class ($answers) implements RegistryNameServers {
            /** @param array<string, RegistryDelegation> $answers */
            public function __construct(private array &$answers)
            {
            }

            public function delegation(string $domain): RegistryDelegation
            {
                return $this->answers[$domain] ?? RegistryDelegation::unknown();
            }
        };

        return new DnsZoneCleanup($this->store, [$zones ?? $this->zones, new ScriptedDnsZones(true, [])], $registry, new SimulatedRegistryNameServers(), new PaxofiHosts(['cloud.paxofi.com']), AuditFixtures::trail($this->audit), $this->clock, $logger);
    }

    private function departed(string $name, string $leftAgo = '-2 days', bool $stillLeft = true, bool $nameInUse = false, bool $simulated = false, bool $nameHeld = false): string
    {
        $id = substr(hash('sha256', $name), 0, 32);
        $this->store->depart(new DepartedZone($id, self::ACCOUNT, $name, $simulated, $this->clock->now()->modify($leftAgo), $stillLeft, $nameInUse, $nameHeld || $nameInUse));

        return $id;
    }

    public function testTheZoneGoesOnceTheRegistryNoLongerListsTheDomainOrSendsItElsewhere(): void
    {
        $gone = $this->departed('gone.com');
        $moved = $this->departed('moved.com');
        $this->answers = ['gone.com' => RegistryDelegation::notRegistered(), 'moved.com' => RegistryDelegation::delegated(['ns1.other-host.net'])];

        self::assertSame(2, $this->cleanup()->runOnce());

        self::assertSame(['gone.com', 'moved.com'], $this->zones->zonesDeleted);
        self::assertSame('not_registered', $this->store->departures[$gone]['outcome']);
        self::assertSame('released', $this->store->departures[$moved]['outcome']);
        $removed = array_values(array_filter($this->audit->events, static fn ($e): bool => $e->type === AuditEventType::DOMAIN_DNS_ZONE_REMOVED));
        self::assertCount(2, $removed);
        self::assertSame(self::ACCOUNT, $removed[0]->accountId);
        self::assertSame(['domain_id' => $gone, 'provider' => 'scripted', 'reason' => 'not_registered'], $removed[0]->details);
    }

    public function testWhileTheRegistryStillSendsTheDomainToUsOrCannotBeReadTheZoneStaysUntilThe30Days(): void
    {
        $ours = $this->departed('still-ours.com');
        $unknown = $this->departed('no-answer.com');
        $this->answers = ['still-ours.com' => RegistryDelegation::delegated(['ns1.paxofi.cloud', 'ns2.other.net'])];
        $cleanup = $this->cleanup();

        self::assertSame(0, $cleanup->runOnce());
        self::assertSame([], $this->zones->zonesDeleted);
        self::assertSame('still_delegated', $this->store->departures[$ours]['code']);
        self::assertSame('registry_unknown', $this->store->departures[$unknown]['code']);

        // Checked at most once a day.
        $this->clock->advance('+20 minutes');
        $this->answers['still-ours.com'] = RegistryDelegation::notRegistered();
        self::assertSame(0, $cleanup->runOnce());

        // The next day the registry no longer lists it: the zone goes.
        $this->clock->advance('+1 day');
        self::assertSame(1, $cleanup->runOnce());
        self::assertSame('not_registered', $this->store->departures[$ours]['outcome']);

        // 30 days after leaving, the zone goes whatever the registry says (PV-351).
        $this->clock->advance('+27 days');
        self::assertSame(1, $cleanup->runOnce());
        self::assertSame('deadline', $this->store->departures[$unknown]['outcome']);
        self::assertSame(['still-ours.com', 'no-answer.com'], $this->zones->zonesDeleted);
    }

    public function testAZoneInUseIsNeverRemoved(): void
    {
        $sameName = $this->departed('taken-again.com', '-40 days', nameInUse: true);
        $renewed = $this->departed('renewed.com', '-40 days', stillLeft: false);

        self::assertSame(0, $this->cleanup()->runOnce());

        self::assertSame([], $this->zones->zonesDeleted);
        self::assertSame('in_use', $this->store->departures[$sameName]['outcome']);
        self::assertSame('in_use', $this->store->departures[$renewed]['outcome']);
    }

    /** PV-401: the name came back to another customer, who has no record of their own there yet. */
    public function testWhenTheNameIsHeldAgainTheRegistryAloneDecides(): void
    {
        $away = $this->departed('held-away.com', '-40 days', nameHeld: true);
        $here = $this->departed('held-here.com', '-40 days', nameHeld: true);
        $this->answers = ['held-away.com' => RegistryDelegation::delegated(['ns1.other-host.net']), 'held-here.com' => RegistryDelegation::delegated(['ns1.paxofi.cloud'])];

        self::assertSame(1, $this->cleanup()->runOnce());

        self::assertSame(['held-away.com'], $this->zones->zonesDeleted, 'a live domain is never cut off by the deadline');
        self::assertSame('released', $this->store->departures[$away]['outcome']);
        self::assertSame([null, 'still_delegated'], [$this->store->departures[$here]['outcome'], $this->store->departures[$here]['code']]);
    }

    public function testAZoneThatCannotBeRemovedIsAuditedAndTriedAgainTheNextDay(): void
    {
        $zones = new ScriptedDnsZones(false, [], deleteZone: JobOutcome::needsStaff('writes_disabled'));
        $id = $this->departed('blocked.com', '-31 days');
        $cleanup = $this->cleanup($zones);

        self::assertSame(0, $cleanup->runOnce());
        self::assertNull($this->store->departures[$id]['outcome']);
        self::assertSame('writes_disabled', $this->store->departures[$id]['code']);
        $left = array_values(array_filter($this->audit->events, static fn ($e): bool => $e->type === AuditEventType::DOMAIN_DNS_ZONE_LEFT));
        self::assertSame(['domain_id' => $id, 'provider' => 'scripted', 'code' => 'writes_disabled'], $left[0]->details);

        $this->clock->advance('+1 day +1 minute');
        $cleanup->runOnce();
        self::assertSame(['blocked.com', 'blocked.com'], $zones->zonesDeleted);
    }

    public function testSimulatedDomainsUseTheSimulatorAndProductionWithoutDnsServersWaits(): void
    {
        $sim = $this->departed('simulate-gone-x.com', simulated: true);
        $delegated = $this->departed('simulate-delegated-y.com', simulated: true);
        $real = $this->departed('real.com');
        $this->answers = ['real.com' => RegistryDelegation::notRegistered()];
        $simulatedZones = new ScriptedDnsZones(true, []);
        $cleanup = new DnsZoneCleanup($this->store, [$simulatedZones], null, new SimulatedRegistryNameServers(), new PaxofiHosts(), AuditFixtures::trail($this->audit), $this->clock);

        self::assertSame(1, $cleanup->runOnce());

        self::assertSame(['simulate-gone-x.com'], $simulatedZones->zonesDeleted);
        self::assertSame('not_registered', $this->store->departures[$sim]['outcome']);
        self::assertSame('still_delegated', $this->store->departures[$delegated]['code']);
        self::assertSame('dns_unavailable', $this->store->departures[$real]['code']);
    }

    public function testRecordsPointingAtAnUnusedPaxofiCloudNameAreFlaggedOnceAndAudited(): void
    {
        $record = static fn (string $type, string $value): DnsRecord => DnsRecord::stored('www', $type, 3600, $value);
        $this->store->records = [
            ['id' => 'r1', 'domain_id' => 'd1', 'account_id' => self::ACCOUNT, 'record' => $record('CNAME', 'old-site.paxoficloud.com')],
            ['id' => 'r2', 'domain_id' => 'd1', 'account_id' => self::ACCOUNT, 'record' => $record('MX', '10 mail.paxofi.com')],
            ['id' => 'r3', 'domain_id' => 'd1', 'account_id' => self::ACCOUNT, 'record' => $record('CNAME', 'cloud.paxofi.com')],
            ['id' => 'r4', 'domain_id' => 'd1', 'account_id' => self::ACCOUNT, 'record' => $record('CNAME', 'ns1.paxofi.cloud')],
            ['id' => 'r5', 'domain_id' => 'd1', 'account_id' => self::ACCOUNT, 'record' => $record('CNAME', 'notpaxofi.com')],
            ['id' => 'r6', 'domain_id' => 'd1', 'account_id' => self::ACCOUNT, 'record' => $record('SRV', '0 5 443 app.paxoficloud.com')],
        ];
        $cleanup = $this->cleanup();

        $cleanup->runOnce();

        self::assertSame(['r1', 'r2', 'r6'], array_keys($this->store->flags));
        $flagged = array_values(array_filter($this->audit->events, static fn ($e): bool => $e->type === AuditEventType::DOMAIN_DNS_RECORD_FLAGGED));
        self::assertCount(3, $flagged);
        self::assertSame(['domain_id' => 'd1', 'record_id' => 'r1', 'reason' => 'unused_paxofi_host'], $flagged[0]->details);

        // The scan runs once a day; a fixed record loses its flag, and nothing is audited twice.
        array_shift($this->store->records);
        $this->clock->advance('+1 day');
        $cleanup->runOnce();
        self::assertSame(['r2', 'r6'], array_keys($this->store->flags));
        self::assertCount(3, array_filter($this->audit->events, static fn ($e): bool => $e->type === AuditEventType::DOMAIN_DNS_RECORD_FLAGGED));
    }

    public function testHostRulesAndRecordTargets(): void
    {
        self::assertTrue(PaxofiHosts::ours('x.paxoficloud.com.'));
        self::assertTrue(PaxofiHosts::ours('PAXOFI.COM'));
        self::assertTrue(PaxofiHosts::ours('web1.paxofi.cloud'));
        self::assertFalse(PaxofiHosts::ours('evilpaxofi.com'));
        $hosts = new PaxofiHosts(['cloud.paxofi.com']);
        self::assertFalse($hosts->unused('cloud.paxofi.com'));
        self::assertFalse($hosts->unused('ns3.paxofi.cloud'));
        self::assertTrue($hosts->unused('old.paxofi.com'));
        self::assertNull(DnsRecord::stored('@', 'A', 3600, '192.0.2.1')->targetHost());
        self::assertSame('mx.example.net', DnsRecord::stored('@', 'MX', 3600, '10 mx.example.net')->targetHost());
    }

    public function testAFailureIsLoggedByClassAndNeverThrown(): void
    {
        $logger = new RecordingLogger();
        $this->departed('boom.com');
        $zones = new class implements DnsZones {
            public function provider(): string
            {
                return 'broken';
            }

            public function simulated(): bool
            {
                return false;
            }

            public function createZone(string $zone): JobOutcome
            {
                return JobOutcome::succeeded();
            }

            public function replaceRecordSet(string $zone, string $name, RecordType $type, array $records): JobOutcome
            {
                return JobOutcome::succeeded();
            }

            public function deleteZone(string $zone): JobOutcome
            {
                throw new \RuntimeException('down');
            }
        };
        $this->answers = ['boom.com' => RegistryDelegation::notRegistered()];

        self::assertSame(0, $this->cleanup($zones, $logger)->runOnce());
        self::assertSame('domain_dns.zone_cleanup_failed', $logger->records[0]['message'] ?? null);
    }
}
