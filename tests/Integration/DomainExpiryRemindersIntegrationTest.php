<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Expiry\ExpiringDomain;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Domains\ExpiryReminder;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Database\RuntimeGrants;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainExpiryReminderStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;

/**
 * Migration 0053 and MysqlDomainExpiryReminderStore on MySQL 8.4
 * (THREAT-MODEL-PROVISIONING.md §4.27, PV-219 to PV-222; PV-T114).
 */
final class DomainExpiryRemindersIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd2000000000000000000000000000001';
    private const string BOB = 'd2000000000000000000000000000002';
    private const string IDENTITY = 'e2000000000000000000000000000001';
    private const string ORDER = 'c2000000000000000000000000000001';
    private const string RENEWAL_ORDER = 'c2000000000000000000000000000002';
    private const string SOON = 'f2000000000000000000000000000001';
    private const string LATER = 'f2000000000000000000000000000002';
    private const string LAPSED = 'f2000000000000000000000000000003';
    private const string RENEWING = 'f2000000000000000000000000000004';
    private const string RENEWED = 'f2000000000000000000000000000005';
    private const string ORPHAN = 'f2000000000000000000000000000006';

    private MysqlDomainExpiryReminderStore $store;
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
        $this->store = new MysqlDomainExpiryReminderStore($connection, $repository, $transactions);
        $this->now = new \DateTimeImmutable('2026-12-15 09:00:00 UTC');

        $pdo = self::pdo();
        foreach ([self::ALICE, self::BOB] as $account) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'T')")->execute([$account]);
        }
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'ada@example.ng', REPEAT('8', 64), 'Ada Obi', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))")->execute([self::IDENTITY]);
        // Only Alice's account has an owner; Bob's has none (PV-222).
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([self::ALICE, self::IDENTITY]);
        $this->order(self::ORDER, 'PXO-2026-000001', self::ALICE, 'fulfilled', 'key-0000000000000001');
        $this->order(self::RENEWAL_ORDER, 'PXO-2026-000002', self::ALICE, 'fulfilling', 'key-0000000000000002');

        // [id, line, name, account, expires]
        $domains = [
            [self::SOON, 1, 'soon-test.com', self::ALICE, '2026-12-20 09:00:00'],
            [self::LATER, 2, 'later-test.com', self::ALICE, '2027-04-01 09:00:00'],
            [self::LAPSED, 3, 'lapsed-test.com', self::ALICE, '2026-11-01 09:00:00'],
            [self::RENEWING, 4, 'renewing-test.com', self::ALICE, '2026-12-20 09:00:00'],
            [self::RENEWED, 5, 'renewed-test.com', self::ALICE, '2026-12-20 09:00:00'],
            [self::ORPHAN, 6, 'orphan-test.com', self::BOB, '2026-12-21 09:00:00'],
        ];
        foreach ($domains as [$id, $line, $name, $account, $expires]) {
            $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
                VALUES (?, ?, 'domain_register', ?, 1, 100, 0, 100, 100, 'spaceship', 50, 'USD', REPEAT('f', 32))")
                ->execute([self::ORDER, $line, $name]);
            $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                VALUES (?, ?, ?, ?, ?, 'spaceship', NULL, 0, '2025-12-01 10:00:00', ?)")
                ->execute([$id, $account, self::ORDER, $line, $name, $expires]);
        }
        // A renewal being fulfilled (PV-220).
        $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id, renews_domain_id)
            VALUES (?, 1, 'domain_renew', 'renewing-test.com', 1, 100, 0, 100, 100, 'spaceship', 50, 'USD', REPEAT('f', 32), ?)")
            ->execute([self::RENEWAL_ORDER, self::RENEWING]);
        // A confirmed renewal moves the expiry a year out (PV-146, PV-219).
        $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id, renews_domain_id)
            VALUES (?, 2, 'domain_renew', 'renewed-test.com', 1, 100, 0, 100, 100, 'spaceship', 50, 'USD', REPEAT('f', 32), ?)")
            ->execute([self::RENEWAL_ORDER, self::RENEWED]);
        $pdo->prepare("INSERT INTO domain_renewals (id, domain_id, order_id, line_no, years, expires_before, expires_at, simulated, renewed_at)
            VALUES (REPEAT('a', 32), ?, ?, 2, 1, '2026-12-20 09:00:00', '2027-12-20 09:00:00', 0, NOW(6))")
            ->execute([self::RENEWED, self::RENEWAL_ORDER]);
    }

    private function order(string $id, string $number, string $account, string $status, string $key): void
    {
        self::pdo()->prepare("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
            VALUES (?, ?, ?, ?, ?, 'NGN', 200, 0, 200, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', ?, REPEAT('h', 64), NOW(6), NOW(6), NOW(6))")
            ->execute([$id, $number, $account, self::IDENTITY, $status, $key]);
    }

    /** @return array<string, ExpiringDomain> */
    private function due(): array
    {
        $due = [];
        foreach ($this->store->due($this->now, 100) as $domain) {
            $due[$domain->domainId] = $domain;
        }

        return $due;
    }

    public function testOnlyDomainsWithAnUnrecordedCurrentStageAreDue(): void
    {
        $due = $this->due();

        // Not more than 60 days out, not past grace, not renewing, not already renewed.
        self::assertSame([self::SOON, self::ORPHAN], array_keys($due), 'PV-219, PV-220, oldest expiry first');
        $soon = $due[self::SOON];
        self::assertSame(['soon-test.com', '2026-12-20 09:00:00', 30, 'ada@example.ng', 'Ada Obi'], [
            $soon->name, $soon->expiresAt->format('Y-m-d H:i:s'), $soon->graceDays, $soon->ownerEmail, $soon->ownerName,
        ]);
        self::assertNull($due[self::ORPHAN]->ownerEmail, 'PV-222: no active owner');
    }

    /** PV-305: an earlier day from a registrar read in the last 72 hours brings the reminder forward. */
    public function testAnEarlierRecentRegistrarExpiryBringsTheReminderForward(): void
    {
        $read = self::pdo()->prepare("INSERT INTO domain_registry_reads (domain_id, read_at, code, registry_expiry) VALUES (?, ?, 'found', ?)");
        $read->execute([self::LATER, '2026-12-14 09:00:00', '2027-01-10']);

        $due = $this->due();
        self::assertArrayHasKey(self::LATER, $due);
        self::assertSame('2027-01-10 09:00:00', $due[self::LATER]->expiresAt->format('Y-m-d H:i:s'), 'the registrar day, at our time of day');

        self::pdo()->prepare('UPDATE domain_registry_reads SET read_at = ? WHERE domain_id = ?')->execute(['2026-12-11 09:00:00', self::LATER]);
        self::assertArrayNotHasKey(self::LATER, $this->due(), 'a read older than 72 hours does not count');

        self::pdo()->prepare('UPDATE domain_registry_reads SET read_at = ?, registry_expiry = ? WHERE domain_id = ?')->execute(['2026-12-15 08:00:00', '2027-05-01', self::LATER]);
        self::assertArrayNotHasKey(self::LATER, $this->due(), 'a later registrar day changes nothing');
    }

    public function testAStageIsRecordedOnceWithItsEmailInOneTransaction(): void
    {
        $soon = $this->due()[self::SOON];
        $emails = 0;
        $email = static function () use (&$emails): void {
            $emails++;
        };

        self::assertTrue($this->store->record($soon, ExpiryReminder::D7, $this->now, $email));
        self::assertFalse($this->store->record($soon, ExpiryReminder::D7, $this->now, $email), 'PV-221, PV-T114');
        self::assertSame(1, $emails);
        self::assertArrayNotHasKey(self::SOON, $this->due());

        // The next stage is due again.
        $this->now = new \DateTimeImmutable('2026-12-19 10:00:00 UTC');
        self::assertArrayHasKey(self::SOON, $this->due());
        self::assertTrue($this->store->record($soon, ExpiryReminder::D1, $this->now, null));

        $rows = self::pdo()->query("SELECT CONCAT(stage, ':', emailed) FROM domain_expiry_reminders WHERE domain_id = '" . self::SOON . "' ORDER BY sent_at");
        self::assertNotFalse($rows);
        self::assertSame(['d7:1', 'd1:0'], $rows->fetchAll(\PDO::FETCH_COLUMN), 'PV-222: emailed only when there was someone to email');
    }

    public function testAFailedEmailLeavesNoReminderRow(): void
    {
        $soon = $this->due()[self::SOON];
        try {
            $this->store->record($soon, ExpiryReminder::D7, $this->now, static function (): void {
                throw new \RuntimeException('outbox down');
            });
            self::fail('the failure was swallowed');
        } catch (\RuntimeException $e) {
            self::assertSame('outbox down', $e->getMessage());
        }

        self::assertArrayHasKey(self::SOON, $this->due(), 'PV-221: neither the row nor the email');
    }

    public function testTheRuntimeUserCannotChangeOrDeleteAReminder(): void
    {
        self::assertSame(['SELECT', 'INSERT'], RuntimeGrants::POLICY['domain_expiry_reminders']);
    }
}
