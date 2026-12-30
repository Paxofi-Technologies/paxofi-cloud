<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Dns;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\Dns\Cleanup\DepartedZone;
use PaxofiCloud\Application\Domains\Dns\Cleanup\LeftoverZones;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryOutsideDomainStore;
use PaxofiCloud\Tests\Support\InMemoryZoneCleanupStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedDnsZones;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING §4.50, PV-400 / PV-T172: an earlier holder's records never answer for the next holder. */
final class LeftoverZonesTest extends TestCase
{
    private const string OLD = 'f1000000000000000000000000000001';
    private const string NEW = 'f1000000000000000000000000000002';
    private const string ACCOUNT = 'a1000000000000000000000000000001';

    private InMemoryZoneCleanupStore $store;
    private InMemoryOutsideDomainStore $outside;
    private InMemoryAuditLog $audit;
    private LeftoverZones $leftovers;

    protected function setUp(): void
    {
        $this->store = new InMemoryZoneCleanupStore();
        $this->outside = new InMemoryOutsideDomainStore();
        $this->audit = new InMemoryAuditLog();
        $this->leftovers = new LeftoverZones($this->store, AuditFixtures::trail($this->audit), new MutableClock(new \DateTimeImmutable('2027-02-01T09:00:00Z')), $this->outside);
    }

    private function left(bool $stillLeft = true, bool $nameInUse = false): void
    {
        $this->store->depart(new DepartedZone(self::OLD, self::ACCOUNT, 'again.com', false, new \DateTimeImmutable('2027-01-30T09:00:00Z'), $stillLeft, $nameInUse));
    }

    public function testARegistrationRemovesWhatTheEarlierHolderLeftEvenBeforeTheDepartureWasFound(): void
    {
        $this->left();
        $zones = new ScriptedDnsZones(false, []);

        self::assertNull($this->leftovers->beforeRegistration($zones, 'again.com'));

        self::assertSame(['again.com'], $zones->zonesDeleted);
        self::assertSame('in_use', $this->store->departures[self::OLD]['outcome'], 'the clean-up never touches the new zone');
        self::assertSame([AuditEventType::DOMAIN_DNS_ZONE_REMOVED], $this->audit->types());
        self::assertSame(['domain_id' => self::OLD, 'provider' => 'scripted', 'reason' => 'name_taken_again'], $this->audit->events[0]->details);
        self::assertSame(self::ACCOUNT, $this->audit->events[0]->accountId);
    }

    public function testANameNobodyHeldNeedsNothing(): void
    {
        $this->left();
        $zones = new ScriptedDnsZones(false, []);

        self::assertNull($this->leftovers->beforeRegistration($zones, 'other.com'));
        self::assertNull($this->leftovers->beforeRegistration(new ScriptedDnsZones(true, []), 'again.com'), 'a simulated name is another name');
        self::assertSame([], $zones->zonesDeleted);
        self::assertSame([], $this->audit->events);
    }

    public function testANameACustomerStillHoldsGoesToStaffUntouched(): void
    {
        $this->left(stillLeft: false);
        $zones = new ScriptedDnsZones(false, []);

        $outcome = $this->leftovers->beforeRegistration($zones, 'again.com');

        self::assertSame([JobOutcome::NEEDS_STAFF, 'dns_zone_in_use'], [$outcome?->result, $outcome?->code]);
        self::assertSame([], $zones->zonesDeleted);
    }

    public function testAZoneThatCannotBeRemovedStopsTheNextStepAndStaysOpen(): void
    {
        $this->left();
        $zones = new ScriptedDnsZones(false, [], deleteZone: JobOutcome::retry('transport'));

        self::assertSame(JobOutcome::RETRY, $this->leftovers->beforeRegistration($zones, 'again.com')?->result);
        self::assertSame(JobOutcome::RETRY, $this->leftovers->beforeUse($zones, 'again.com', self::NEW)?->result);
        self::assertNull($this->store->departures[self::OLD]['outcome']);
    }

    public function testADomainThatCameBackIsClearedOnceBeforeItsFirstUse(): void
    {
        $this->left();
        $zones = new ScriptedDnsZones(false, []);

        self::assertNull($this->leftovers->beforeUse($zones, 'again.com', self::NEW));
        self::assertNull($this->leftovers->beforeUse($zones, 'again.com', self::NEW));

        self::assertSame(['again.com'], $zones->zonesDeleted, 'once: afterwards the zone is the new holder\'s');
    }

    public function testTheHoldersOwnRecordsAreNeverRemoved(): void
    {
        $this->left(nameInUse: true);
        $zones = new ScriptedDnsZones(false, []);

        self::assertNull($this->leftovers->beforeUse($zones, 'again.com', self::NEW), 'they already have records there');
        self::assertNull($this->leftovers->beforeUse($zones, 'again.com', self::OLD), 'their own departure');
        self::assertSame([], $zones->zonesDeleted);
    }

    /** PV-410 / PV-T180: a zone kept for a domain registered elsewhere ends when somebody registers the name here. */
    public function testARegistrationEndsAnOutsideZoneOfTheName(): void
    {
        $this->outside->put(self::OLD, self::ACCOUNT, 'again.com', ['verifiedAt' => new \DateTimeImmutable('2027-01-01T00:00:00Z')]);
        $this->outside->put('f1000000000000000000000000000003', self::ACCOUNT, 'again.com');
        $zones = new ScriptedDnsZones(true, []);

        self::assertNull($this->leftovers->beforeRegistration($zones, 'again.com'));
        self::assertNull($this->leftovers->beforeUse($zones, 'again.com', self::NEW));

        self::assertSame(['again.com'], $zones->zonesDeleted, 'once, and never for one that was not proven');
        self::assertSame([self::OLD => 'registered_here'], $this->outside->removed);
    }

    public function testTheOutsideHoldersOwnZoneIsNeverRemovedAndAnEarlierOneIs(): void
    {
        $verified = ['verifiedAt' => new \DateTimeImmutable('2027-01-01T00:00:00Z')];
        $this->outside->put(self::OLD, self::ACCOUNT, 'again.com', $verified);
        $this->outside->put(self::NEW, self::ACCOUNT, 'again.com', $verified);
        $this->outside->removed[self::OLD] = 'proved_again';
        $zones = new ScriptedDnsZones(true, []);

        self::assertNull($this->leftovers->beforeUse($zones, 'again.com', self::NEW));
        self::assertNull($this->leftovers->beforeUse($zones, 'again.com', self::NEW));

        self::assertSame(['again.com'], $zones->zonesDeleted);
        self::assertNotNull($this->outside->find(null, self::NEW));
    }

    public function testAnOutsideZoneThatCannotBeRemovedStopsTheNextStep(): void
    {
        $this->outside->put(self::OLD, self::ACCOUNT, 'again.com', ['verifiedAt' => new \DateTimeImmutable('2027-01-01T00:00:00Z')]);

        self::assertSame(JobOutcome::RETRY, $this->leftovers->beforeRegistration(new ScriptedDnsZones(true, [], deleteZone: JobOutcome::retry('transport')), 'again.com')?->result);
        self::assertSame([], $this->outside->removed);
    }

    /** PV-410 / PV-T180: the customer's own records move with the domain; the zone is not removed. */
    public function testTheSameCustomersRecordsMoveAndTheZoneStays(): void
    {
        $this->outside->put(self::OLD, self::ACCOUNT, 'again.com', ['verifiedAt' => new \DateTimeImmutable('2027-01-01T00:00:00Z')]);
        $this->outside->moves[self::NEW] = self::OLD;
        $zones = new ScriptedDnsZones(true, []);

        self::assertNull($this->leftovers->beforeUse($zones, 'again.com', self::NEW));

        self::assertSame([], $zones->zonesDeleted);
        self::assertSame([AuditEventType::OUTSIDE_DOMAIN_REMOVED], $this->audit->types());
        self::assertSame(['domain' => self::OLD, 'reason' => 'moved_here', 'moved_to' => self::NEW], $this->audit->events[0]->details);
    }
}
