<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Dns\Outside;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\Dns\DomainDns;
use PaxofiCloud\Application\Domains\Dns\DomainDnsRefused;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDnsAccess;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomain;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainRefused;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomains;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDnsZoneStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryHostingSalesStore;
use PaxofiCloud\Tests\Support\InMemoryOutsideDomainStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\OutsideDomainFixtures;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md §4.51: the customer's side of a domain registered elsewhere (PV-T173, PV-T175, PV-T176, PV-T179). */
final class OutsideDomainsTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string OTHER = 'a2000000000000000000000000000002';
    private const string ME = 'd1000000000000000000000000000001';

    private InMemoryOutsideDomainStore $store;
    private InMemoryHostingSalesStore $switch;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private OutsideDomains $domains;

    protected function setUp(): void
    {
        $this->store = new InMemoryOutsideDomainStore();
        $this->switch = new InMemoryHostingSalesStore('on');
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2027-02-01T09:00:00Z'));
        $this->domains = OutsideDomainFixtures::domains($this->store, $this->switch, $this->clock, $this->audit);
    }

    private function add(mixed $name, string $account = self::ACCOUNT): void
    {
        $this->domains->add(self::ME, $account, AuditFixtures::client(), $name);
    }

    private static function refusal(callable $call): OutsideDomainRefused
    {
        try {
            $call();
        } catch (OutsideDomainRefused $e) {
            return $e;
        }
        self::fail('accepted');
    }

    /** @return array<string, mixed> */
    private function first(string $account = self::ACCOUNT): array
    {
        return $this->domains->view($account)['domains'][0] ?? self::fail('no domain');
    }

    public function testAnAddedDomainShowsItsOwnRecordAndNothingElseUntilItIsProven(): void
    {
        $this->add(' Shop-Test.COM. ');
        $this->add('shop-test.com', self::OTHER);

        $shown = $this->first();
        self::assertSame(['shop-test.com', 'waiting', false, null], [$shown['domain'], $shown['state'], $shown['editable'], $shown['removed_after']]);
        self::assertIsArray($shown['record']);
        self::assertSame(['TXT', '_paxoficloud.shop-test.com'], [$shown['record']['type'], $shown['record']['name']]);
        self::assertIsString($shown['record']['value']);
        self::assertMatchesRegularExpression('/^paxoficloud-dns=[a-f0-9]{32}$/D', $shown['record']['value']);
        self::assertNotSame($shown['record'], $this->first(self::OTHER)['record'], 'PV-403: another customer is given another code');
        self::assertSame([AuditEventType::OUTSIDE_DOMAIN_ADDED, AuditEventType::OUTSIDE_DOMAIN_ADDED], $this->audit->types());
        self::assertStringNotContainsString('shop-test.com', (string) json_encode($this->audit->events[0]->details));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function badNames(): iterable
    {
        yield 'not text' => [['shop.com'], OutsideDomainRefused::INVALID];
        yield 'no dot' => ['localhost', OutsideDomainRefused::INVALID];
        yield 'an address' => ['192.0.2.1', OutsideDomainRefused::INVALID];
        yield 'a wildcard' => ['*.shop.com', OutsideDomainRefused::INVALID];
        yield 'a second line' => ["shop.com\nevil.com", OutsideDomainRefused::INVALID];
        yield 'other letters' => ['shöp.com', OutsideDomainRefused::INVALID];
        yield 'ours' => ['paxoficloud.com', OutsideDomainRefused::NOT_ALLOWED];
        yield 'part of ours' => ['pay.paxoficloud.com', OutsideDomainRefused::NOT_ALLOWED];
        yield 'an ending' => ['com.ng', OutsideDomainRefused::NOT_ALLOWED];
        yield 'an ending of another country' => ['co.uk', OutsideDomainRefused::NOT_ALLOWED];
        yield 'part of a domain' => ['www.shop.com', OutsideDomainRefused::SUBDOMAIN];
        yield 'part of a national domain' => ['www.shop.co.uk', OutsideDomainRefused::SUBDOMAIN];
    }

    #[DataProvider('badNames')]
    public function testNamesNobodyMayAdd(mixed $name, string $reason): void
    {
        self::assertSame($reason, self::refusal(fn () => $this->add($name))->reason);
        self::assertSame([], $this->store->domains);
        self::assertSame([AuditEventType::OUTSIDE_DOMAIN_REFUSED], $this->audit->types());
    }

    public function testNationalDomainsAreWholeDomains(): void
    {
        $this->add('shop.co.uk');
        $this->add('shop.com.ng');
        $this->add('xn--shp-sna.com');
        self::assertCount(3, $this->store->domains);
    }

    /** PV-409: a transfer to us is offered only while one can be ordered. */
    public function testTheListSaysWhetherATransferCanBeOrdered(): void
    {
        self::assertTrue($this->domains->view(self::ACCOUNT)['can_transfer']);
        self::assertFalse(OutsideDomainFixtures::domains($this->store, $this->switch, $this->clock, $this->audit, transfersOpen: false)->view(self::ACCOUNT)['can_transfer']);
    }

    /** PV-402: the switch, read each time. */
    public function testOnlyTheOpenSwitchLetsADomainBeAdded(): void
    {
        $cannot = function (): void {
            self::assertFalse($this->domains->view(self::ACCOUNT)['can_add']);
            self::assertSame(OutsideDomainRefused::CLOSED, self::refusal(fn () => $this->add('shop.com'))->reason);
        };
        foreach (['off', null, 'backup', 'paused', 'surprise'] as $level) {
            $this->switch->level = $level;
            $cannot();
        }
        $this->switch->level = 'on';
        $this->switch->fail = true;
        $cannot();
        $this->switch->fail = false;
        $this->switch->level = 'test';
        $cannot();
        $this->switch->listed[self::ACCOUNT] = $this->clock->now();
        self::assertTrue($this->domains->view(self::ACCOUNT)['can_add']);
        $this->add('shop.com');
        self::assertCount(1, $this->store->domains);
    }

    public function testAnAccountKeepsTenAtMostAndEachOnce(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->add("shop-{$i}.com");
        }
        self::assertSame(OutsideDomainRefused::EXISTS, self::refusal(fn () => $this->add('shop-1.com'))->reason);
        self::assertSame(OutsideDomainRefused::FULL, self::refusal(fn () => $this->add('shop-11.com'))->reason);
        $this->add('shop-11.com', self::OTHER);
        $this->domains->remove(self::ME, self::ACCOUNT, AuditFixtures::client(), array_key_first($this->store->domains));
        $this->add('shop-11.com');

        $this->store->ownNames = ['mine.com'];
        $this->domains->remove(self::ME, self::ACCOUNT, AuditFixtures::client(), array_key_last($this->store->domains));
        self::assertSame(OutsideDomainRefused::OWN, self::refusal(fn () => $this->add('mine.com'))->reason);
    }

    public function testRequestsAreLimitedPerAccount(): void
    {
        $this->add('shop.com');
        $id = array_key_first($this->store->domains);
        for ($i = 1; $i < OutsideDomains::REQUESTS_PER_HOUR; $i++) {
            $this->domains->check(self::ACCOUNT, $id);
        }
        $refused = self::refusal(fn () => $this->domains->check(self::ACCOUNT, $id));
        self::assertSame([OutsideDomainRefused::TOO_MANY, 3600], [$refused->reason, $refused->retryAfter]);
        $this->add('shop.com', self::OTHER);
    }

    public function testACheckIsAskedOnceAndNotWhileClosed(): void
    {
        $this->add('shop.com');
        $id = (string) array_key_first($this->store->domains);
        $this->switch->level = 'off';
        self::assertSame(OutsideDomainRefused::CLOSED, self::refusal(fn () => $this->domains->check(self::ACCOUNT, $id))->reason);

        $this->switch->level = 'on';
        $this->domains->check(self::ACCOUNT, $id);
        $asked = $this->store->domains[$id]->checkRequestedAt;
        $this->clock->advance('+60 seconds');
        $this->domains->check(self::ACCOUNT, $id);
        self::assertEquals($asked, $this->store->domains[$id]->checkRequestedAt, 'it keeps its place in the queue');
        self::assertSame('checking', $this->first()['state']);

        // A proven domain is still looked after while the switch is off.
        $this->store->set($id, ['verifiedAt' => $this->clock->now(), 'checkRequestedAt' => null]);
        $this->switch->level = 'off';
        $this->domains->check(self::ACCOUNT, $id);
        self::assertTrue($this->first()['editable']);
        $this->domains->remove(self::ME, self::ACCOUNT, AuditFixtures::client(), $id);
        self::assertSame([$id => 'customer'], $this->store->removed);
    }

    /** PV-409: another account's domain is like one that does not exist. */
    public function testAnotherAccountsDomainIsNotFound(): void
    {
        $this->add('shop.com');
        $id = array_key_first($this->store->domains);
        foreach ([$id, str_repeat('0', 32), 'x', null, ['x']] as $asked) {
            self::assertSame(OutsideDomainRefused::NOT_FOUND, self::refusal(fn () => $this->domains->check(self::OTHER, $asked))->reason);
            self::assertSame(OutsideDomainRefused::NOT_FOUND, self::refusal(fn () => $this->domains->remove(self::ME, self::OTHER, AuditFixtures::client(), $asked))->reason);
        }
        self::assertSame([], $this->domains->view(self::OTHER)['domains']);
        self::assertSame([], $this->store->removed);
    }

    /** PV-411: a suspended domain cannot be removed and added again to get around it. */
    public function testASuspendedDomainStays(): void
    {
        $this->add('shop.com');
        $id = (string) array_key_first($this->store->domains);
        $this->store->set($id, ['verifiedAt' => $this->clock->now(), 'suspendedAt' => $this->clock->now(), 'suspendedBy' => 'b1000000000000000000000000000001']);

        self::assertSame(OutsideDomainRefused::SUSPENDED, self::refusal(fn () => $this->domains->remove(self::ME, self::ACCOUNT, AuditFixtures::client(), $id))->reason);
        self::assertSame(OutsideDomainRefused::SUSPENDED, self::refusal(fn () => $this->domains->check(self::ACCOUNT, $id))->reason);
        self::assertSame('suspended', $this->first()['state']);
        self::assertStringNotContainsString('b1000000000000000000000000000001', (string) json_encode($this->first()));
    }

    /** PV-405: the DNS page changes records of a proven domain only, and only its own account's. */
    public function testRecordsOpenOnceTheDomainIsProven(): void
    {
        $this->add('shop.com');
        $id = (string) array_key_first($this->store->domains);
        $domains = new InMemoryDomainPrivacyStore();
        $zones = new InMemoryDnsZoneStore($domains, $this->store);
        $dns = new DomainDns($zones, $domains, $this->clock, AuditFixtures::trail($this->audit), outside: $this->store);
        $record = ['domain_id' => $id, 'name' => 'www', 'type' => 'A', 'value' => '192.0.2.1'];
        $add = fn (string $account): string => self::dnsRefusal(fn () => $dns->add(self::ME, $account, AuditFixtures::client(), $record));

        self::assertSame(OutsideDomain::UNVERIFIED, $dns->view(self::ACCOUNT, $id)->toArray()['unavailable_reason']);
        self::assertSame(DomainDnsRefused::UNAVAILABLE, $add(self::ACCOUNT));
        self::assertSame([], $zones->records);

        $this->store->set($id, ['verifiedAt' => $this->clock->now()]);
        self::assertSame(DomainDnsRefused::NOT_FOUND, $add(self::OTHER));
        self::assertTrue($dns->add(self::ME, self::ACCOUNT, AuditFixtures::client(), $record)->toArray()['editable']);
        self::assertCount(1, $zones->records);

        foreach ([['suspendedAt' => $this->clock->now()], ['suspendedAt' => null, 'registeredHere' => true]] as $changes) {
            $this->store->set($id, $changes);
            self::assertSame(DomainDnsRefused::UNAVAILABLE, $add(self::ACCOUNT));
        }
        self::assertCount(1, $zones->changes);
    }

    private static function dnsRefusal(callable $call): string
    {
        try {
            $call();
        } catch (DomainDnsRefused $e) {
            return $e->reason;
        }
        self::fail('accepted');
    }

    /** @param array<string, mixed> $changes */
    private function entry(array $changes): OutsideDomain
    {
        return $this->store->put('f1000000000000000000000000000009', self::ACCOUNT, 'shop.com', $changes);
    }

    public function testStatesAndTheThirtyDays(): void
    {
        $now = $this->clock->now();
        self::assertSame('record_missing', $this->entry(['lastCode' => OutsideDomain::MISSING])->toArray($now)['state']);
        self::assertSame('held_here', $this->entry(['lastCode' => OutsideDomain::HELD, 'registeredHere' => true])->toArray($now)['state']);
        self::assertSame('registered_here', $this->entry(['verifiedAt' => $now, 'registeredHere' => true])->toArray($now)['state']);

        self::assertNull($this->entry(['verifiedAt' => $now])->removedAfter(), 'not read yet');
        self::assertNull($this->entry(['verifiedAt' => $now, 'usesOurs' => true])->removedAfter());
        self::assertSame('2027-03-03T09:00:00+00:00', $this->entry(['verifiedAt' => $now, 'usesOurs' => false])->toArray($now)['removed_after']);
        self::assertSame('2027-03-13T09:00:00+00:00', $this->entry(['verifiedAt' => $now, 'usesOurs' => false, 'usedOursAt' => $now->modify('+10 days')])->removedAfter()?->format(\DATE_ATOM));
    }
}
