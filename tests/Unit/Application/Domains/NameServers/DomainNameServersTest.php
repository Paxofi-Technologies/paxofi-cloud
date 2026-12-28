<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\NameServers;

use PaxofiCloud\Application\Domains\Abuse\AbuseHoldView;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServers;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServersRefused;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Identity\AccountOwner;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FlagRecentSignInChanges;
use PaxofiCloud\Tests\Support\InMemoryAccountOwners;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainNameServerStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryIdentityStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PHPUnit\Framework\TestCase;

/** A customer asks for a name server change (THREAT-MODEL-PROVISIONING.md PV-165 to PV-169, PV-174, PV-175; PV-T96, PV-T97, PV-T100). */
final class DomainNameServersTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string OTHER = 'a2000000000000000000000000000002';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string ME = 'd1000000000000000000000000000001';

    private InMemoryDomainPrivacyStore $domains;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private MutableClock $clock;
    private DomainNameServers $service;

    protected function setUp(): void
    {
        $this->domains = new InMemoryDomainPrivacyStore();
        $this->domains->domain(self::DOMAIN, self::ACCOUNT, 'example.com', 'domainnameapi');
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2027-06-01T00:00:00Z');
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $identities = new InMemoryIdentityStore();
        $identities->identities[self::ME] = [
            'id' => self::ME, 'email' => 'ada@example.ng', 'lookup' => (new EmailAddress('ada@example.ng'))->hash(), 'full_name' => 'Ada Okafor',
            'phone' => '+2348012345678', 'password_hash' => 'x', 'status' => 'active', 'terms' => '2026-10-01', 'verified_at' => null, 'account_id' => self::ACCOUNT,
        ];
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-14T09:00:00Z'));
        $this->service = new DomainNameServers(
            new InMemoryDomainNameServerStore($this->domains),
            $this->domains,
            $this->clock,
            AuditFixtures::trail($this->audit),
            AuditFixtures::alerts($identities, $this->outbox),
        );
    }

    /** @param array<array-key, mixed> $input */
    private function refusal(array $input, string $account = self::ACCOUNT): DomainNameServersRefused
    {
        try {
            $this->service->request(self::ME, $account, AuditFixtures::client(), $input);
        } catch (DomainNameServersRefused $e) {
            return $e;
        }
        self::fail('accepted');
    }

    /** @param list<string> $hosts */
    private function ask(array $hosts = ['ns1.host.net', 'ns2.host.net']): \PaxofiCloud\Application\Domains\Privacy\OwnedDomain
    {
        return $this->service->request(self::ME, self::ACCOUNT, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'nameservers' => $hosts]);
    }

    public function testChangesWaitFortyEightHoursAfterAnAddressChangeOrASupportRecovery(): void
    {
        $flags = new FlagRecentSignInChanges();
        $service = new DomainNameServers(new InMemoryDomainNameServerStore($this->domains), $this->domains, $this->clock, AuditFixtures::trail($this->audit), null, $flags, $flags);
        $ask = static fn () => $service->request(self::ME, self::ACCOUNT, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'nameservers' => ['ns1.host.net', 'ns2.host.net']]);
        $refusal = static function (callable $call): string {
            try {
                $call();
            } catch (DomainNameServersRefused $e) {
                return $e->reason;
            }
            self::fail('accepted');
        };

        $flags->emailChanged[self::ACCOUNT] = true;
        self::assertSame(DomainNameServersRefused::RECENT_EMAIL_CHANGE, $refusal($ask), 'PV-345, T-70');
        $flags->emailChanged[self::ACCOUNT] = false;
        $flags->recovered[self::ACCOUNT] = true;
        self::assertSame(DomainNameServersRefused::RECENT_RECOVERY, $refusal($ask), 'PV-345, T-81');
        self::assertSame('recent_sign_in_recovery', array_slice($this->audit->events, -1)[0]->details['reason'] ?? null);
        // Another account's domain still answers as unknown, so the hold reveals nothing.
        self::assertSame(DomainNameServersRefused::NOT_FOUND, $refusal(static fn () => $service->request(self::ME, self::OTHER, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'nameservers' => ['ns1.host.net', 'ns2.host.net']])));

        $flags->recovered[self::ACCOUNT] = false;
        $ask();
        self::assertSame(AuditEventType::DOMAIN_NAMESERVERS_CHANGE_REQUESTED, array_slice($this->audit->events, -1)[0]->type ?? null);
    }

    /** PV-387: when someone else asks, the account owner hears of it too. */
    public function testTheAccountOwnerIsToldWhenAnotherMemberAsks(): void
    {
        $owner = 'd1000000000000000000000000000009';
        $identities = new InMemoryIdentityStore();
        foreach ([self::ME => 'ada@example.ng', $owner => 'owner@example.ng'] as $id => $email) {
            $identities->identities[$id] = [
                'id' => $id, 'email' => $email, 'lookup' => (new EmailAddress($email))->hash(), 'full_name' => 'Ada Okafor',
                'phone' => '+2348012345678', 'password_hash' => 'x', 'status' => 'active', 'terms' => '2026-10-01', 'verified_at' => null, 'account_id' => self::ACCOUNT,
            ];
        }
        $owners = new InMemoryAccountOwners();
        $this->service = new DomainNameServers(
            new InMemoryDomainNameServerStore($this->domains),
            $this->domains,
            $this->clock,
            AuditFixtures::trail($this->audit),
            AuditFixtures::alerts($identities, $this->outbox),
            owners: $owners,
        );
        $owners->owners[self::ACCOUNT] = new AccountOwner($owner, 'owner@example.ng');
        $this->ask();
        self::assertSame(['ada@example.ng', 'owner@example.ng'], array_column($this->outbox->queued, 'to'));
        self::assertSame([DomainNameServers::SECURITY_CHANGE, DomainNameServers::SECURITY_CHANGE], array_column(array_column($this->outbox->queued, 'parameters'), 'change'));
        self::assertStringNotContainsString('example.com', (string) json_encode($this->outbox->queued));
    }

    public function testARequestIsQueuedAuditedAndTheMemberIsEmailed(): void
    {
        $domain = $this->ask(['NS1.Host.net', 'ns2.host.net']);

        $change = $domain->toArray()['nameservers']['change'];
        self::assertNotNull($change);
        self::assertSame(['ns1.host.net', 'ns2.host.net'], $change['nameservers']);
        self::assertSame(JobState::Queued->value, $change['state']);
        self::assertNull($domain->toArray()['nameservers']['current'], 'PV-173: not current until the registrar has it');

        $event = $this->audit->events[0];
        self::assertSame([AuditEventType::DOMAIN_NAMESERVERS_CHANGE_REQUESTED, AuditEvent::SUCCESS], [$event->type, $event->outcome]);
        self::assertSame(self::ACCOUNT, $event->accountId);
        self::assertSame(2, $event->details['hosts'] ?? null);
        // PV-175: no domain name or host in the audit details.
        self::assertStringNotContainsString('host.net', (string) json_encode($event->details));
        self::assertStringNotContainsString('example.com', (string) json_encode($event->details));

        // PV-174: the security-change email, naming no domain or host.
        self::assertCount(1, $this->outbox->queued);
        $mail = (string) json_encode($this->outbox->queued[0]);
        self::assertStringContainsString(DomainNameServers::SECURITY_CHANGE, $mail);
        self::assertStringNotContainsString('host.net', $mail);
        self::assertStringNotContainsString('example.com', $mail);
    }

    public function testOnlyTheTwoFieldsAreAcceptedAndHostsAreChecked(): void
    {
        self::assertSame(DomainNameServersRefused::MALFORMED, $this->refusal(['domain_id' => self::DOMAIN])->reason);
        self::assertSame(DomainNameServersRefused::MALFORMED, $this->refusal(['domain_id' => self::DOMAIN, 'nameservers' => ['a.b.co', 'c.d.co'], 'registrar' => 'x'])->reason);
        self::assertSame(DomainNameServersRefused::MALFORMED, $this->refusal(['domain_id' => 'not-an-id', 'nameservers' => ['a.b.co', 'c.d.co']])->reason);
        self::assertSame(DomainNameServersRefused::INVALID, $this->refusal(['domain_id' => self::DOMAIN, 'nameservers' => ['a.b.co', '192.0.2.1']])->reason);
        self::assertSame(DomainNameServersRefused::NEEDS_GLUE, $this->refusal(['domain_id' => self::DOMAIN, 'nameservers' => ['ns1.example.com', 'ns2.example.com']])->reason);
        self::assertSame([], $this->domains->nameServerChanges);
        // A malformed body is refused before any domain is named; the two host refusals are audited.
        self::assertCount(2, $this->audit->events);
        self::assertSame(AuditEventType::DOMAIN_NAMESERVERS_CHANGE_REFUSED, $this->audit->events[1]->type);
        self::assertSame(DomainNameServersRefused::NEEDS_GLUE, $this->audit->events[1]->details['reason'] ?? null);
        self::assertSame([], $this->outbox->queued);
    }

    /** PV-336: no name server change while the domain is on abuse hold. */
    public function testADomainOnAbuseHoldKeepsItsNameServers(): void
    {
        $this->domains->held[self::DOMAIN] = new AbuseHoldView('h1000000000000000000000000000001', 'phishing', 'r', 'b1000000000000000000000000000001', new \DateTimeImmutable('2026-12-20T09:00:00Z'));

        self::assertSame(DomainNameServersRefused::SUSPENDED, $this->refusal(['domain_id' => self::DOMAIN, 'nameservers' => ['a.b.co', 'c.d.co']])->reason);
        self::assertSame([], $this->domains->nameServerChanges);
    }

    public function testAnotherAccountsDomainIsNotFoundLikeAnUnknownOne(): void
    {
        $theirs = $this->refusal(['domain_id' => self::DOMAIN, 'nameservers' => ['a.b.co', 'c.d.co']], self::OTHER);
        $unknown = $this->refusal(['domain_id' => 'f9999999999999999999999999999999', 'nameservers' => ['a.b.co', 'c.d.co']]);

        self::assertSame([DomainNameServersRefused::NOT_FOUND, DomainNameServersRefused::NOT_FOUND], [$theirs->reason, $unknown->reason]);
        self::assertSame([], $this->domains->nameServerChanges);
    }

    public function testOnlyRegistrarsWithABuiltCallAndNotPastGrace(): void
    {
        $this->domains->domain('f2000000000000000000000000000002', self::ACCOUNT, 'example.net', 'retired');
        self::assertSame(DomainNameServersRefused::UNAVAILABLE, $this->refusal(['domain_id' => 'f2000000000000000000000000000002', 'nameservers' => ['a.b.co', 'c.d.co']])->reason);

        // Within grace a change is still allowed; once grace has ended it is not.
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-12-01T00:00:00Z');
        $this->ask();
        $this->domains->nameServerChanges = [];
        $this->domains->graceDays[self::DOMAIN] = 10;
        self::assertSame(DomainNameServersRefused::UNAVAILABLE, $this->refusal(['domain_id' => self::DOMAIN, 'nameservers' => ['a.b.co', 'c.d.co']])->reason);
    }

    public function testOneOpenChangeTheSameListAndADailyLimit(): void
    {
        $this->ask();
        self::assertSame(DomainNameServersRefused::PENDING, $this->refusal(['domain_id' => self::DOMAIN, 'nameservers' => ['a.b.co', 'c.d.co']])->reason);

        // Once it has succeeded, the same hosts in another order are unchanged.
        $id = (string) array_key_first($this->domains->nameServerChanges);
        $this->domains->nameServerChanges[$id]['state'] = JobState::Succeeded;
        self::assertSame(DomainNameServersRefused::UNCHANGED, $this->refusal(['domain_id' => self::DOMAIN, 'nameservers' => ['NS2.host.net', 'ns1.host.net']])->reason);

        for ($i = 2; $i <= 5; $i++) {
            $this->clock->advance('+60 seconds');
            $this->ask(['ns1.host' . $i . '.net', 'ns2.host' . $i . '.net']);
            $last = (string) array_key_last($this->domains->nameServerChanges);
            $this->domains->nameServerChanges[$last]['state'] = JobState::Failed;
        }
        $refused = $this->refusal(['domain_id' => self::DOMAIN, 'nameservers' => ['a.b.co', 'c.d.co']]);
        self::assertSame(DomainNameServersRefused::TOO_MANY, $refused->reason);
        self::assertSame(86400 - 4 * 60, $refused->retryAfter);
    }
}
