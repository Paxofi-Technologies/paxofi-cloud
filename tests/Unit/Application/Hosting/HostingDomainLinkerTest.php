<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\HostingLinkStore;
use PaxofiCloud\Application\Contracts\ProvisioningNoticeStore;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Hosting\HostingDomainLinker;
use PaxofiCloud\Application\Hosting\HostingLink;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Hosting\HostedMail;
use PaxofiCloud\Domain\Hosting\HostedSite;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDnsZoneStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryHostingLinks;
use PaxofiCloud\Tests\Support\InMemoryHostingReadings;
use PaxofiCloud\Tests\Support\InMemoryHostingServices;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A new domain is connected to the hosting bought with it, once, and never over the customer's own records (THREAT-MODEL-HOSTING.md HO-99 to HO-101; H-44). */
final class HostingDomainLinkerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string ADDRESS = '203.0.113.10';
    private const string KEY = 'v=DKIM1; k=rsa; p=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA;';
    private const array SITE = ['@ A 203.0.113.10', '@ MX 0 shop-test.com', 'www A 203.0.113.10'];
    private const string SENDER = '@ TXT v=spf1 ip4:203.0.113.10 ~all';
    private const string SIGNING = 'default._domainkey TXT ' . self::KEY;

    private InMemoryDomainPrivacyStore $domains;
    private InMemoryDnsZoneStore $zones;
    private InMemoryHostingReadings $readings;
    private InMemoryHostingLinks $links;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private RecordingLogger $logger;
    private MutableClock $clock;
    private bool $switch = true;
    private ?string $owner = 'ada@example.ng';

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2027-01-02T12:00:00Z'));
        $this->domains = new InMemoryDomainPrivacyStore();
        $this->useOurNameServers(true);
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2028-01-02T12:00:00Z');
        $this->zones = new InMemoryDnsZoneStore($this->domains);
        $this->readings = new InMemoryHostingReadings(new InMemoryHostingServices(), $this->clock->now());
        $site = new HostedSite(self::ADDRESS, new HostedMail(self::ADDRESS, self::KEY));
        $this->links = new InMemoryHostingLinks(new HostingLink(str_repeat('c', 32), self::ACCOUNT, str_repeat('b', 32), 2, self::DOMAIN, $this->clock->now(), $site), $site);
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $this->logger = new RecordingLogger();
    }

    /** Simulated domains use our name servers; one at a registrar that has not said so does not. */
    private function useOurNameServers(bool $ours): void
    {
        $this->domains->domain(self::DOMAIN, self::ACCOUNT, 'shop-test.com', 'domainnameapi', simulated: $ours);
    }

    private function work(?string $advance = null, bool $dnsWrites = true): int
    {
        if ($advance !== null) {
            $this->clock->advance($advance);
        }
        $switches = $this->createStub(SwitchReader::class);
        $switches->method('isOn')->willReturnCallback(fn (OperatingSwitch $s): bool => $s === OperatingSwitch::DnsWrites && $this->switch);
        $owners = $this->createStub(ProvisioningNoticeStore::class);
        $owners->method('hosting')->willReturn(['domain' => 'shop-test.com', 'plan' => 'Starter', 'until' => $this->clock->now(), 'owner_email' => $this->owner, 'owner_name' => 'Ada']);

        return (new HostingDomainLinker($this->links, $this->domains, $this->zones, $this->readings, $owners, $this->outbox, AuditFixtures::trail($this->audit), $switches, $dnsWrites, true, $this->clock, $this->logger))->runOnce();
    }

    /** @param array<string, mixed> $fields */
    private function customerAdds(array $fields): void
    {
        $this->zones->records[bin2hex(random_bytes(16))] = ['domain' => self::DOMAIN, 'account' => self::ACCOUNT, 'record' => DnsRecord::parse($fields, 'shop-test.com')];
    }

    private function customerDeletes(string $name, string $type): void
    {
        $this->zones->records = array_filter($this->zones->records, static fn (array $r): bool => $r['record']->name !== $name || $r['record']->type->value !== $type);
    }

    /** @return list<string> */
    private function lines(): array
    {
        $lines = array_map(static fn (array $r): string => $r['record']->name . ' ' . $r['record']->type->value . ' ' . $r['record']->content, array_values($this->zones->records));
        sort($lines);

        return $lines;
    }

    /** HO-99, HO-101: everything at once, as the system, then one email when visitors are sent here. */
    public function testANewDomainIsConnectedOnceAndTheCustomerIsToldOnce(): void
    {
        self::assertSame(1, $this->work());
        self::assertSame(['@ A 203.0.113.10', '@ MX 0 shop-test.com', self::SENDER, self::SIGNING, 'www A 203.0.113.10'], $this->lines());
        self::assertSame(['system'], array_values(array_unique(array_column($this->zones->changes, 'actor'))));
        self::assertSame([['shop-test.com', '12:02']], $this->readings->soon);
        self::assertCount(1, $this->audit->events);
        $event = $this->audit->events[0];
        self::assertSame([AuditEventType::DOMAIN_DNS_HOSTING_SET_UP, null, self::ACCOUNT, 'system', 0], [$event->type, $event->identityId, $event->accountId, $event->details['actor'], $event->details['removed']]);

        self::assertSame(0, $this->work());
        self::assertSame(1, $this->work('+5 minutes'));
        self::assertSame([], $this->outbox->queued, 'visitors are not sent here yet');
        $this->links->here = true;
        $this->work('+5 minutes');
        self::assertSame([['to' => 'ada@example.ng', 'template' => EmailTemplates::HOSTING_CONNECTED, 'parameters' => ['name' => 'Ada', 'domain' => 'shop-test.com']]], $this->outbox->queued);
        self::assertSame(HostingLinkStore::CONNECTED, $this->links->result);

        $this->zones->records = [];
        self::assertSame(0, $this->work('+1 day'), 'never put back');
        self::assertSame([], $this->lines());
        self::assertCount(1, $this->outbox->queued);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function customersRecords(): iterable
    {
        yield 'a website' => [['type' => 'A', 'value' => '192.0.2.1']];
        yield 'an IPv6 website' => [['type' => 'AAAA', 'value' => '2001:db8::1']];
        yield 'www elsewhere' => [['name' => 'www', 'type' => 'CNAME', 'value' => 'shops.example.com']];
        yield 'every other name' => [['name' => '*', 'type' => 'A', 'value' => '192.0.2.1']];
        yield 'email elsewhere' => [['type' => 'MX', 'priority' => 10, 'value' => 'mail.example.com']];
        yield 'a sender rule' => [['type' => 'TXT', 'value' => 'v=spf1 include:_spf.example.com ~all']];
        yield 'a signing key' => [['name' => 'default._domainkey', 'type' => 'TXT', 'value' => 'v=DKIM1; k=rsa; p=BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB;']];
        yield 'only our website' => [['type' => 'A', 'value' => self::ADDRESS]];
    }

    /**
     * HO-100: nothing is added beside, or instead of, what the customer set.
     *
     * @param array<string, mixed> $record
     */
    #[DataProvider('customersRecords')]
    public function testADomainTheCustomerSetUpIsLeftAlone(array $record): void
    {
        $this->customerAdds($record);
        $before = $this->lines();
        $this->work();
        self::assertSame([$before, [], HostingLinkStore::LEFT_ALONE], [$this->lines(), $this->zones->changes, $this->links->result]);
        $this->links->here = true;
        self::assertSame(0, $this->work('+1 day'));
        self::assertSame([[], []], [$this->outbox->queued, $this->audit->events]);
    }

    /** HO-100: other text records and names say nothing about a website or email, and stay. */
    public function testOtherRecordsStay(): void
    {
        $this->customerAdds(['type' => 'TXT', 'value' => 'google-site-verification=abc']);
        $this->customerAdds(['name' => 'api', 'type' => 'A', 'value' => '192.0.2.1']);
        $this->work();
        self::assertCount(7, $this->lines());
        self::assertContains('api A 192.0.2.1', $this->lines());
        self::assertContains('@ TXT google-site-verification=abc', $this->lines());
    }

    /** HO-99: another company's name servers, then ours; another account's domain never. */
    public function testOnlyADomainOnOurNameServersIsConnected(): void
    {
        $this->useOurNameServers(false);
        $this->work();
        self::assertSame([[], null], [$this->lines(), $this->links->result]);
        $this->useOurNameServers(true);
        $this->work('+30 minutes');
        self::assertCount(5, $this->lines());

        $this->setUp();
        $this->domains->domain(self::DOMAIN, 'a2000000000000000000000000000002', 'shop-test.com', 'domainnameapi', simulated: true);
        $this->work();
        self::assertSame([], $this->lines());
    }

    /** HO-101: the setting and the switch both have to be on; it waits until they are. */
    public function testNothingIsWrittenWhileDnsWritesAreOff(): void
    {
        self::assertSame(0, $this->work(dnsWrites: false));
        $this->switch = false;
        self::assertSame(0, $this->work());
        self::assertSame([[], null, null], [$this->lines(), $this->links->nextAt, $this->links->result]);
        $this->switch = true;
        self::assertSame(1, $this->work());
        self::assertCount(5, $this->lines());
    }

    /** HO-100: the signing key is added when the server has made it, and only the key. */
    public function testTheSigningKeyIsAddedWhenTheServerHasMadeIt(): void
    {
        $this->links->site = new HostedSite(self::ADDRESS, new HostedMail(self::ADDRESS, null));
        $this->work();
        self::assertSame(['@ A 203.0.113.10', '@ MX 0 shop-test.com', self::SENDER, 'www A 203.0.113.10'], $this->lines());
        $this->links->here = true;
        $this->work('+5 minutes');
        self::assertCount(1, $this->outbox->queued);
        self::assertNull($this->links->result, 'the key is still to come');
        $this->links->site = new HostedSite(self::ADDRESS, new HostedMail(self::ADDRESS, self::KEY));
        $this->work('+30 minutes');
        self::assertContains(self::SIGNING, $this->lines());
        $this->work('+5 minutes');
        self::assertSame([HostingLinkStore::CONNECTED, 1, 2], [$this->links->result, count($this->outbox->queued), count($this->audit->events)]);
    }

    /** HO-100: both email records can come later. */
    public function testTheSenderRuleIsAddedWhenTheServerSaysWhoSends(): void
    {
        $this->links->site = new HostedSite(self::ADDRESS, null);
        $this->work();
        self::assertSame(self::SITE, $this->lines());
        $this->links->site = new HostedSite(self::ADDRESS, new HostedMail(self::ADDRESS, self::KEY));
        $this->work('+5 minutes');
        self::assertCount(5, $this->lines());
    }

    /** @return iterable<string, array{string, string, array<string, mixed>|null}> */
    public static function laterChanges(): iterable
    {
        yield 'www deleted' => ['www', 'A', null];
        yield 'the sender rule deleted' => ['@', 'TXT', null];
        yield 'email moved away' => ['@', 'MX', ['type' => 'MX', 'priority' => 10, 'value' => 'mail.example.com']];
        yield 'the website moved away' => ['@', 'A', ['type' => 'A', 'value' => '192.0.2.1']];
        yield 'a sender rule of their own' => ['@', 'TXT', ['type' => 'TXT', 'value' => 'v=spf1 include:_spf.example.com ~all']];
    }

    /**
     * HO-100: what the customer changed after we connected it is not put back, not even with the late signing key.
     *
     * @param array<string, mixed>|null $instead
     */
    #[DataProvider('laterChanges')]
    public function testACustomersLaterChangeIsNeverUndone(string $name, string $type, ?array $instead): void
    {
        $this->links->site = new HostedSite(self::ADDRESS, new HostedMail(self::ADDRESS, null));
        $this->work();
        $this->customerDeletes($name, $type);
        if ($instead !== null) {
            $this->customerAdds($instead);
        }
        $before = $this->lines();
        $this->links->site = new HostedSite(self::ADDRESS, new HostedMail(self::ADDRESS, self::KEY));
        $this->work('+5 minutes');
        $this->work('+5 minutes');
        self::assertSame($before, $this->lines());
        self::assertTrue($this->links->key);
    }

    /** HO-101: stopped after the records were saved and before that was written down. */
    public function testAStopHalfwayDoesNotAddAnythingTwice(): void
    {
        $this->work();
        $lines = $this->lines();
        [$this->links->connectedAt, $this->links->nextAt, $this->links->sender, $this->links->key] = [null, null, false, false];
        $this->work();
        self::assertSame([$lines, 1], [$this->lines(), count($this->audit->events)]);
        self::assertNotNull($this->links->connectedAt);
    }

    /** HO-101: after a week the customer's button is what is left. */
    public function testItGivesUpAfterAWeek(): void
    {
        $this->useOurNameServers(false);
        $this->work();
        $this->work('+7 days');
        self::assertSame(HostingLinkStore::GAVE_UP, $this->links->result);

        $this->setUp();
        $this->links->site = new HostedSite(self::ADDRESS, null);
        $this->work();
        $this->work('+7 days');
        self::assertSame([HostingLinkStore::CONNECTED, []], [$this->links->result, $this->outbox->queued]);
    }

    /** DM-15: a busy hour is waited out; an account without an active owner gets no email. */
    public function testABusyHourAndAMissingOwner(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->zones->changes['x' . $i] = ['domain' => self::DOMAIN, 'account' => self::ACCOUNT, 'name' => 'a' . $i, 'type' => \PaxofiCloud\Domain\Dns\RecordType::A, 'actor' => 'x', 'at' => $this->clock->now(), 'state' => \PaxofiCloud\Domain\Provisioning\JobState::Succeeded, 'attempts' => 1, 'next' => null, 'token' => null, 'until' => null, 'code' => null];
        }
        $this->work();
        self::assertSame([[], null], [$this->lines(), $this->links->connectedAt]);
        $this->work('+61 minutes');
        self::assertCount(5, $this->lines());
        [$this->owner, $this->links->here] = [null, true];
        $this->work('+5 minutes');
        self::assertSame([[], HostingLinkStore::CONNECTED], [$this->outbox->queued, $this->links->result]);
        self::assertCount(1, $this->logger->records);
    }

    /** One service that fails is tried later and does not stop the worker. */
    public function testAFaultIsTriedLater(): void
    {
        $this->audit->fail = true;
        $this->domains->domains[self::DOMAIN]['name'] = 'not a name';
        self::assertSame(1, $this->work());
        self::assertSame('12:30', $this->links->nextAt?->format('H:i'));
        self::assertCount(1, $this->logger->records);
    }
}
