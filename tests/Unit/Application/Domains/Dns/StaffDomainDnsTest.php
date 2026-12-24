<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Dns;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Domains\Abuse\AbuseHoldView;
use PaxofiCloud\Application\Domains\Dns\DnsEdit;
use PaxofiCloud\Application\Domains\Dns\DnsResendResult;
use PaxofiCloud\Application\Domains\Dns\StaffDnsRefused;
use PaxofiCloud\Application\Domains\Dns\StaffDomainDns;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDnsZoneStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\InMemoryStaffDnsStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Staff read a customer's DNS and send a stuck change again (THREAT-MODEL-PROVISIONING.md PV-359 to PV-365, PV-T-DNS1 to PV-T-DNS5). */
final class StaffDomainDnsTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string CUSTOMER = 'd1000000000000000000000000000001';
    private const string SUPPORT = 'b1000000000000000000000000000001';
    private const string OPERATOR = 'b2000000000000000000000000000002';
    private const string CATALOGUE = 'b3000000000000000000000000000003';
    private const string GOOD_CODE = '123456';

    private InMemoryDomainPrivacyStore $domains;
    private InMemoryDnsZoneStore $zones;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private ScriptedRateLimiter $limiter;
    /** @var list<string> */
    private array $codesChecked = [];
    private StaffDomainDns $dns;

    protected function setUp(): void
    {
        $this->domains = new InMemoryDomainPrivacyStore();
        $this->domains->domain(self::DOMAIN, self::ACCOUNT, 'example.com', 'domainnameapi', simulated: true);
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2027-06-01T00:00:00Z');
        $this->zones = new InMemoryDnsZoneStore($this->domains);
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-24T09:00:00Z'));
        $this->limiter = new ScriptedRateLimiter();
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $directory->add(self::OPERATOR, 'active', StaffRole::ProvisioningOperator);
        $directory->add(self::CATALOGUE, 'active', StaffRole::Catalogue);
        $trail = AuditFixtures::trail($this->audit);
        $this->dns = new StaffDomainDns(
            new InMemoryStaffDnsStore($this->zones),
            $this->zones,
            $this->domains,
            new StaffAuthorizer($directory, $trail),
            $this->limiter,
            function (string $staffId, string $code, ClientContext $client): bool {
                $this->codesChecked[] = $code;

                return $code === self::GOOD_CODE;
            },
            $this->clock,
            $trail,
        );
    }

    /** The customer adds a record; the change then stops in the given state. Returns the change's id. */
    private function change(string $value = '192.0.2.1', JobState $state = JobState::NeedsStaff): string
    {
        $record = DnsRecord::parse(['name' => 'www', 'type' => 'A', 'value' => $value], 'example.com');
        $id = $this->zones->apply(DnsEdit::add(self::DOMAIN, self::ACCOUNT, self::CUSTOMER, $record, $this->clock->now()), 500, 120, 3600)->changeIds[0];
        $this->zones->changes[$id] = ['state' => $state, 'attempts' => 5, 'code' => 'writes_disabled', 'next' => null] + $this->zones->changes[$id];

        return $id;
    }

    /** @return array<string, mixed> */
    private function view(mixed $name = 'example.com', string $staff = self::SUPPORT): array
    {
        return $this->dns->view($staff, $name, AuditFixtures::client());
    }

    private function resend(string $changeId, string $code = self::GOOD_CODE): void
    {
        $this->dns->resend(self::OPERATOR, AuditFixtures::client(), ['change_id' => $changeId, 'code' => $code]);
    }

    private static function refusal(callable $call): string
    {
        try {
            $call();
        } catch (StaffDnsRefused $e) {
            return $e->reason;
        }
        self::fail('accepted');
    }

    public function testStaffSeeTheRecordsAndChangesButNotWhoMadeThem(): void
    {
        $id = $this->change();
        $page = $this->view(' Example.COM. ');

        self::assertSame(['domain', 'records', 'changes'], array_keys($page));
        self::assertIsArray($page['domain']);
        self::assertSame(['example.com', 'PXO-2026-000001', 'ada@example.test', null, null], [
            $page['domain']['name'], $page['domain']['order_number'], $page['domain']['owner_email'], $page['domain']['uses_our_nameservers'], $page['domain']['unavailable_reason'],
        ]);
        self::assertIsArray($page['records']);
        self::assertCount(1, $page['records']);
        self::assertSame(
            [['id' => $id, 'name' => 'www', 'type' => 'A', 'state' => 'needs_staff', 'code' => 'writes_disabled', 'requested_at' => '2026-12-24T09:00:00+00:00', 'superseded' => false, 'resendable' => true]],
            $page['changes'],
        );
        self::assertStringNotContainsString(self::CUSTOMER, (string) json_encode($page), 'PV-361: never which person made a change');
    }

    public function testAViewIsAuditedOnceInFiveMinutesWithIdsOnly(): void
    {
        $this->change();
        $this->view();
        $this->view();

        self::assertSame([AuditEventType::CUSTOMER_DNS_VIEWED], $this->audit->types());
        $event = $this->audit->events[0];
        self::assertSame(['subject' => self::SUPPORT, 'domain' => self::DOMAIN], $event->details);
        self::assertSame(self::ACCOUNT, $event->accountId);
    }

    public function testANameNotHeldIsTheSameAnswerAndTheNameIsNotRecorded(): void
    {
        self::assertSame(StaffDnsRefused::NOT_HELD, self::refusal(fn () => $this->view('not-ours.com')));
        // Past the redemption period it has left us.
        $this->clock->setTo(new \DateTimeImmutable('2027-08-01T00:00:00Z'));
        self::assertSame(StaffDnsRefused::NOT_HELD, self::refusal(fn () => $this->view()));

        self::assertSame([AuditEventType::CUSTOMER_DNS_SEARCHED, AuditEventType::CUSTOMER_DNS_SEARCHED], $this->audit->types());
        foreach ($this->audit->events as $event) {
            self::assertSame(['subject' => self::SUPPORT, 'result' => 'not_held'], $event->details);
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function badNames(): iterable
    {
        yield 'part of a name' => ['example'];
        yield 'wildcard' => ['%.com'];
        yield 'star' => ['*.example.com'];
        yield 'empty' => [''];
        yield 'missing' => [null];
        yield 'a list' => [['example.com']];
        yield 'an address' => ['https://example.com/'];
        yield 'new line' => ["example.com\nx"];
        yield 'too long' => [str_repeat('a.', 130) . 'com'];
    }

    #[DataProvider('badNames')]
    public function testOnlyOneFullNameIsAccepted(mixed $name): void
    {
        self::assertSame(StaffDnsRefused::INVALID, self::refusal(fn () => $this->view($name)));
        self::assertSame([], $this->audit->types());
    }

    public function testViewingNeedsCustomerViewAndIsLimited(): void
    {
        try {
            $this->view(staff: self::CATALOGUE);
            self::fail('accepted');
        } catch (StaffPermissionDenied) {
        }
        for ($i = 0; $i < StaffDomainDns::SEARCHES_PER_MINUTE; ++$i) {
            $this->view();
        }
        self::assertSame(StaffDnsRefused::THROTTLED, self::refusal(fn () => $this->view()));
    }

    public function testAStuckChangeIsQueuedAgainWithoutTouchingTheRecords(): void
    {
        $id = $this->change();
        $before = $this->zones->records;
        $this->resend($id);

        $change = $this->zones->changes[$id];
        self::assertSame([JobState::Queued, 0, null], [$change['state'], $change['attempts'], $change['code']]);
        self::assertEquals($before, $this->zones->records, 'PV-363: the records stay the customer\'s');
        self::assertCount(1, $this->zones->changes);
        $event = $this->audit->events[0];
        self::assertSame([AuditEventType::DOMAIN_DNS_CHANGE_RESENT, AuditEvent::SUCCESS, self::ACCOUNT], [$event->type, $event->outcome, $event->accountId]);
        self::assertSame(['actor' => self::OPERATOR, 'change' => $id, 'domain' => self::DOMAIN], $event->details);
    }

    public function testOnlyTheNewestStuckChangeOfAnOpenDomainIsSentAgain(): void
    {
        $old = $this->change();
        $new = $this->change('192.0.2.2');
        self::assertSame(DnsResendResult::SUPERSEDED, self::refusal(fn () => $this->resend($old)));
        self::assertSame(DnsResendResult::NOT_FOUND, self::refusal(fn () => $this->resend(str_repeat('0', 32))));

        $this->domains->held[self::DOMAIN] = new AbuseHoldView(str_repeat('1', 32), 'phishing', 'r', self::OPERATOR, $this->clock->now());
        self::assertSame(DnsResendResult::SUSPENDED, self::refusal(fn () => $this->resend($new)));
        self::assertSame([false, false], array_column((array) $this->view()['changes'], 'resendable'));
        unset($this->domains->held[self::DOMAIN]);
        self::assertSame([true, false], array_column((array) $this->view()['changes'], 'resendable'));

        $this->zones->changes[$new]['state'] = JobState::Failed;
        self::assertSame(DnsResendResult::NOT_WAITING, self::refusal(fn () => $this->resend($new)), 'a refused record is the customer\'s to correct');
        self::assertSame(JobState::NeedsStaff, $this->zones->changes[$old]['state']);
    }

    public function testAnExpiredDomainIsNotSent(): void
    {
        $id = $this->change();
        $this->clock->setTo(new \DateTimeImmutable('2027-07-15T00:00:00Z'));
        self::assertSame(DnsResendResult::UNAVAILABLE, self::refusal(fn () => $this->resend($id)));
        self::assertSame([false], array_column((array) $this->view()['changes'], 'resendable'));
    }

    public function testSendingAgainNeedsTheJobPermissionAFreshCodeAndTheExactFields(): void
    {
        $id = $this->change();
        try {
            $this->dns->resend(self::SUPPORT, AuditFixtures::client(), ['change_id' => $id, 'code' => self::GOOD_CODE]);
            self::fail('accepted');
        } catch (StaffPermissionDenied) {
        }
        self::assertSame(StaffDnsRefused::INVALID, self::refusal(fn () => $this->dns->resend(self::OPERATOR, AuditFixtures::client(), ['change_id' => $id, 'code' => self::GOOD_CODE, 'value' => '192.0.2.9'])));
        self::assertSame([], $this->codesChecked, 'a malformed request never spends a code');
        self::assertSame(StaffDnsRefused::STEP_UP, self::refusal(fn () => $this->resend($id, '000000')));
        self::assertSame(JobState::NeedsStaff, $this->zones->changes[$id]['state']);
        $last = $this->audit->events[count($this->audit->events) - 1];
        self::assertSame([AuditEventType::DOMAIN_DNS_CHANGE_RESENT, AuditEvent::FAILURE, StaffDnsRefused::STEP_UP], [$last->type, $last->outcome, $last->details['reason'] ?? null]);

        for ($i = 0; $i < 3; ++$i) {
            self::refusal(fn () => $this->resend($id, '000000'));
        }
        self::assertSame(StaffDnsRefused::THROTTLED, self::refusal(fn () => $this->resend($id)));
    }
}
