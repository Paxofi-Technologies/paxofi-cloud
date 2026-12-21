<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Privacy;

use PaxofiCloud\Application\Domains\Abuse\AbuseHoldView;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacy;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyRefused;
use PaxofiCloud\Application\Domains\Privacy\StaffDomainPrivacy;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/**
 * Changing WHOIS privacy after registration (THREAT-MODEL-PROVISIONING.md
 * PV-113 to PV-117, PV-123, PV-124; PV-T73, PV-T74, PV-T76).
 */
final class DomainPrivacyTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string OTHER_ACCOUNT = 'a2000000000000000000000000000002';
    private const string IDENTITY = 'd1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string OPERATOR = 'b1000000000000000000000000000001';
    private const string BILLING = 'b2000000000000000000000000000002';
    private const string GOOD_CODE = '123456';

    private InMemoryDomainPrivacyStore $store;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private ScriptedRateLimiter $limiter;
    /** @var list<string> */
    private array $codesChecked = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryDomainPrivacyStore();
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com');
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-14T09:00:00Z'));
        $this->limiter = new ScriptedRateLimiter();
    }

    private function customer(): DomainPrivacy
    {
        return new DomainPrivacy($this->store, $this->clock, AuditFixtures::trail($this->audit));
    }

    private function staff(): StaffDomainPrivacy
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::OPERATOR, 'active', StaffRole::ProvisioningOperator);
        $directory->add(self::BILLING, 'active', StaffRole::Billing);
        $trail = AuditFixtures::trail($this->audit);

        return new StaffDomainPrivacy(
            $this->store,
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

    /** @param array<string, mixed> $input */
    private function ask(array $input, string $account = self::ACCOUNT): void
    {
        $this->customer()->request(self::IDENTITY, $account, AuditFixtures::client(), $input + ['domain_id' => self::DOMAIN, 'privacy' => 'public', 'consent' => true]);
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (DomainPrivacyRefused $e) {
            return $e->reason;
        }
        self::fail('The request was not refused.');
    }

    /** @return list<array<string, mixed>> */
    private function changes(): array
    {
        return array_values($this->store->changes);
    }

    public function testACustomerMakesTheirDomainPublicWithConsentAndTheTimeIsStored(): void
    {
        $domain = $this->customer()->request(self::IDENTITY, self::ACCOUNT, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'privacy' => 'public', 'consent' => true]);

        self::assertSame(WhoisPrivacy::Private, $domain->privacy, 'PV-122: nothing changes until the registrar confirms');
        self::assertTrue($domain->changeOpen());
        $change = $this->changes()[0];
        self::assertSame(WhoisPrivacy::Public, $change['privacy']);
        self::assertSame('customer', $change['by']);
        self::assertSame(self::IDENTITY, $change['actor']);
        self::assertEquals($this->clock->now(), $change['consent']);
        self::assertSame(JobState::Queued, $change['state']);
        $event = $this->audit->events[0];
        self::assertSame(AuditEventType::DOMAIN_PRIVACY_CHANGE_REQUESTED, $event->type);
        self::assertSame(self::ACCOUNT, $event->accountId);
        self::assertSame($this->clock->now()->getTimestamp(), $event->details['consent_at'] ?? null);
        self::assertSame(self::DOMAIN, $event->details['domain'] ?? null);
        self::assertStringNotContainsString('example.com', (string) json_encode($event->details), 'PV-124: ids, never the name');
    }

    public function testPublicWithoutConsentIsRefusedAndNothingIsQueued(): void
    {
        self::assertSame('whois_consent_required', $this->refusal(fn () => $this->ask(['consent' => false])));
        self::assertSame([], $this->store->changes);
        self::assertSame(AuditEventType::DOMAIN_PRIVACY_CHANGE_REFUSED, $this->audit->events[0]->type);
    }

    public function testPrivateNeedsNoConsentAndStoresNone(): void
    {
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com', registered: WhoisPrivacy::Public);
        $this->ask(['privacy' => 'private', 'consent' => false]);

        self::assertNull($this->changes()[0]['consent']);
        self::assertArrayNotHasKey('consent_at', $this->audit->events[0]->details);
    }

    public function testAnotherAccountsDomainIsTheSameNotFoundAsAnUnknownOne(): void
    {
        self::assertSame('domain_not_found', $this->refusal(fn () => $this->ask([], self::OTHER_ACCOUNT)));
        self::assertSame('domain_not_found', $this->refusal(fn () => $this->ask(['domain_id' => str_repeat('0', 32)])));
        self::assertSame([], $this->store->changes);
        self::assertSame([], $this->customer()->list(self::OTHER_ACCOUNT, 1));
        self::assertCount(1, $this->customer()->list(self::ACCOUNT, 1));
    }

    public function testMalformedRequestsAreRefusedBeforeAnyLookup(): void
    {
        foreach ([
            ['domain_id' => 'not-an-id'],
            ['privacy' => 'hidden'],
            ['consent' => 'yes'],
            ['extra' => 1],
        ] as $bad) {
            self::assertSame('malformed_request', $this->refusal(fn () => $this->ask($bad)));
        }
        self::assertSame('malformed_request', $this->refusal(fn () => $this->customer()->request(self::IDENTITY, self::ACCOUNT, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'privacy' => 'public'])));
        self::assertSame([], $this->store->changes);
    }

    public function testOnlyOneOpenChangeAtATimeAndNoChangeToTheSamePrivacy(): void
    {
        self::assertSame('privacy_unchanged', $this->refusal(fn () => $this->ask(['privacy' => 'private', 'consent' => false])));
        $this->ask([]);
        self::assertSame('privacy_change_pending', $this->refusal(fn () => $this->ask(['privacy' => 'private', 'consent' => false])));
        self::assertCount(1, $this->store->changes);
    }

    public function testAFailedChangeLeavesTheOldPrivacyAndAllowsAnotherRequest(): void
    {
        $this->ask([]);
        $id = (string) array_key_first($this->store->changes);
        $this->store->changes[$id] = ['state' => JobState::NeedsStaff, 'code' => 'privacy_refused'] + $this->store->changes[$id];

        $domain = $this->store->find(self::ACCOUNT, self::DOMAIN);
        self::assertNotNull($domain);
        self::assertSame(WhoisPrivacy::Private, $domain->privacy);
        self::assertSame('privacy_refused', $domain->toArray()['change']['code'] ?? null);
        $this->ask([]);
        self::assertCount(2, $this->store->changes);
    }

    public function testAtMostFiveCustomerRequestsPerDomainADay(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $privacy = $i % 2 === 0 ? 'public' : 'private';
            $this->ask(['privacy' => $privacy, 'consent' => $privacy === 'public']);
            $id = (string) array_key_last($this->store->changes);
            $this->store->changes[$id] = ['state' => JobState::Succeeded] + $this->store->changes[$id];
            $this->clock->advance('+1 hour');
        }
        try {
            $this->ask(['privacy' => 'private', 'consent' => false]);
            self::fail('A sixth request in a day was accepted.');
        } catch (DomainPrivacyRefused $e) {
            self::assertSame('too_many_requests', $e->reason);
            self::assertSame(19 * 3600, $e->retryAfter, 'until the first of the five is a day old');
        }
        $this->clock->advance('+19 hours');
        $this->ask(['privacy' => 'private', 'consent' => false]);
        self::assertCount(6, $this->store->changes);
    }

    public function testDomainsWhosePrivacyCannotChangeAreRefused(): void
    {
        $cases = [
            'registry' => ['f2000000000000000000000000000002', 'example.com.ng', 'spaceship', true],
            'registrar' => ['f3000000000000000000000000000003', 'example.net', 'go54', true],
            'extension' => ['f4000000000000000000000000000004', 'example.org', 'domainnameapi', false],
        ];
        foreach ($cases as $reason => [$id, $name, $registrar, $offered]) {
            $this->store->domain($id, self::ACCOUNT, $name, $registrar, offered: $offered);
            $domain = $this->store->find(self::ACCOUNT, $id);
            self::assertNotNull($domain);
            self::assertSame($reason, $domain->unchangeable);
            self::assertFalse($domain->toArray()['changeable']);
            self::assertSame('privacy_change_unavailable', $this->refusal(fn () => $this->ask(['domain_id' => $id])), $reason);
        }
        self::assertSame([], $this->store->changes);
    }

    public function testPrivacyCannotBeChangedAfterGrace(): void
    {
        $this->store->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-11-01T00:00:00Z');

        self::assertSame('privacy_change_unavailable', $this->refusal(fn () => $this->ask(['domain_id' => self::DOMAIN, 'privacy' => 'public', 'consent' => true])), 'PV-228');
        self::assertSame([], $this->store->changes);

        // Still in grace: allowed.
        $this->store->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-11-20T00:00:00Z');
        $this->ask(['domain_id' => self::DOMAIN, 'privacy' => 'public', 'consent' => true]);
        self::assertCount(1, $this->store->changes);
    }

    public function testANgNameIsAlwaysPrivate(): void
    {
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.ng', registered: WhoisPrivacy::Public);
        $domain = $this->store->find(self::ACCOUNT, self::DOMAIN);

        self::assertNotNull($domain);
        self::assertSame(WhoisPrivacy::Private, $domain->privacy);
        self::assertSame('registry', $domain->unchangeable);
    }

    public function testStaffMakeADomainPrivateWithAReasonAndTheirCode(): void
    {
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com', registered: WhoisPrivacy::Public);
        $domain = $this->staff()->makePrivate(self::OPERATOR, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'reason' => 'Customer asked by phone', 'code' => self::GOOD_CODE]);

        self::assertTrue($domain->changeOpen());
        $change = $this->changes()[0];
        self::assertSame(WhoisPrivacy::Private, $change['privacy']);
        self::assertSame('staff', $change['by']);
        self::assertSame(self::OPERATOR, $change['actor']);
        self::assertSame('Customer asked by phone', $change['reason']);
        $events = $this->audit->events;
        $event = array_pop($events);
        self::assertNotNull($event);
        self::assertSame(AuditEventType::DOMAIN_PRIVACY_CHANGE_REQUESTED, $event->type);
        self::assertSame(self::ACCOUNT, $event->accountId);
        self::assertArrayNotHasKey('reason', $event->details, 'the reason stays with the change');
    }

    public function testStaffHaveNoWayToMakeADomainPublic(): void
    {
        self::assertSame('malformed_request', $this->refusal(fn () => $this->staff()->makePrivate(self::OPERATOR, AuditFixtures::client(), [
            'domain_id' => self::DOMAIN, 'reason' => 'x', 'code' => self::GOOD_CODE, 'privacy' => 'public',
        ])));
        self::assertSame('privacy_unchanged', $this->refusal(fn () => $this->staff()->makePrivate(self::OPERATOR, AuditFixtures::client(), [
            'domain_id' => self::DOMAIN, 'reason' => 'Already private', 'code' => self::GOOD_CODE,
        ])));
        self::assertSame([], $this->store->changes);
    }

    public function testStaffNeedThePermissionAFreshCodeAndAValidShape(): void
    {
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com', registered: WhoisPrivacy::Public);
        try {
            $this->staff()->makePrivate(self::BILLING, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'reason' => 'r', 'code' => self::GOOD_CODE]);
            self::fail('Billing staff changed a domain.');
        } catch (StaffPermissionDenied) {
        }
        self::assertSame('malformed_request', $this->refusal(fn () => $this->staff()->makePrivate(self::OPERATOR, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'reason' => '', 'code' => self::GOOD_CODE])));
        self::assertSame([], $this->codesChecked, 'a malformed request never spends a code');
        self::assertSame('step_up_failed', $this->refusal(fn () => $this->staff()->makePrivate(self::OPERATOR, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'reason' => 'r', 'code' => '000000'])));
        self::assertSame([], $this->store->changes);
    }

    /** PV-336: no privacy change by the customer or staff while the domain is on abuse hold; the customer sees the category only. */
    public function testADomainOnAbuseHoldKeepsItsPrivacy(): void
    {
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com', registered: WhoisPrivacy::Public);
        $this->store->held[self::DOMAIN] = new AbuseHoldView('h1000000000000000000000000000001', 'phishing', 'r', 'b1000000000000000000000000000001', new \DateTimeImmutable('2026-12-20T09:00:00Z'));

        self::assertSame('domain_suspended', $this->refusal(fn () => $this->ask(['privacy' => 'private', 'consent' => false])));
        self::assertSame('domain_suspended', $this->refusal(fn () => $this->staff()->makePrivate(self::OPERATOR, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'reason' => 'r', 'code' => self::GOOD_CODE])));
        self::assertSame([], $this->store->changes);
        $domain = $this->store->find(self::ACCOUNT, self::DOMAIN);
        self::assertNotNull($domain);
        $customer = $domain->toArray();
        self::assertSame('phishing', $customer['suspended']);
        self::assertStringNotContainsString('b1000000000000000000000000000001', (string) json_encode($customer), 'PV-339: not who placed it');
        self::assertArrayHasKey('abuse_hold', $domain->toStaffArray());
        self::assertSame('r', $domain->abuseHold?->reason);
    }

    public function testStaffActionsAreThrottled(): void
    {
        $this->limiter->hits['staff:job_action:' . self::OPERATOR] = StaffDomainPrivacy::ACTIONS_PER_HOUR;
        self::assertSame('throttled', $this->refusal(fn () => $this->staff()->makePrivate(self::OPERATOR, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'reason' => 'r', 'code' => self::GOOD_CODE])));
    }
}
