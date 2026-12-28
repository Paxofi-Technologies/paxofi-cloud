<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Contacts;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\RecentEmailChanges;
use PaxofiCloud\Application\Domains\Contacts\DomainContact;
use PaxofiCloud\Application\Domains\Contacts\DomainContacts;
use PaxofiCloud\Application\Domains\Contacts\DomainContactsRefused;
use PaxofiCloud\Application\Domains\Contacts\RegistrantNotices;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Identity\AccountOwner;
use PaxofiCloud\Domain\Identity\CustomerRole;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAccountOwners;
use PaxofiCloud\Tests\Support\InMemoryAccountRoles;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainContactStore;
use PaxofiCloud\Tests\Support\InMemoryIdentityStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PHPUnit\Framework\TestCase;

/** A customer changes a domain's registrant contact (THREAT-MODEL-PROVISIONING.md §4.38, PV-322 to PV-329, PV-336). */
final class DomainContactsTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string OTHER = 'a2000000000000000000000000000002';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string NG = 'f1000000000000000000000000000002';
    private const string OWNER = 'd1000000000000000000000000000001';
    private const string TECH = 'd1000000000000000000000000000002';

    private InMemoryDomainContactStore $store;
    private InMemoryAccountRoles $roles;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private MutableClock $clock;
    private RecentEmailChanges&\stdClass $recent;
    private DomainContacts $service;

    protected function setUp(): void
    {
        $this->store = new InMemoryDomainContactStore();
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com', invoice: DomainContact::fromInput(DomainContactTest::valid()));
        $this->store->domain(self::NG, self::ACCOUNT, 'example.com.ng');
        $this->roles = new InMemoryAccountRoles();
        $this->roles->set(self::ACCOUNT, self::OWNER, CustomerRole::Owner);
        $this->roles->set(self::ACCOUNT, self::TECH, CustomerRole::Technical);
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $identities = new InMemoryIdentityStore();
        foreach ([self::OWNER => 'owner@example.ng', self::TECH => 'member@example.ng'] as $id => $email) {
            $identities->identities[$id] = [
                'id' => $id, 'email' => $email, 'lookup' => (new EmailAddress($email))->hash(), 'full_name' => 'Ada Obi',
                'phone' => '+2348012345678', 'password_hash' => 'x', 'status' => 'active', 'terms' => '2026-10-01', 'verified_at' => null, 'account_id' => self::ACCOUNT,
            ];
        }
        $owners = new InMemoryAccountOwners();
        $owners->owners[self::ACCOUNT] = new AccountOwner(self::OWNER, 'owner@example.ng');
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-21T09:00:00Z'));
        $this->recent = new class () extends \stdClass implements RecentEmailChanges {
            public bool $changed = false;

            public function ownerAddressRecentlyChanged(string $accountId, \DateTimeImmutable $now): bool
            {
                return $this->changed;
            }
        };
        $this->service = new DomainContacts(
            $this->store,
            $this->roles,
            $this->clock,
            AuditFixtures::trail($this->audit),
            DomainContacts::availableIn('staging'),
            AuditFixtures::alerts($identities, $this->outbox),
            $this->recent,
            owners: $owners,
            registrants: new RegistrantNotices($this->outbox, new RecordingLogger()),
        );
    }

    /**
     * @param array<string, string> $contact
     * @return array<string, mixed>
     */
    private static function input(array $contact = [], string $domain = self::DOMAIN): array
    {
        return ['domain_id' => $domain, 'contact' => $contact + DomainContactTest::valid(), 'contact_consent' => true];
    }

    /** @param array<array-key, mixed> $input */
    private function refusal(array $input, string $who = self::OWNER, string $account = self::ACCOUNT): DomainContactsRefused
    {
        try {
            $this->service->request($who, $account, ClientContext::ip('203.0.113.9'), $input);
        } catch (DomainContactsRefused $e) {
            return $e;
        }
        self::fail('The change was accepted.');
    }

    public function testProductionOffersNothingUntilACallIsConfirmed(): void
    {
        self::assertSame([], DomainContacts::availableIn('production'), 'PV-333');
        self::assertContains('domainnameapi:simulated', DomainContacts::availableIn('staging'));
        self::assertNotContains('domainnameapi:real', DomainContacts::availableIn('staging'));
    }

    public function testTheOwnerQueuesAChangeAndIsTold(): void
    {
        $page = $this->service->request(self::OWNER, self::ACCOUNT, ClientContext::ip('203.0.113.9'), self::input(['email' => 'new@example.ng']));

        $view = $page->toArray();
        self::assertSame('queued', $view['change']['state'] ?? null);
        self::assertFalse($view['changeable'], 'one open change at a time');
        self::assertTrue($view['from_invoice'], 'the invoice contact stays until the registrar confirms');
        $change = array_values($this->store->changes)[0];
        self::assertSame('new@example.ng', $change['contact']->email);
        self::assertTrue($change['email_changed'], 'PV-330: a new address restarts the verification');

        $event = $this->audit->events[0];
        self::assertSame(AuditEventType::DOMAIN_CONTACT_CHANGE_REQUESTED, $event->type);
        self::assertSame(['actor', 'domain', 'change', 'email_changed', 'contact_consent'], array_keys($event->details), 'PV-327: never the contact');
        self::assertStringNotContainsString('new@example.ng', json_encode($this->audit->events, JSON_THROW_ON_ERROR));
        self::assertSame('domain_contact_changed', $this->outbox->queued[0]['parameters']['change'] ?? null);
        self::assertSame([
            [EmailTemplates::SECURITY_CHANGE, 'owner@example.ng', ''],
            [EmailTemplates::DOMAIN_CONTACT_NOTICE, 'ada@example.ng', 'current'],
            [EmailTemplates::DOMAIN_CONTACT_NOTICE, 'new@example.ng', 'new'],
        ], $this->mail(), 'PV-387, PV-388');
    }

    /** @return list<array{string, string, string}> template, address, which contact */
    private function mail(): array
    {
        return array_map(static fn (array $m): array => [$m['template'], $m['to'], $m['parameters']['to'] ?? ''], $this->outbox->queued);
    }

    public function testTheOwnerIsToldWhenAnAdminAsks(): void
    {
        $this->roles->set(self::ACCOUNT, self::TECH, CustomerRole::Admin);
        $this->service->request(self::TECH, self::ACCOUNT, ClientContext::ip('203.0.113.9'), self::input(['city' => 'Ikeja']));
        self::assertSame([
            [EmailTemplates::SECURITY_CHANGE, 'member@example.ng', ''],
            [EmailTemplates::SECURITY_CHANGE, 'owner@example.ng', ''],
            [EmailTemplates::DOMAIN_CONTACT_NOTICE, 'ada@example.ng', 'current'],
        ], $this->mail(), 'PV-387, PV-388: the same address is told once');
        // PV-388: the contact's email carries the domain and nothing about who asked or the details.
        self::assertSame(['name' => '', 'domain' => 'example.com', 'to' => 'current'], $this->outbox->queued[2]['parameters']);
    }

    public function testTheOwnersOwnAddressGetsOneEmailAndARefusalNone(): void
    {
        $this->refusal(self::input(['email' => 'nope']));
        self::assertSame([], $this->outbox->queued);
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com', invoice: DomainContact::fromInput(['email' => 'Owner@example.ng'] + DomainContactTest::valid()));
        $this->service->request(self::OWNER, self::ACCOUNT, ClientContext::ip('203.0.113.9'), self::input(['email' => 'owner@example.ng', 'city' => 'Ikeja']));
        self::assertSame([[EmailTemplates::SECURITY_CHANGE, 'owner@example.ng', '']], $this->mail(), 'PV-388');
    }

    public function testOnlyTheOwnerOrAnAdminMayChangeIt(): void
    {
        self::assertSame(DomainContactsRefused::NOT_ALLOWED, $this->refusal(self::input(), self::TECH)->reason, 'PV-322');
        $view = $this->service->view(self::TECH, self::ACCOUNT, self::DOMAIN);
        self::assertNotNull($view);
        self::assertFalse($view->toArray()['may_change']);
        $this->roles->set(self::ACCOUNT, self::TECH, CustomerRole::Admin);
        self::assertTrue($this->service->view(self::TECH, self::ACCOUNT, self::DOMAIN)?->toArray()['may_change']);
        $this->service->request(self::TECH, self::ACCOUNT, ClientContext::ip('203.0.113.9'), self::input(['city' => 'Ikeja']));
        self::assertCount(1, $this->store->changes);
    }

    public function testNothingChangesForFortyEightHoursAfterASupportRecovery(): void
    {
        $flags = new \PaxofiCloud\Tests\Support\FlagRecentSignInChanges();
        $flags->recovered[self::ACCOUNT] = true;
        $this->service = new DomainContacts($this->store, $this->roles, $this->clock, AuditFixtures::trail($this->audit), DomainContacts::availableIn('staging'), null, $flags, $flags);

        self::assertSame(DomainContactsRefused::RECENT_RECOVERY, $this->refusal(self::input())->reason, 'PV-345, T-81');
        self::assertSame([], $this->store->changes);
    }

    public function testNothingChangesForFortyEightHoursAfterTheOwnersAddressChanged(): void
    {
        $this->recent->changed = true;

        self::assertSame(DomainContactsRefused::RECENT_EMAIL_CHANGE, $this->refusal(self::input())->reason, 'PV-323, T-70');
        self::assertSame([], $this->store->changes);
        self::assertSame('recent_email_change', $this->audit->events[0]->details['reason'] ?? null);
    }

    public function testABadFieldIsRefusedWithItsMessageAndNeverItsValue(): void
    {
        $e = $this->refusal(self::input(['email' => 'secret-typo', 'postcode' => '']));

        self::assertSame(DomainContactsRefused::INVALID, $e->reason);
        self::assertSame(['email', 'postcode'], array_keys($e->errors));
        self::assertStringNotContainsString('secret-typo', json_encode([$e->errors, $this->audit->events], JSON_THROW_ON_ERROR));
        self::assertSame(DomainContactsRefused::MALFORMED, $this->refusal(['domain_id' => self::DOMAIN])->reason);
        self::assertSame(DomainContactsRefused::MALFORMED, $this->refusal(self::input() + ['extra' => 1])->reason);
        self::assertSame(DomainContactsRefused::MALFORMED, $this->refusal(['contact_consent' => 'yes'] + self::input())->reason);
        self::assertSame(DomainContactsRefused::CONTACT_CONSENT_REQUIRED, $this->refusal(array_diff_key(self::input(), ['contact_consent' => true]))->reason, 'PV-383: left out is not agreed');
        self::assertSame([], $this->store->changes);
    }

    public function testOtherAccountsNgNamesAndUnconfirmedRegistrarsAreRefused(): void
    {
        $this->roles->set(self::OTHER, self::OWNER, CustomerRole::Owner);
        self::assertSame(DomainContactsRefused::NOT_FOUND, $this->refusal(self::input(), self::OWNER, self::OTHER)->reason);
        self::assertNull($this->service->view(self::OWNER, self::OTHER, self::DOMAIN), 'PV-327: another account sees nothing');
        self::assertSame(DomainContactsRefused::CONTACT_SUPPORT, $this->refusal(self::input([], self::NG))->reason, 'PV-329');
        self::assertSame('contact_support', $this->service->view(self::OWNER, self::ACCOUNT, self::NG)?->toArray()['unchangeable_reason']);

        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com', simulated: false);
        self::assertSame(DomainContactsRefused::CONTACT_SUPPORT, $this->refusal(self::input())->reason, 'PV-328: no confirmed real call on staging');
    }

    public function testAHeldDomainSamePendingAndTheDailyLimit(): void
    {
        $this->store->domains[self::DOMAIN]['held'] = true;
        self::assertSame(DomainContactsRefused::SUSPENDED, $this->refusal(self::input(['city' => 'Ikeja']))->reason, 'PV-336');
        $this->store->domains[self::DOMAIN]['held'] = false;

        self::assertSame(DomainContactsRefused::UNCHANGED, $this->refusal(self::input())->reason);
        $this->service->request(self::OWNER, self::ACCOUNT, ClientContext::ip('203.0.113.9'), self::input(['city' => 'Ikeja']));
        self::assertSame(DomainContactsRefused::PENDING, $this->refusal(self::input(['city' => 'Abuja']))->reason);

        foreach (['Abuja', 'Kano'] as $city) {
            foreach ($this->store->changes as $id => $c) {
                $this->store->changes[$id]['state'] = JobState::Failed;
            }
            $this->clock->advance('+1 hour');
            $this->service->request(self::OWNER, self::ACCOUNT, ClientContext::ip('203.0.113.9'), self::input(['city' => $city]));
        }
        foreach ($this->store->changes as $id => $c) {
            $this->store->changes[$id]['state'] = JobState::Failed;
        }
        $limited = $this->refusal(self::input(['city' => 'Enugu']));
        self::assertSame(DomainContactsRefused::TOO_MANY, $limited->reason);
        self::assertGreaterThan(0, $limited->retryAfter);
    }
}
