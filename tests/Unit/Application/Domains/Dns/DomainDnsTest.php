<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Dns;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\Dns\DnsEditPlan;
use PaxofiCloud\Application\Domains\Dns\DnsZoneView;
use PaxofiCloud\Application\Domains\Dns\DomainDns;
use PaxofiCloud\Application\Domains\Dns\DomainDnsRefused;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\DnsRecordInvalid;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDnsZoneStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/** A customer reads and changes the records of a domain's zone (domain management threat model DM-1, DM-2, DM-4, DM-14 to DM-16). */
final class DomainDnsTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string OTHER = 'a2000000000000000000000000000002';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string REAL = 'f2000000000000000000000000000002';
    private const string ME = 'd1000000000000000000000000000001';

    private InMemoryDomainPrivacyStore $domains;
    private InMemoryDnsZoneStore $store;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private DomainDns $dns;

    protected function setUp(): void
    {
        $this->domains = new InMemoryDomainPrivacyStore();
        $this->domains->domain(self::DOMAIN, self::ACCOUNT, 'example.com', 'domainnameapi', simulated: true);
        $this->domains->domain(self::REAL, self::ACCOUNT, 'example.net', 'domainnameapi');
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2027-06-01T00:00:00Z');
        $this->store = new InMemoryDnsZoneStore($this->domains);
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-15T09:00:00Z'));
        $this->dns = new DomainDns($this->store, $this->domains, $this->clock, AuditFixtures::trail($this->audit));
    }

    /** @param array<string, mixed> $fields */
    private function add(array $fields = ['name' => 'www', 'type' => 'A', 'value' => '192.0.2.1'], string $account = self::ACCOUNT, string $domain = self::DOMAIN): DnsZoneView
    {
        return $this->dns->add(self::ME, $account, AuditFixtures::client(), ['domain_id' => $domain] + $fields);
    }

    /** @param callable(): mixed $call */
    private static function refusal(callable $call): DomainDnsRefused
    {
        try {
            $call();
        } catch (DomainDnsRefused $e) {
            return $e;
        }
        self::fail('accepted');
    }

    /** @return array<string, mixed> */
    /** @return array<string, string|int|bool> */
    private static function only(DnsZoneView $zone): array
    {
        $records = $zone->toArray()['records'];
        self::assertCount(1, $records);

        return $records[0];
    }

    public function testARecordIsStoredQueuedAndAuditedWithoutItsNameOrValue(): void
    {
        $zone = $this->add(['name' => 'WWW', 'type' => 'a', 'value' => '192.0.2.1', 'ttl' => 600]);

        $view = $zone->toArray();
        self::assertSame(['domain_id' => self::DOMAIN, 'domain' => 'example.com'], array_slice($view, 0, 2));
        self::assertTrue($view['pending']);
        self::assertTrue($view['editable']);
        self::assertSame(DomainDns::MAX_RECORDS, $view['max_records']);
        $record = self::only($zone);
        self::assertSame(['name' => 'www', 'type' => 'A', 'ttl' => 600, 'value' => '192.0.2.1', 'flagged' => false], array_diff_key($record, ['id' => true]));

        // DM-1: one queued change for the record set; nothing reaches a DNS server here.
        self::assertCount(1, $this->store->changes);
        $change = array_values($this->store->changes)[0];
        self::assertSame(['www', 'A', JobState::Queued], [$change['name'], $change['type']->value, $change['state']]);

        $event = $this->audit->events[0];
        self::assertSame([AuditEventType::DOMAIN_DNS_RECORD_ADDED, AuditEvent::SUCCESS], [$event->type, $event->outcome]);
        self::assertSame(['actor' => self::ME, 'domain' => self::DOMAIN, 'record' => $record['id'], 'changes' => 1, 'type' => 'a'], $event->details);
        // DM-4: no domain, record name or value in the audit log.
        $details = (string) json_encode($event->details);
        foreach (['example.com', 'www', '192.0.2.1'] as $secret) {
            self::assertStringNotContainsString($secret, $details);
        }
    }

    public function testRequestsAreCheckedFieldByField(): void
    {
        self::assertSame(DomainDnsRefused::MALFORMED, self::refusal(fn () => $this->dns->add(self::ME, self::ACCOUNT, AuditFixtures::client(), ['type' => 'A', 'value' => '192.0.2.1']))->reason);
        self::assertSame(DomainDnsRefused::MALFORMED, self::refusal(fn () => $this->add(['type' => 'A', 'value' => '192.0.2.1', 'zone' => 'other.com']))->reason);
        self::assertSame(DomainDnsRefused::MALFORMED, self::refusal(fn () => $this->add(domain: 'not-an-id'))->reason);
        self::assertSame(DomainDnsRefused::MALFORMED, self::refusal(fn () => $this->dns->delete(self::ME, self::ACCOUNT, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'record_id' => str_repeat('a', 32), 'type' => 'A']))->reason);
        self::assertSame(DomainDnsRefused::MALFORMED, self::refusal(fn () => $this->dns->update(self::ME, self::ACCOUNT, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'type' => 'A', 'value' => '192.0.2.1']))->reason);

        $invalid = self::refusal(fn () => $this->add(['name' => 'www', 'type' => 'A', 'value' => 'not an address', 'ttl' => 5]));
        self::assertSame(DomainDnsRefused::INVALID, $invalid->reason);
        self::assertSame(['ttl' => DnsRecordInvalid::OUT_OF_RANGE, 'value' => DnsRecordInvalid::INVALID], $invalid->errors);

        self::assertSame([], $this->store->records);
        self::assertSame([], $this->store->changes);
        // A malformed request names no domain and is not audited; an invalid record is.
        self::assertCount(1, $this->audit->events);
        self::assertSame(AuditEventType::DOMAIN_DNS_CHANGE_REFUSED, $this->audit->events[0]->type);
        self::assertSame(DomainDnsRefused::INVALID, $this->audit->events[0]->details['reason'] ?? null);
        self::assertStringNotContainsString('not an address', (string) json_encode($this->audit->events[0]->details));
    }

    public function testAnotherAccountsDomainIsNotFoundLikeAnUnknownOne(): void
    {
        $this->add();
        $theirs = self::refusal(fn () => $this->add(['name' => 'api', 'type' => 'A', 'value' => '192.0.2.9'], self::OTHER));
        $unknown = self::refusal(fn () => $this->add(domain: 'f9999999999999999999999999999999'));
        $read = self::refusal(fn () => $this->dns->view(self::OTHER, self::DOMAIN));
        $recordId = (string) array_key_first($this->store->records);
        $delete = self::refusal(fn () => $this->dns->delete(self::ME, self::OTHER, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'record_id' => $recordId]));

        self::assertSame(array_fill(0, 4, DomainDnsRefused::NOT_FOUND), [$theirs->reason, $unknown->reason, $read->reason, $delete->reason]);
        self::assertCount(1, $this->store->records);
        self::assertSame(DomainDnsRefused::MALFORMED, self::refusal(fn () => $this->dns->view(self::ACCOUNT, ['x']))->reason);
    }

    public function testUpdatesAndDeletesQueueEveryChangedSet(): void
    {
        $this->add();
        $id = (string) array_key_first($this->store->records);
        $update = fn (array $fields): DnsZoneView => $this->dns->update(self::ME, self::ACCOUNT, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'record_id' => $id] + $fields);

        // Same set, new value: one change.
        $update(['name' => 'www', 'type' => 'A', 'value' => '192.0.2.2']);
        self::assertCount(2, $this->store->changes);
        self::assertSame(1, $this->audit->events[1]->details['changes'] ?? null);
        self::assertSame(AuditEventType::DOMAIN_DNS_RECORD_UPDATED, $this->audit->events[1]->type);

        // Moved to another name and type: the old set and the new one both change.
        $zone = $update(['name' => 'shop', 'type' => 'CNAME', 'value' => 'shops.host.net']);
        self::assertCount(4, $this->store->changes);
        self::assertSame(2, $this->audit->events[2]->details['changes'] ?? null);
        self::assertSame($id, self::only($zone)['id'], 'an update keeps the record id');

        self::assertSame(DomainDnsRefused::UNCHANGED, self::refusal(fn () => $update(['name' => 'shop', 'type' => 'CNAME', 'value' => 'shops.host.net']))->reason);
        self::assertSame(DomainDnsRefused::RECORD_NOT_FOUND, self::refusal(fn () => $this->dns->update(self::ME, self::ACCOUNT, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'record_id' => str_repeat('b', 32), 'type' => 'A', 'value' => '192.0.2.1']))->reason);

        $deleted = $this->dns->delete(self::ME, self::ACCOUNT, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'record_id' => $id]);
        self::assertSame([], $deleted->toArray()['records']);
        self::assertCount(5, $this->store->changes);
        $last = end($this->audit->events);
        self::assertInstanceOf(AuditEvent::class, $last);
        self::assertSame(AuditEventType::DOMAIN_DNS_RECORD_DELETED, $last->type);
        self::assertArrayNotHasKey('type', $last->details);
    }

    public function testARecordSetSharesOneTtl(): void
    {
        $this->add(['name' => 'www', 'type' => 'A', 'value' => '192.0.2.1', 'ttl' => 600]);
        $zone = $this->add(['name' => 'www', 'type' => 'A', 'value' => '192.0.2.2', 'ttl' => 900]);

        $ttls = array_column($zone->toArray()['records'], 'ttl');
        self::assertSame([900, 900], $ttls);
    }

    public function testZoneRulesAreChecked(): void
    {
        $this->add();
        self::assertSame(DomainDnsRefused::DUPLICATE, self::refusal(fn () => $this->add())->reason);
        self::assertSame(DomainDnsRefused::CNAME_CONFLICT, self::refusal(fn () => $this->add(['name' => 'www', 'type' => 'CNAME', 'value' => 'host.net']))->reason);
        self::assertSame(DomainDnsRefused::CNAME_CONFLICT, $this->audit->events[2]->details['reason'] ?? null);
    }

    public function testAZoneHoldsAtMostFiveHundredRecords(): void
    {
        for ($i = 0; $i < DomainDns::MAX_RECORDS; $i++) {
            $this->store->records['a' . sprintf('%031x', $i + 1)] = ['domain' => self::DOMAIN, 'account' => self::ACCOUNT, 'record' => DnsRecord::stored('r' . $i, 'A', 3600, '192.0.2.1')];
        }

        self::assertSame(DomainDnsRefused::ZONE_FULL, self::refusal(fn () => $this->add())->reason);
        // A full zone can still be changed in place and emptied.
        $this->dns->update(self::ME, self::ACCOUNT, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'record_id' => 'a' . sprintf('%031x', 1), 'name' => 'r0', 'type' => 'A', 'value' => '192.0.2.7']);
        $this->dns->delete(self::ME, self::ACCOUNT, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'record_id' => 'a' . sprintf('%031x', 2)]);
        self::assertCount(DomainDns::MAX_RECORDS - 1, $this->store->records);
    }

    public function testAnAccountMakesAtMostOneHundredAndTwentyChangesAnHour(): void
    {
        for ($i = 0; $i < DomainDns::LIMIT; $i++) {
            $this->add(['name' => 'h' . $i, 'type' => 'A', 'value' => '192.0.2.1']);
            $this->clock->advance('+10 seconds');
        }

        $limited = self::refusal(fn () => $this->add(['name' => 'one-more', 'type' => 'A', 'value' => '192.0.2.1']));
        self::assertSame(DomainDnsRefused::TOO_MANY, $limited->reason);
        // The oldest change was made 1200 seconds ago, so it leaves the hour in 2400 seconds.
        self::assertSame(DomainDns::WINDOW_SECONDS - DomainDns::LIMIT * 10, $limited->retryAfter);

        $this->clock->advance('+' . $limited->retryAfter . ' seconds');
        $this->add(['name' => 'one-more', 'type' => 'A', 'value' => '192.0.2.1']);
        self::assertCount(DomainDns::LIMIT + 1, $this->store->records);
    }

    public function testOnlySimulatedDomainsInGraceOrBeforeCanBeChanged(): void
    {
        $real = $this->dns->view(self::ACCOUNT, self::REAL)->toArray();
        self::assertFalse($real['editable']);
        self::assertSame(DnsEditPlan::NOT_LIVE, $real['unavailable_reason']);
        self::assertSame(DomainDnsRefused::UNAVAILABLE, self::refusal(fn () => $this->add(domain: self::REAL))->reason);

        // Within grace a change is still allowed; once grace has ended it is not.
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-12-01T00:00:00Z');
        $this->add();
        $this->domains->graceDays[self::DOMAIN] = 10;
        self::assertSame(DomainDnsRefused::UNAVAILABLE, self::refusal(fn () => $this->add(['name' => 'api', 'type' => 'A', 'value' => '192.0.2.1']))->reason);
        self::assertSame(DnsEditPlan::EXPIRED, $this->dns->view(self::ACCOUNT, self::DOMAIN)->toArray()['unavailable_reason']);
    }

    public function testTheViewShowsAProblemUntilTheSetSucceedsAgain(): void
    {
        $this->add();
        $first = (string) array_key_first($this->store->changes);
        $this->store->changes[$first]['state'] = JobState::Failed;
        $view = $this->dns->view(self::ACCOUNT, self::DOMAIN)->toArray();
        self::assertSame([false, 'failed'], [$view['pending'], $view['problem']]);

        $this->add(['name' => 'www', 'type' => 'A', 'value' => '192.0.2.2']);
        self::assertTrue($this->dns->view(self::ACCOUNT, self::DOMAIN)->toArray()['pending']);
        $second = (string) array_key_last($this->store->changes);
        $this->store->changes[$second]['state'] = JobState::Succeeded;
        $view = $this->dns->view(self::ACCOUNT, self::DOMAIN)->toArray();
        self::assertSame([false, null], [$view['pending'], $view['problem']]);
    }
}
