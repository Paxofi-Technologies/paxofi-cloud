<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Privacy\NewPrivacyChange;
use PaxofiCloud\Application\Domains\Privacy\PrivacyRequestResult;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PDOException;

/**
 * Migration 0050 and MysqlDomainPrivacyStore on MySQL 8.4
 * (THREAT-MODEL-PROVISIONING.md PV-113 to PV-118, PV-122; PV-T73, PV-T77).
 */
final class DomainPrivacyIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string BOB = 'd1000000000000000000000000000002';
    private const string IDENTITY = 'e1000000000000000000000000000001';
    private const string ORDER = 'c1000000000000000000000000000001';
    private const string COM = 'f1000000000000000000000000000001';
    private const string NG = 'f1000000000000000000000000000002';
    private const string NET = 'f1000000000000000000000000000003';
    private const string STAFF = 'b1000000000000000000000000000001';

    private MysqlDomainPrivacyStore $store;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->store = new MysqlDomainPrivacyStore($connection, $repository, Resolve::get($container, TransactionManager::class));
        $this->now = new \DateTimeImmutable('2026-12-14 09:00:00 UTC');

        $pdo = self::pdo();
        foreach ([self::ALICE, self::BOB] as $account) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'T')")->execute([$account]);
        }
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'p@example.test', REPEAT('9', 64), 'P', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))")->execute([self::IDENTITY]);
        $pdo->prepare("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
            VALUES (?, 'PXO-2026-000001', ?, ?, 'fulfilled', 'NGN', 300, 0, 300, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', 'key-0000000000000001', REPEAT('h', 64), NOW(6), NOW(6), NOW(6))")
            ->execute([self::ORDER, self::ALICE, self::IDENTITY]);
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([self::ALICE, self::IDENTITY]);
        $lines = [
            [1, 'privacy-test.com', 'spaceship', 'public', self::COM],
            [2, 'privacy-test.com.ng', 'spaceship', null, self::NG],
            [3, 'privacy-test.net', 'go54', null, self::NET],
        ];
        foreach ($lines as [$no, $name, $registrar, $privacy, $id]) {
            $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id,
                    whois_privacy, whois_public_consent_at)
                VALUES (?, ?, 'domain_register', ?, 1, 100, 0, 100, 100, ?, 50, 'USD', REPEAT('f', 32), ?, ?)")
                ->execute([self::ORDER, $no, $name, $registrar, $privacy, $privacy === 'public' ? '2026-12-01 09:00:00' : null]);
            $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, NULL, 0, '2026-12-01 10:00:00', '2027-12-01 10:00:00')")
                ->execute([$id, self::ALICE, self::ORDER, $no, $name, $registrar]);
        }
    }

    private function ask(WhoisPrivacy $privacy, ?string $account = self::ALICE, string $domain = self::COM): PrivacyRequestResult
    {
        $consent = $privacy === WhoisPrivacy::Public ? $this->now : null;
        $change = $account === null
            ? new NewPrivacyChange($domain, null, $privacy, NewPrivacyChange::STAFF, self::STAFF, 'Asked by phone', null, $this->now)
            : new NewPrivacyChange($domain, $account, $privacy, NewPrivacyChange::CUSTOMER, self::IDENTITY, null, $consent, $this->now);

        return $this->store->add($change, 5, 86400);
    }

    private function runNext(JobState $state, ?string $code = null): void
    {
        $claimed = $this->store->claim($this->now, 600);
        self::assertNotNull($claimed);
        self::assertTrue($this->store->finish($claimed, $state, $code, null, $this->now));
    }

    public function testTheListShowsWhatRegistrationSentAndWhatCanChange(): void
    {
        $domains = $this->store->forAccount(self::ALICE, 50, 0);
        $byName = [];
        foreach ($domains as $d) {
            $byName[$d->name] = [$d->privacy, $d->unchangeable];
        }
        ksort($byName);

        self::assertSame([
            'privacy-test.com' => [WhoisPrivacy::Public, null],
            'privacy-test.com.ng' => [WhoisPrivacy::Private, 'registry'],
            'privacy-test.net' => [WhoisPrivacy::Private, 'registrar'],
        ], $byName);
        self::assertSame([], $this->store->forAccount(self::BOB, 50, 0), 'PV-T73');
        self::assertNull($this->store->find(self::BOB, self::COM));
        self::assertCount(3, $this->store->forOrder(self::ORDER));
    }

    public function testAnotherAccountCannotQueueAChangeAndTheExtensionSwitchIsHonoured(): void
    {
        self::assertSame(PrivacyRequestResult::NOT_FOUND, $this->ask(WhoisPrivacy::Private, self::BOB)->result);
        self::assertSame(PrivacyRequestResult::UNAVAILABLE, $this->ask(WhoisPrivacy::Public, self::ALICE, self::NG)->result);
        self::assertSame(PrivacyRequestResult::UNAVAILABLE, $this->ask(WhoisPrivacy::Public, self::ALICE, self::NET)->result);

        self::pdo()->exec("INSERT INTO domain_extension_settings (tld, privacy_offered, updated_at) VALUES ('com', 0, NOW(6)) ON DUPLICATE KEY UPDATE privacy_offered = 0");
        self::assertSame(PrivacyRequestResult::UNAVAILABLE, $this->ask(WhoisPrivacy::Private)->result, 'PV-113 (c)');
        self::assertEquals(0, self::changeCount());
    }

    public function testAChangeIsQueuedOnceAndBecomesThePrivacyWhenItSucceeds(): void
    {
        self::assertSame(PrivacyRequestResult::UNCHANGED, $this->ask(WhoisPrivacy::Public)->result);
        $added = $this->ask(WhoisPrivacy::Private);
        self::assertSame(PrivacyRequestResult::ADDED, $added->result);
        self::assertSame([self::ALICE, self::ORDER], [$added->accountId, $added->orderId]);
        self::assertSame(PrivacyRequestResult::PENDING, $this->ask(WhoisPrivacy::Private, null)->result);
        self::assertSame(WhoisPrivacy::Public, $this->store->find(self::ALICE, self::COM)?->privacy, 'PV-122: not until it succeeds');

        $this->runNext(JobState::Succeeded);
        $domain = $this->store->find(self::ALICE, self::COM);
        self::assertSame(WhoisPrivacy::Private, $domain?->privacy);
        self::assertFalse($domain->changeOpen());

        // A later failure leaves the last succeeded privacy in place.
        $this->now = $this->now->modify('+1 minute');
        $this->ask(WhoisPrivacy::Public);
        $this->runNext(JobState::NeedsStaff, 'privacy_refused');
        $domain = $this->store->find(self::ALICE, self::COM);
        self::assertSame(WhoisPrivacy::Private, $domain?->privacy);
        self::assertSame(['public', 'needs_staff', 'privacy_refused'], [$domain->latest?->privacy->value, $domain->latest?->state->value, $domain->latest?->code]);
    }

    public function testTheCustomerLimitIsPerDomainAndStaffAreNotCounted(): void
    {
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(PrivacyRequestResult::ADDED, $this->ask($i % 2 === 0 ? WhoisPrivacy::Private : WhoisPrivacy::Public)->result);
            // The fifth (private) fails, so the domain stays public and the next private request is not "unchanged".
            $this->runNext($i === 4 ? JobState::NeedsStaff : JobState::Succeeded, $i === 4 ? 'privacy_refused' : null);
            $this->now = $this->now->modify('+1 hour');
        }
        $refused = $this->ask(WhoisPrivacy::Private);
        self::assertSame(PrivacyRequestResult::TOO_MANY, $refused->result);
        self::assertSame(19 * 3600, $refused->retryAfter);
        self::assertSame(PrivacyRequestResult::ADDED, $this->ask(WhoisPrivacy::Private, null)->result, 'PV-123: staff are not limited per day');
    }

    public function testLeasesAreExclusiveAndALostOneIsReclaimed(): void
    {
        $this->ask(WhoisPrivacy::Private);
        $claimed = $this->store->claim($this->now, 600);
        self::assertNotNull($claimed);
        self::assertSame(['privacy-test.com', 'spaceship', false, WhoisPrivacy::Private, 1], [$claimed->domain, $claimed->registrar, $claimed->simulated, $claimed->privacy, $claimed->attempt]);
        self::assertSame('p@example.test', $claimed->ownerEmail, 'PV-134, PV-T85: the account owner\'s own email, read at claim time');
        self::assertNull($this->store->claim($this->now, 600), 'one worker at a time');

        $reclaimed = $this->store->reclaimExpired($this->now->modify('+11 minutes'), 5);
        self::assertCount(1, $reclaimed);
        self::assertFalse($reclaimed[0]->needsStaff);
        self::assertFalse($this->store->finish($claimed, JobState::Succeeded, null, null, $this->now), 'the old lease writes nothing');

        $again = $this->store->claim($this->now->modify('+11 minutes'), 600);
        self::assertNotNull($again);
        self::assertSame(2, $again->attempt);
        self::assertTrue($this->store->finish($again, JobState::RetryWait, 'rate_limited', $this->now->modify('+20 minutes'), $this->now));
        self::assertNull($this->store->claim($this->now->modify('+19 minutes'), 600), 'not due yet');
        self::assertNotNull($this->store->claim($this->now->modify('+20 minutes'), 600));
    }

    public function testTheTableRefusesPublicWithoutConsentAndStaffAskingForPublic(): void
    {
        foreach ([
            "'public', 'customer', REPEAT('e', 32), NULL, NULL",
            "'public', 'staff', REPEAT('b', 32), 'r', NOW(6)",
            "'private', 'staff', REPEAT('b', 32), NULL, NULL",
            "'private', 'customer', REPEAT('e', 32), NULL, NOW(6)",
        ] as $i => $values) {
            try {
                self::pdo()->exec("INSERT INTO domain_privacy_changes (id, domain_id, account_id, privacy, requested_by, actor_id, reason, consent_at, requested_at, state, attempts, next_attempt_at, state_changed_at)
                    VALUES (REPEAT('{$i}', 32), '" . self::COM . "', '" . self::ALICE . "', {$values}, NOW(6), 'queued', 0, NOW(6), NOW(6))");
                self::fail('accepted ' . $values);
            } catch (PDOException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertEquals(0, self::changeCount());
    }

    private static function changeCount(): mixed
    {
        $statement = self::pdo()->query('SELECT COUNT(*) FROM domain_privacy_changes');
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }
}
