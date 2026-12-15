<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Database\RuntimeGrants;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainRestoreRequestStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;

/**
 * Migration 0054, MysqlDomainRestoreRequestStore and the redemption fields of
 * MysqlDomainPrivacyStore on MySQL 8.4 (THREAT-MODEL-PROVISIONING.md §4.28,
 * PV-227, PV-230; PV-T116, PV-T117).
 */
final class DomainRestoreIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd3000000000000000000000000000001';
    private const string BOB = 'd3000000000000000000000000000002';
    private const string IDENTITY = 'e3000000000000000000000000000001';
    private const string ORDER = 'c3000000000000000000000000000001';
    private const string RENEWAL_ORDER = 'c3000000000000000000000000000002';
    private const string LAPSED = 'f3000000000000000000000000000001';
    private const string NET = 'f3000000000000000000000000000002';

    private MysqlDomainRestoreRequestStore $requests;
    private MysqlDomainPrivacyStore $domains;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->requests = new MysqlDomainRestoreRequestStore($connection);
        $this->domains = new MysqlDomainPrivacyStore($connection, $repository, Resolve::get($container, TransactionManager::class));

        $pdo = self::pdo();
        foreach ([self::ALICE, self::BOB] as $account) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'T')")->execute([$account]);
        }
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'ada@example.ng', REPEAT('8', 64), 'Ada Obi', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))")->execute([self::IDENTITY]);
        $this->order(self::ORDER, 'PXO-2026-000001', 'key-0000000000000001');
        $this->order(self::RENEWAL_ORDER, 'PXO-2026-000002', 'key-0000000000000002');
        foreach ([[self::LAPSED, 1, 'lapsed-test.com'], [self::NET, 2, 'short-test.net']] as [$id, $line, $name]) {
            $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
                VALUES (?, ?, 'domain_register', ?, 1, 100, 0, 100, 100, 'namecheap', 50, 'USD', REPEAT('f', 32))")
                ->execute([self::ORDER, $line, $name]);
            $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                VALUES (?, ?, ?, ?, ?, 'namecheap', NULL, 0, '2025-11-01 09:00:00', '2026-11-01 09:00:00')")
                ->execute([$id, self::ALICE, self::ORDER, $line, $name]);
        }
        // Staff set .net to 10 redemption days and 5 grace days; .com keeps the defaults (DX-9).
        $pdo->exec("INSERT INTO domain_extension_settings (tld, grace_days, redemption_days, updated_at) VALUES ('net', 5, 10, UTC_TIMESTAMP(6))");
    }

    private function order(string $id, string $number, string $key): void
    {
        self::pdo()->prepare("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
            VALUES (?, ?, ?, ?, 'fulfilled', 'NGN', 200, 0, 200, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', ?, REPEAT('h', 64), NOW(6), NOW(6), NOW(6))")
            ->execute([$id, $number, self::ALICE, self::IDENTITY, $key]);
    }

    public function testTheExtensionsRedemptionDaysReachTheDomain(): void
    {
        $lapsed = $this->domains->find(self::ALICE, self::LAPSED);
        $net = $this->domains->find(self::ALICE, self::NET);
        self::assertNotNull($lapsed);
        self::assertNotNull($net);

        self::assertSame([30, 30], [$lapsed->graceDays, $lapsed->redemptionDays], 'DX-9 defaults');
        self::assertSame([5, 10], [$net->graceDays, $net->redemptionDays]);
        self::assertSame('2026-12-31T09:00:00+00:00', $lapsed->toArray()['redemption_ends_at']);
        self::assertSame('2026-11-16T09:00:00+00:00', $net->toArray()['redemption_ends_at']);
        self::assertFalse($lapsed->toArray()['restore']['renews_after_expiry'], 'PV-228: Namecheap renews only before expiry');
        self::assertNull($lapsed->restoreRequestedAt);
    }

    public function testOneRequestPerDomainAndExpiry(): void
    {
        $expiry = new \DateTimeImmutable('2026-11-01 09:00:00 UTC');
        $at = new \DateTimeImmutable('2026-12-15 09:30:00.250000 UTC');

        self::assertTrue($this->requests->add(str_repeat('a', 32), self::LAPSED, self::ALICE, self::IDENTITY, $expiry, $at));
        self::assertFalse($this->requests->add(str_repeat('b', 32), self::LAPSED, self::ALICE, self::IDENTITY, $expiry, $at->modify('+1 minute')), 'PV-230, PV-T117');

        $lapsed = $this->domains->find(self::ALICE, self::LAPSED);
        self::assertSame('2026-12-15T09:30:00+00:00', $lapsed?->toArray()['restore']['requested_at']);
        self::assertNull($this->domains->find(self::BOB, self::LAPSED), 'PV-T116: another account sees nothing');
        self::assertNull($this->domains->find(self::ALICE, self::NET)?->restoreRequestedAt);
    }

    public function testARenewalStartsAFreshTerm(): void
    {
        $this->requests->add(str_repeat('a', 32), self::LAPSED, self::ALICE, self::IDENTITY, new \DateTimeImmutable('2026-11-01 09:00:00 UTC'), new \DateTimeImmutable('2026-12-15 09:30:00 UTC'));
        $pdo = self::pdo();
        $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id, renews_domain_id)
            VALUES (?, 1, 'domain_renew', 'lapsed-test.com', 1, 100, 0, 100, 100, 'namecheap', 50, 'USD', REPEAT('f', 32), ?)")
            ->execute([self::RENEWAL_ORDER, self::LAPSED]);
        $pdo->prepare("INSERT INTO domain_renewals (id, domain_id, order_id, line_no, years, expires_before, expires_at, simulated, renewed_at)
            VALUES (REPEAT('c', 32), ?, ?, 1, 1, '2026-11-01 09:00:00', '2027-11-01 09:00:00', 0, NOW(6))")
            ->execute([self::LAPSED, self::RENEWAL_ORDER]);

        self::assertNull($this->domains->find(self::ALICE, self::LAPSED)?->restoreRequestedAt, 'PV-230: a request belongs to one expiry');
        self::assertTrue($this->requests->add(str_repeat('d', 32), self::LAPSED, self::ALICE, self::IDENTITY, new \DateTimeImmutable('2027-11-01 09:00:00 UTC'), new \DateTimeImmutable('2027-12-15 09:30:00 UTC')));
    }

    public function testAnOtherDatabaseFailureIsNotTakenForADuplicate(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->requests->add('not-hex', self::LAPSED, self::ALICE, self::IDENTITY, new \DateTimeImmutable('2026-11-01 09:00:00 UTC'), new \DateTimeImmutable('2026-12-15 09:30:00 UTC'));
    }

    public function testTheRuntimeUserCannotChangeOrDeleteARequest(): void
    {
        self::assertSame(['SELECT', 'INSERT'], RuntimeGrants::POLICY['domain_restore_requests']);
    }
}
