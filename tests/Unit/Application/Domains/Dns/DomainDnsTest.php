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
use PaxofiCloud\Domain\Hosting\HostedMail;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Application\Domains\Dns\OurNameServers;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDnsZoneStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryHostingReadings;
use PaxofiCloud\Tests\Support\InMemoryHostingServices;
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
    private InMemoryHostingReadings $hosting;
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
        $this->hosting = new InMemoryHostingReadings(new InMemoryHostingServices(), $this->clock->now());
        $this->dns = new DomainDns($this->store, $this->domains, $this->clock, AuditFixtures::trail($this->audit), $this->hosting);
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

    public function testOnlyDomainsOnOurNameServersInGraceOrBeforeCanBeChanged(): void
    {
        $real = $this->dns->view(self::ACCOUNT, self::REAL)->toArray();
        self::assertFalse($real['editable']);
        self::assertSame(DnsEditPlan::ELSEWHERE, $real['unavailable_reason']);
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

    private const string MICROSOFT = 'example-com.mail.protection.outlook.com';

    /** @param array<string, mixed> $more */
    private function setUpEmail(array $more = [], string $account = self::ACCOUNT, string $domain = self::DOMAIN): DnsZoneView
    {
        return $this->dns->setUpEmail(self::ME, $account, AuditFixtures::client(), $more + ['domain_id' => $domain, 'provider' => 'google', 'plan' => str_repeat('0', 64)]);
    }

    /** @param array<string, mixed> $input */
    private function plan(array $input = ['provider' => 'google']): string
    {
        $plan = $this->dns->previewEmail(self::ACCOUNT, ['domain_id' => self::DOMAIN] + $input)['plan'];
        self::assertIsString($plan);

        return $plan;
    }

    /** @return list<string> */
    private function lines(): array
    {
        $lines = array_map(static fn (array $r): string => $r['record']->name . ' ' . $r['record']->type->value . ' ' . $r['record']->content, array_values($this->store->records));
        sort($lines);

        return $lines;
    }

    /** PV-368, PV-372, PV-373. */
    public function testEmailIsShownThenSetUpInOneStep(): void
    {
        $this->add();
        $before = $this->store->changes;
        $preview = $this->dns->previewEmail(self::ACCOUNT, ['domain_id' => self::DOMAIN, 'provider' => 'google']);
        self::assertSame([
            ['name' => '@', 'type' => 'MX', 'ttl' => 3600, 'value' => 'smtp.google.com', 'priority' => 1],
            ['name' => '@', 'type' => 'TXT', 'ttl' => 3600, 'value' => 'v=spf1 include:_spf.google.com ~all'],
        ], $preview['added']);
        self::assertSame([[], null, false], [$preview['removed'], $preview['changed'], $preview['up_to_date']]);
        self::assertSame($before, $this->store->changes, 'a preview writes nothing');

        $this->setUpEmail(['plan' => $preview['plan']]);
        self::assertSame(['@ MX 1 smtp.google.com', '@ TXT v=spf1 include:_spf.google.com ~all', 'www A 192.0.2.1'], $this->lines());
        self::assertCount(3, $this->store->changes);
        $event = $this->audit->events[1];
        self::assertSame([AuditEventType::DOMAIN_DNS_EMAIL_SET_UP, AuditEvent::SUCCESS], [$event->type, $event->outcome]);
        self::assertSame(['actor' => self::ME, 'domain' => self::DOMAIN, 'provider' => 'google', 'added' => 2, 'changed' => 0, 'removed' => 0, 'changes' => 2], $event->details);

        // Again: already right, so there is nothing to write.
        self::assertSame(DomainDnsRefused::UNCHANGED, self::refusal(fn () => $this->setUpEmail(['plan' => $this->plan()]))->reason);
    }

    /** PV-369 to PV-371. */
    public function testOldMailServersNeedATickAndNothingElseIsTouched(): void
    {
        $key = 'v=DKIM1; k=rsa; p=' . str_repeat('A', 216);
        foreach ([
            ['type' => 'MX', 'priority' => 10, 'value' => 'mail.old.example'],
            ['name' => 'team', 'type' => 'MX', 'priority' => 10, 'value' => 'mail.old.example'],
            ['name' => 'autodiscover', 'type' => 'A', 'value' => '192.0.2.7'],
            ['type' => 'A', 'value' => '192.0.2.1'],
            ['type' => 'TXT', 'value' => 'v=spf1 ip4:192.0.2.1 -all', 'ttl' => 600],
            ['type' => 'TXT', 'value' => 'some-other-code', 'ttl' => 600],
            ['name' => 'old._domainkey', 'type' => 'TXT', 'value' => $key],
        ] as $fields) {
            $this->add($fields);
        }
        $already = count($this->store->changes);
        $input = ['provider' => 'microsoft', 'mail_host' => self::MICROSOFT, 'verification' => 'MS=ms12345678'];
        $input['plan'] = $this->plan($input);
        $records = $this->store->records;
        self::assertSame(DomainDnsRefused::CONFIRM_REMOVAL, self::refusal(fn () => $this->setUpEmail($input))->reason);
        self::assertSame($records, $this->store->records);

        $this->setUpEmail($input + ['replace' => true]);
        self::assertSame([
            '@ A 192.0.2.1',
            '@ MX 0 ' . self::MICROSOFT,
            '@ TXT MS=ms12345678',
            '@ TXT some-other-code',
            '@ TXT v=spf1 ip4:192.0.2.1 include:spf.protection.outlook.com -all',
            'autodiscover CNAME autodiscover.outlook.com',
            'old._domainkey TXT ' . $key,
            'team MX 10 mail.old.example',
        ], $this->lines());
        // PV-372: the address at autodiscover goes before the name that replaces it.
        $sets = array_map(static fn (array $c): string => $c['name'] . ' ' . $c['type']->value, array_slice(array_values($this->store->changes), $already));
        self::assertSame(['@ MX', 'autodiscover A', 'autodiscover CNAME', '@ TXT'], $sets);
        foreach ($this->store->records as $r) {
            if ($r['record']->name === '@' && $r['record']->type->value === 'TXT') {
                self::assertSame(600, $r['record']->ttl, 'the text records keep their TTL');
            }
        }
    }

    public function testGooglesOlderMailServersAreKept(): void
    {
        $this->add(['type' => 'MX', 'priority' => 1, 'value' => 'aspmx.l.google.com']);
        $this->add(['type' => 'MX', 'priority' => 5, 'value' => 'alt1.aspmx.l.google.com']);
        $this->setUpEmail(['plan' => $this->plan()]);
        self::assertSame(['@ MX 1 aspmx.l.google.com', '@ MX 5 alt1.aspmx.l.google.com', '@ TXT v=spf1 include:_spf.google.com ~all'], $this->lines());
    }

    /** PV-T-DNS8. */
    public function testAPlanTheCustomerDidNotSeeIsNotApplied(): void
    {
        $plan = $this->plan();
        $this->add(['type' => 'MX', 'priority' => 10, 'value' => 'mail.new.example']);
        $records = $this->store->records;
        self::assertSame(DomainDnsRefused::PLAN_CHANGED, self::refusal(fn () => $this->setUpEmail(['plan' => $plan, 'replace' => true]))->reason);
        self::assertSame($records, $this->store->records);
        self::assertSame(DomainDnsRefused::PLAN_CHANGED, $this->audit->events[1]->details['reason'] ?? null);
    }

    /** PV-370. */
    public function testASenderRuleWeCannotSafelyExtendIsRefused(): void
    {
        $this->add(['type' => 'TXT', 'value' => 'v=spf1 a ~all']);
        $this->add(['type' => 'TXT', 'value' => 'v=spf1 mx ~all']);
        self::assertSame(DomainDnsRefused::SPF_MULTIPLE, self::refusal(fn () => $this->plan())->reason);

        $this->store->records = [];
        $this->add(['type' => 'TXT', 'value' => 'v=spf1 ' . implode(' ', array_map(static fn (int $n): string => "include:s$n.example", range(1, 10))) . ' ~all']);
        self::assertSame(DomainDnsRefused::SPF_TOO_MANY, self::refusal(fn () => $this->plan())->reason);
    }

    /** PV-366, PV-372. */
    public function testEmailSetUpFollowsTheSameLimits(): void
    {
        self::assertSame(DomainDnsRefused::NOT_FOUND, self::refusal(fn () => $this->setUpEmail(account: self::OTHER))->reason);
        self::assertSame(DomainDnsRefused::NOT_FOUND, self::refusal(fn () => $this->dns->previewEmail(self::OTHER, ['domain_id' => self::DOMAIN, 'provider' => 'google']))->reason);
        self::assertSame(DomainDnsRefused::UNAVAILABLE, self::refusal(fn () => $this->setUpEmail(domain: self::REAL))->reason);
        self::assertSame(DomainDnsRefused::MALFORMED, self::refusal(fn () => $this->setUpEmail(['plan' => 'x']))->reason);
        self::assertSame(DomainDnsRefused::MALFORMED, self::refusal(fn () => $this->setUpEmail(['replace' => 'yes']))->reason);
        self::assertSame(DomainDnsRefused::MALFORMED, self::refusal(fn () => $this->setUpEmail(['value' => 'x']))->reason);
        self::assertSame(['mail_host' => DnsRecordInvalid::REQUIRED], self::refusal(fn () => $this->setUpEmail(['provider' => 'microsoft']))->errors);

        for ($i = 0; $i < DomainDns::LIMIT - 1; $i++) {
            $this->add(['name' => 'h' . $i, 'type' => 'A', 'value' => '192.0.2.1']);
        }
        $records = $this->store->records;
        $refused = self::refusal(fn () => $this->setUpEmail(['plan' => $this->plan()]));
        self::assertSame([DomainDnsRefused::TOO_MANY, true], [$refused->reason, $refused->retryAfter > 0]);
        self::assertSame($records, $this->store->records, 'one change left is not enough for two: none is made');
    }

    /**
     * PV-397: a real domain's records can be changed once it uses our name
     * servers or a change to them is waiting, and no longer once it has left them.
     */
    public function testARealDomainIsManagedHereWhileItUsesOurNameServers(): void
    {
        $this->nameServers('c1', OurNameServers::HOSTS, JobState::Queued);
        $this->add(domain: self::REAL);
        $this->nameServers('c1', OurNameServers::HOSTS, JobState::Succeeded);
        self::assertTrue($this->dns->view(self::ACCOUNT, self::REAL)->toArray()['editable']);
        $this->hosting->addresses[self::ACCOUNT . ':example.net'] = '203.0.113.10';
        self::assertNotSame([], $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::REAL])['added'], 'its hosting can be pointed in one step');

        $this->clock->advance('+1 hour');
        $this->nameServers('c2', ['ns1.other.net', 'ns2.other.net'], JobState::Queued);
        self::assertTrue($this->dns->view(self::ACCOUNT, self::REAL)->toArray()['editable'], 'ours still answer until the change is made');
        $this->nameServers('c2', ['ns1.other.net', 'ns2.other.net'], JobState::Succeeded);
        self::assertSame(DnsEditPlan::ELSEWHERE, $this->dns->view(self::ACCOUNT, self::REAL)->toArray()['unavailable_reason']);
        $this->clock->advance('+1 hour');
        $this->nameServers('c3', OurNameServers::HOSTS, JobState::Failed);
        self::assertSame(DomainDnsRefused::UNAVAILABLE, self::refusal(fn () => $this->add(domain: self::REAL))->reason, 'a change that did not happen counts for nothing');
    }

    /** @param list<string> $hosts */
    private function nameServers(string $id, array $hosts, JobState $state): void
    {
        $this->domains->nameServerChanges[$id] = [
            'domain' => self::REAL, 'account' => self::ACCOUNT, 'hosts' => $hosts, 'actor' => self::ME, 'at' => $this->clock->now(),
            'state' => $state, 'attempts' => 1, 'next' => null, 'token' => null, 'until' => null, 'code' => null,
        ];
    }

    /** @param array<string, mixed> $input */
    private function point(array $input, string $account = self::ACCOUNT, string $domain = self::DOMAIN): DnsZoneView
    {
        return $this->dns->setUpHosting(self::ME, $account, AuditFixtures::client(), $input + ['domain_id' => $domain, 'mail' => true, 'plan' => str_repeat('0', 64)]);
    }

    /** THREAT-MODEL-HOSTING.md HO-38: an empty zone gets the website and the email. */
    public function testADomainIsPointedToItsHostingInOneStep(): void
    {
        $this->hosting->addresses[self::ACCOUNT . ':example.com'] = '203.0.113.10';
        $preview = $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN]);
        self::assertSame([true, false, false], [$preview['mail'], $preview['mail_elsewhere'], $preview['up_to_date']]);
        self::assertSame([], $this->store->records, 'a preview writes nothing');
        $this->point(['plan' => $preview['plan']]);
        self::assertSame(['@ A 203.0.113.10', '@ MX 0 example.com', 'www A 203.0.113.10'], $this->lines());
        self::assertSame([['example.com', '09:02']], $this->hosting->soon);
        $event = $this->audit->events[0];
        self::assertSame(AuditEventType::DOMAIN_DNS_HOSTING_SET_UP, $event->type);
        self::assertSame(['actor' => self::ME, 'domain' => self::DOMAIN, 'mail' => true, 'added' => 3, 'changed' => 0, 'removed' => 0, 'changes' => 3], $event->details);
        $again = $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN]);
        self::assertSame([true, true, false], [$again['up_to_date'], $again['mail'], $again['mail_elsewhere']]);
    }

    /** HO-21, HO-38, H-14: records already there go only with a tick, and email elsewhere stays unless asked. */
    public function testRecordsAlreadyThereAreNeverReplacedSilently(): void
    {
        $this->hosting->addresses[self::ACCOUNT . ':example.com'] = '203.0.113.10';
        foreach ([
            ['type' => 'A', 'value' => '192.0.2.1'],
            ['type' => 'AAAA', 'value' => '2001:db8::1'],
            ['type' => 'MX', 'priority' => 1, 'value' => 'smtp.google.com'],
            ['type' => 'TXT', 'value' => 'v=spf1 include:_spf.google.com ~all'],
            ['name' => 'www', 'type' => 'CNAME', 'value' => 'shops.example.net'],
            ['name' => 'blog', 'type' => 'A', 'value' => '192.0.2.9'],
        ] as $record) {
            $this->add($record);
        }
        $before = $this->lines();
        $preview = $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN]);
        self::assertSame([false, true], [$preview['mail'], $preview['mail_elsewhere']]);
        $input = ['mail' => false, 'plan' => $preview['plan']];
        self::assertSame(DomainDnsRefused::CONFIRM_REMOVAL, self::refusal(fn () => $this->point($input))->reason);
        self::assertSame(DomainDnsRefused::PLAN_CHANGED, self::refusal(fn () => $this->point(['mail' => true, 'replace' => true] + $input))->reason, 'the email choice is part of what was shown');
        self::assertSame($before, $this->lines());
        $this->point($input + ['replace' => true]);
        self::assertSame(['@ A 203.0.113.10', '@ MX 1 smtp.google.com', '@ TXT v=spf1 include:_spf.google.com ~all', 'blog A 192.0.2.9', 'www A 203.0.113.10'], $this->lines());
        $mail = $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN, 'mail' => true]);
        $this->point(['plan' => $mail['plan'], 'replace' => true]);
        self::assertContains('@ MX 0 example.com', $this->lines());
        self::assertNotContains('@ MX 1 smtp.google.com', $this->lines());
    }

    private const string KEY = 'v=DKIM1; k=rsa; p=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA;';

    /** HO-79: a sender rule and a signing key come with the email, and only with it. */
    public function testTheEmailRecordsComeWithTheEmail(): void
    {
        $this->hosting->addresses[self::ACCOUNT . ':example.com'] = '203.0.113.10';
        $this->hosting->mail = new HostedMail('203.0.113.25', self::KEY);
        $site = $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN, 'mail' => false]);
        self::assertIsArray($site['added']);
        self::assertSame([['name' => '@', 'type' => 'A', 'ttl' => 3600, 'value' => '203.0.113.10'], ['name' => 'www', 'type' => 'A', 'ttl' => 3600, 'value' => '203.0.113.10']], $site['added']);
        $preview = $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN]);
        $this->point(['plan' => $preview['plan']]);
        self::assertSame(['@ A 203.0.113.10', '@ MX 0 example.com', '@ TXT v=spf1 ip4:203.0.113.25 ~all', 'default._domainkey TXT ' . self::KEY, 'www A 203.0.113.10'], $this->lines());
        self::assertTrue($this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN])['up_to_date']);

        // The server makes a new key: the old one goes only with a tick.
        $this->hosting->mail = new HostedMail('203.0.113.25', str_replace('AAAA;', 'BBBB;', self::KEY));
        $again = $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN]);
        self::assertSame(DomainDnsRefused::CONFIRM_REMOVAL, self::refusal(fn () => $this->point(['plan' => $again['plan']]))->reason);
        $this->point(['plan' => $again['plan'], 'replace' => true]);
        self::assertContains('default._domainkey TXT ' . str_replace('AAAA;', 'BBBB;', self::KEY), $this->lines());
        self::assertNotContains('default._domainkey TXT ' . self::KEY, $this->lines());
    }

    /** HO-79, PV-370: the customer's other senders stay, and two rules are theirs to sort out. */
    public function testTheSenderRuleIsExtendedAndTwoRulesDoNotStopTheWebsite(): void
    {
        $this->hosting->addresses[self::ACCOUNT . ':example.com'] = '203.0.113.10';
        $this->hosting->mail = new HostedMail('203.0.113.25', null);
        $this->add(['type' => 'TXT', 'value' => 'v=spf1 include:shop.example -all']);
        $preview = $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN]);
        $this->point(['plan' => $preview['plan']]);
        self::assertContains('@ TXT v=spf1 include:shop.example ip4:203.0.113.25 -all', $this->lines());
        self::assertSame(1, $this->audit->events[count($this->audit->events) - 1]->details['changed'] ?? null);

        $this->store->records = [];
        $this->add(['type' => 'TXT', 'value' => 'v=spf1 a ~all']);
        $this->add(['type' => 'TXT', 'value' => 'v=spf1 mx ~all']);
        $site = $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN]);
        self::assertSame([false, false, null], [$site['mail'], $site['mail_elsewhere'], $site['changed']]);
        self::assertSame(DomainDnsRefused::SPF_MULTIPLE, self::refusal(fn () => $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN, 'mail' => true]))->reason);
    }

    /** HO-38: www that follows the domain is left alone. */
    public function testWwwThatFollowsTheDomainStays(): void
    {
        $this->hosting->addresses[self::ACCOUNT . ':example.com'] = '203.0.113.10';
        $this->add(['name' => 'www', 'type' => 'CNAME', 'value' => 'example.com']);
        $preview = $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN, 'mail' => false]);
        self::assertSame([['name' => '@', 'type' => 'A', 'ttl' => 3600, 'value' => '203.0.113.10']], $preview['added']);
        self::assertSame([], $preview['removed']);
    }

    /** H-01, HO-38. */
    public function testPointingIsRefusedWithoutHostingOrForAnotherAccount(): void
    {
        self::assertSame(DomainDnsRefused::NOT_HOSTED, self::refusal(fn () => $this->point([]))->reason);
        self::assertSame(DomainDnsRefused::NOT_HOSTED, self::refusal(fn () => $this->dns->previewHosting(self::ACCOUNT, ['domain_id' => self::DOMAIN]))->reason);
        $this->hosting->addresses[self::ACCOUNT . ':example.com'] = '203.0.113.10';
        $this->hosting->addresses[self::ACCOUNT . ':example.net'] = '203.0.113.10';
        self::assertSame(DomainDnsRefused::NOT_FOUND, self::refusal(fn () => $this->point([], self::OTHER))->reason);
        self::assertSame(DomainDnsRefused::NOT_FOUND, self::refusal(fn () => $this->dns->previewHosting(self::OTHER, ['domain_id' => self::DOMAIN]))->reason);
        self::assertSame(DomainDnsRefused::UNAVAILABLE, self::refusal(fn () => $this->point([], domain: self::REAL))->reason);
        foreach ([['mail' => 'yes'], ['plan' => 'x'], ['address' => '192.0.2.1'], ['replace' => 1]] as $bad) {
            self::assertSame(DomainDnsRefused::MALFORMED, self::refusal(fn () => $this->point($bad))->reason);
        }
    }
}
