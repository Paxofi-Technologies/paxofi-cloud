<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Verification\UnverifiedDomain;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Database\RuntimeGrants;
use PaxofiCloud\Infrastructure\Domains\ContactVault;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Domains\MysqlVerificationReminderStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;

/**
 * Migration 0068 and MysqlVerificationReminderStore on MySQL 8.4
 * (THREAT-MODEL-PROVISIONING.md §4.38, PV-330).
 */
final class VerificationRemindersIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd3000000000000000000000000000001';
    private const string BOB = 'd3000000000000000000000000000002';
    private const string IDENTITY = 'e3000000000000000000000000000001';
    private const string ORDER = 'c3000000000000000000000000000001';
    private const string NEW = 'f3000000000000000000000000000001';
    private const string TODAY = 'f3000000000000000000000000000002';
    private const string WEEK = 'f3000000000000000000000000000003';
    private const string PAST = 'f3000000000000000000000000000004';
    private const string NG = 'f3000000000000000000000000000005';
    private const string LEFT = 'f3000000000000000000000000000006';
    private const string ORPHAN = 'f3000000000000000000000000000007';

    private MysqlVerificationReminderStore $store;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        $transactions = Resolve::get($container, TransactionManager::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->store = new MysqlVerificationReminderStore($connection, $repository, $transactions, ContactVault::fromProcessEnvironment());
        $this->now = new \DateTimeImmutable('2026-12-21 09:00:00 UTC');

        $pdo = self::pdo();
        foreach ([self::ALICE, self::BOB] as $account) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'T')")->execute([$account]);
        }
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'ada@example.ng', REPEAT('8', 64), 'Ada Obi', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))")->execute([self::IDENTITY]);
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([self::ALICE, self::IDENTITY]);
        $pdo->prepare("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
            VALUES (?, 'PXO-2026-000001', ?, ?, 'fulfilled', 'NGN', 200, 0, 200, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', 'key-0000000000000001', REPEAT('h', 64), NOW(6), NOW(6), NOW(6))")
            ->execute([self::ORDER, self::ALICE, self::IDENTITY]);

        // [id, line, name, account, registered]
        $domains = [
            [self::NEW, 1, 'new-test.com', self::ALICE, '2026-12-21 06:00:00'],
            [self::TODAY, 2, 'today-test.com', self::ALICE, '2026-12-19 09:00:00'],
            [self::WEEK, 3, 'week-test.com', self::ALICE, '2026-12-12 09:00:00'],
            [self::PAST, 4, 'past-test.com', self::ALICE, '2026-12-01 09:00:00'],
            [self::NG, 5, 'shop-test.com.ng', self::ALICE, '2026-12-19 09:00:00'],
            [self::LEFT, 6, 'left-test.com', self::ALICE, '2026-12-19 09:00:00'],
            [self::ORPHAN, 7, 'orphan-test.com', self::BOB, '2026-12-19 10:00:00'],
        ];
        foreach ($domains as [$id, $line, $name, $account, $registered]) {
            $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
                VALUES (?, ?, 'domain_register', ?, 1, 100, 0, 100, 100, 'namecheap', 50, 'USD', REPEAT('f', 32))")
                ->execute([self::ORDER, $line, $name]);
            $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                VALUES (?, ?, ?, ?, ?, 'namecheap', NULL, 0, ?, '2027-12-01 09:00:00')")
                ->execute([$id, $account, self::ORDER, $line, $name, $registered]);
        }
        $pdo->prepare("INSERT INTO domain_transfers_out (domain_id, account_id, checked_at, started_at, left_at) VALUES (?, ?, NOW(6), NOW(6), NOW(6))")
            ->execute([self::LEFT, self::ALICE]);
    }

    /** @return array<string, UnverifiedDomain> */
    private function due(): array
    {
        $due = [];
        foreach ($this->store->due($this->now, 100) as $domain) {
            $due[$domain->domainId] = $domain;
        }

        return $due;
    }

    public function testOnlyDomainsInsideTheWindowWithAnUnrecordedStageAreDue(): void
    {
        $due = $this->due();

        // Not under a day old, not past the deadline, not .ng, not transferred away; oldest first.
        self::assertSame([self::WEEK, self::TODAY, self::ORPHAN], array_keys($due));
        $today = $due[self::TODAY];
        self::assertSame(['today-test.com', 'namecheap', '2026-12-19 09:00:00', 'ada@example.ng', 'Ada Obi'], [
            $today->name, $today->registrar, $today->startedAt->format('Y-m-d H:i:s'), $today->ownerEmail, $today->ownerName,
        ]);
        self::assertNull($due[self::ORPHAN]->ownerEmail, 'no active owner to email');
    }

    public function testAStageIsRecordedOnceAndTheNextStageIsDueLater(): void
    {
        $today = $this->due()[self::TODAY];
        $emails = 0;
        $email = static function () use (&$emails): void {
            $emails++;
        };

        self::assertTrue($this->store->record($today, 'd1', $this->now, $email));
        self::assertFalse($this->store->record($today, 'd1', $this->now, $email), 'the unique key makes a second a no-op');
        self::assertSame(1, $emails);
        self::assertArrayNotHasKey(self::TODAY, $this->due());

        $this->now = new \DateTimeImmutable('2026-12-26 10:00:00 UTC');
        self::assertArrayHasKey(self::TODAY, $this->due(), 'day 7 is a new stage');
        self::assertTrue($this->store->record($today, 'd7', $this->now, null));
        self::assertArrayNotHasKey(self::TODAY, $this->due());

        $rows = self::pdo()->query("SELECT CONCAT(stage, ':', emailed) FROM domain_verification_reminders WHERE domain_id = '" . self::TODAY . "' ORDER BY sent_at");
        self::assertNotFalse($rows);
        self::assertSame(['d1:1', 'd7:0'], $rows->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testRemindersStopOnceAReadSinceTheStartFindsTheEmailConfirmed(): void
    {
        // PV-331: a confirmed read stops them; one from before the 15 days started, or an unconfirmed one, does not.
        $read = self::pdo()->prepare("INSERT INTO domain_registry_reads (domain_id, read_at, code, verification_read_at, verified, verified_at)
            VALUES (?, '2026-12-20 09:00:00', 'found', ?, ?, ?)");
        $read->execute([self::TODAY, '2026-12-20 09:00:00', 1, '2026-12-19 12:00:00']);
        $read->execute([self::WEEK, '2026-12-11 09:00:00', 1, null]);
        $read->execute([self::ORPHAN, '2026-12-20 09:00:00', 0, null]);

        self::assertSame([self::WEEK, self::ORPHAN], array_keys($this->due()));
    }

    public function testMyDomainsSaysWhetherTheRegistrantConfirmedTheirEmail(): void
    {
        // PV-331: My domains reads the clock in MySQL, so these dates follow it.
        $pdo = self::pdo();
        $pdo->exec("UPDATE domains SET registered_at = UTC_TIMESTAMP(6) - INTERVAL 2 DAY WHERE id IN ('" . self::TODAY . "', '" . self::NEW . "', '" . self::NG . "')");
        $pdo->exec("UPDATE domains SET registered_at = UTC_TIMESTAMP(6) - INTERVAL 20 DAY WHERE id IN ('" . self::WEEK . "', '" . self::PAST . "')");
        $read = $pdo->prepare("INSERT INTO domain_registry_reads (domain_id, read_at, code, verification_read_at, verified, verified_at)
            VALUES (?, UTC_TIMESTAMP(6), 'found', UTC_TIMESTAMP(6), ?, NULL)");
        $read->execute([self::NEW, 1]);
        $read->execute([self::WEEK, 0]);
        $container = AppFactory::create(self::basePath())->container();
        $store = new MysqlDomainPrivacyStore(
            Resolve::get($container, Connection::class),
            Resolve::get($container, Repository::class),
            Resolve::get($container, TransactionManager::class),
        );

        $shown = [];
        foreach ($store->forAccount(self::ALICE, 50, 0) as $domain) {
            $shown[$domain->name] = $domain->toArray()['verification'];
        }
        self::assertSame(['state' => 'confirmed', 'confirm_by' => null], $shown['new-test.com']);
        self::assertSame('waiting', $shown['today-test.com']['state'] ?? null, 'no status read yet: the date only');
        $by = new \DateTimeImmutable($shown['today-test.com']['confirm_by'] ?? 'now');
        self::assertEqualsWithDelta(13 * 86400, $by->getTimestamp() - time(), 120, '15 days from the start');
        self::assertSame('not_confirmed', $shown['week-test.com']['state'] ?? null);
        self::assertNull($shown['past-test.com'], 'past the 15 days with nothing known: nothing to say');
        self::assertNull($shown['shop-test.com.ng'], '.ng has no ICANN verification');
        self::assertArrayNotHasKey('left-test.com', $shown);
    }

    public function testAFailedEmailLeavesNoReminderRow(): void
    {
        $today = $this->due()[self::TODAY];
        try {
            $this->store->record($today, 'd1', $this->now, static function (): void {
                throw new \RuntimeException('outbox down');
            });
            self::fail('the failure was swallowed');
        } catch (\RuntimeException $e) {
            self::assertSame('outbox down', $e->getMessage());
        }

        self::assertArrayHasKey(self::TODAY, $this->due());
    }

    public function testTheRuntimeUserCannotChangeOrDeleteAReminder(): void
    {
        self::assertSame(['SELECT', 'INSERT'], RuntimeGrants::POLICY['domain_verification_reminders']);
    }
}
