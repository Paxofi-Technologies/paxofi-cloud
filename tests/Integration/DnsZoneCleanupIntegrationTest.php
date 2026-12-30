<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Dns\Cleanup\PaxofiHosts;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDnsZoneStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Domains\MysqlZoneCleanupStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PDOException;

/** THREAT-MODEL-PROVISIONING §4.41 (PV-348 to PV-354): departures and flags in MySQL. */
final class DnsZoneCleanupIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string BOB = 'd1000000000000000000000000000002';
    private const string IDENTITY = 'e1000000000000000000000000000001';
    private const string ORDER = 'c1000000000000000000000000000001';
    private const string OUT = 'f1000000000000000000000000000001';
    private const string LAPSED = 'f1000000000000000000000000000002';
    private const string REUSED_OLD = 'f1000000000000000000000000000003';
    private const string REUSED_NEW = 'f1000000000000000000000000000004';
    private const string LIVE = 'f1000000000000000000000000000005';

    private MysqlZoneCleanupStore $store;
    private MysqlDnsZoneStore $zones;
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
        $this->store = new MysqlZoneCleanupStore($connection, $repository);
        $this->zones = new MysqlDnsZoneStore($connection, $repository, $transactions, new MysqlDomainPrivacyStore($connection, $repository, $transactions));
        $this->now = new \DateTimeImmutable('2026-12-15 09:00:00 UTC');

        $pdo = self::pdo();
        foreach ([self::ALICE, self::BOB] as $account) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'T')")->execute([$account]);
        }
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'p@example.test', REPEAT('9', 64), 'P', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))")->execute([self::IDENTITY]);
        $pdo->prepare("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
            VALUES (?, 'PXO-2026-000001', ?, ?, 'fulfilled', 'NGN', 200, 0, 200, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', 'key-0000000000000001', REPEAT('h', 64), NOW(6), NOW(6), NOW(6))")
            ->execute([self::ORDER, self::ALICE, self::IDENTITY]);
        $domains = [
            [1, self::OUT, self::ALICE, 'gone-out.com', '2027-06-01 10:00:00'],
            // Past grace and redemption (30 + 30 days by default) on 15 Dec.
            [2, self::LAPSED, self::ALICE, 'lapsed.com', '2026-10-01 10:00:00'],
            [3, self::REUSED_OLD, self::ALICE, 'reused.com', '2026-10-01 10:00:00'],
            // The same name, bought again by another account and live.
            [4, self::REUSED_NEW, self::BOB, 'reused.com', '2027-11-01 10:00:00'],
            [5, self::LIVE, self::ALICE, 'live.com', '2027-06-01 10:00:00'],
        ];
        foreach ($domains as [$no, $id, $account, $name, $expires]) {
            $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
                VALUES (?, ?, 'domain_register', ?, 1, 100, 0, 100, 100, 'domainnameapi', 50, 'USD', REPEAT('f', 32))")
                ->execute([self::ORDER, $no, $name]);
            $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                VALUES (?, ?, ?, ?, ?, 'domainnameapi', NULL, 0, '2025-09-01 10:00:00', ?)")
                ->execute([$id, $account, self::ORDER, $no, $name, $expires]);
        }
        $pdo->prepare("INSERT INTO domain_transfers_out (domain_id, account_id, checked_at, started_at, left_at) VALUES (?, ?, '2026-12-10 08:00:00', '2026-12-05 08:00:00', '2026-12-10 08:00:00')")
            ->execute([self::OUT, self::ALICE]);
    }

    public function testDepartedDomainsAreFoundOnceAndAZoneInUseIsMarked(): void
    {
        self::assertSame(3, $this->store->recordDepartures($this->now));
        self::assertSame(0, $this->store->recordDepartures($this->now), 'found once');

        $due = $this->store->due($this->now, $this->now->modify('-1 day'), 20);
        $byId = [];
        foreach ($due as $zone) {
            $byId[$zone->domainId] = $zone;
        }
        self::assertSame([self::LAPSED, self::REUSED_OLD, self::OUT], array_keys($byId), 'the earliest departure first; live domains never');
        self::assertSame('2026-12-10 08:00:00', $byId[self::OUT]->leftAt->format('Y-m-d H:i:s'));
        self::assertSame('2026-11-30 10:00:00', $byId[self::LAPSED]->leftAt->format('Y-m-d H:i:s'), 'expiry plus grace plus redemption');
        self::assertTrue($byId[self::OUT]->stillLeft && $byId[self::LAPSED]->stillLeft && $byId[self::REUSED_OLD]->stillLeft);
        self::assertFalse($byId[self::LAPSED]->nameInUse);
        self::assertTrue($byId[self::REUSED_OLD]->nameHeld, 'the same name is live in another account');
        self::assertFalse($byId[self::REUSED_OLD]->nameInUse, 'which has no record on our DNS servers yet');
        self::assertFalse($byId[self::LAPSED]->nameHeld);

        $this->store->checked(self::OUT, $this->now, 'still_delegated');
        $this->store->finish(self::LAPSED, $this->now, 'not_registered');
        $later = $this->now->modify('+1 hour');
        self::assertSame([self::REUSED_OLD], array_map(static fn ($z): string => $z->domainId, $this->store->due($later, $later->modify('-1 day'), 20)));
        $nextDay = $this->now->modify('+1 day +1 minute');
        self::assertSame([self::REUSED_OLD, self::OUT], array_map(static fn ($z): string => $z->domainId, $this->store->due($nextDay, $nextDay->modify('-1 day'), 20)));

        // A renewal that moved the expiry back out keeps the zone.
        self::pdo()->exec("UPDATE domains SET expires_at = '2027-10-01 10:00:00' WHERE id = '" . self::REUSED_OLD . "'");
        $again = array_values(array_filter($this->store->due($nextDay, $nextDay->modify('-1 day'), 20), static fn ($z): bool => $z->domainId === self::REUSED_OLD));
        self::assertFalse($again[0]->stillLeft);
    }

    /** PV-400: what the next holder of a name must have removed first. */
    public function testEarlierHoldersOfAName(): void
    {
        $ids = fn (string $name, ?string $holder, bool $simulated = false): array => array_map(
            static fn ($z): string => $z->domainId . ($z->stillLeft ? ' left' : ' held') . ($z->nameInUse ? ' in use' : ''),
            $this->store->earlierHolders($name, $simulated, $holder, $this->now),
        );
        self::assertSame([self::LAPSED . ' left'], $ids('lapsed.com', null));
        self::assertSame([self::LIVE . ' held'], $ids('live.com', null));
        self::assertSame([], $ids('lapsed.com', null, true), 'a simulated name is another name');
        self::assertSame([], $ids('never-held.com', null));
        self::assertSame([], $ids('reused.com', self::REUSED_NEW), 'not found as departed yet');

        $this->store->recordDepartures($this->now);
        self::assertSame([self::REUSED_OLD . ' left'], $ids('reused.com', self::REUSED_NEW));
        self::assertSame([], $ids('lapsed.com', self::LAPSED), 'never its own');

        // Once the holder's own record is there, the zone is theirs.
        self::pdo()->prepare("INSERT INTO dns_changes (id, domain_id, account_id, name, type, actor_id, state, attempts, requested_at, state_changed_at)
            VALUES (REPEAT('b', 32), ?, ?, '@', 'A', ?, 'succeeded', 1, NOW(6), NOW(6))")->execute([self::REUSED_NEW, self::BOB, self::IDENTITY]);
        self::assertSame([self::REUSED_OLD . ' left in use'], $ids('reused.com', self::REUSED_NEW));
        $due = array_filter($this->store->due($this->now, $this->now->modify('-1 day'), 20), static fn ($z): bool => $z->domainId === self::REUSED_OLD);
        self::assertTrue(array_values($due)[0]->nameInUse);

        $this->store->finish(self::REUSED_OLD, $this->now, 'in_use');
        self::assertSame([], $ids('reused.com', self::REUSED_NEW), 'removed once');
    }

    public function testTheDatabaseRefusesAnInconsistentDeparture(): void
    {
        $pdo = self::pdo();
        foreach ([
            "INSERT INTO dns_zone_departures (domain_id, reason, left_at, found_at) VALUES ('" . self::LIVE . "', 'deleted', NOW(6), NOW(6))",
            "INSERT INTO dns_zone_departures (domain_id, reason, left_at, found_at, done_at) VALUES ('" . self::LIVE . "', 'expired', NOW(6), NOW(6), NOW(6))",
            "INSERT INTO dns_zone_departures (domain_id, reason, left_at, found_at, last_code) VALUES ('" . self::LIVE . "', 'expired', NOW(6), NOW(6), 'Bad Code')",
        ] as $sql) {
            try {
                $pdo->exec($sql);
                self::fail('accepted: ' . $sql);
            } catch (PDOException $e) {
                self::assertSame(3819, $e->errorInfo[1] ?? null, $sql);
            }
        }
    }

    public function testRecordsOfLiveDomainsNamingUsAreFlaggedAndShownUntilTheyGo(): void
    {
        $pdo = self::pdo();
        $insert = $pdo->prepare("INSERT INTO dns_records (id, account_id, domain_id, name, type, ttl, content, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 3600, ?, NOW(6), NOW(6))");
        $insert->execute(['a1000000000000000000000000000001', self::ALICE, self::LIVE, 'shop', 'CNAME', 'old-site.paxoficloud.com']);
        $insert->execute(['a1000000000000000000000000000002', self::ALICE, self::LIVE, 'www', 'A', '192.0.2.1']);
        $insert->execute(['a1000000000000000000000000000003', self::ALICE, self::LAPSED, 'shop', 'CNAME', 'old.paxofi.com']);
        $this->store->recordDepartures($this->now);

        // Every one of our domains is searched, the servers' domain included.
        $move = $pdo->prepare("UPDATE dns_records SET content = ? WHERE id = 'a1000000000000000000000000000001'");
        foreach (PaxofiHosts::SUFFIXES as $suffix) {
            $host = 'old-site.' . $suffix;
            $move->execute([$host]);
            self::assertCount(1, $this->store->recordsNamingUs(100), $host);
        }
        $pdo->exec("UPDATE dns_records SET content = 'old-site.paxoficloud.com' WHERE id = 'a1000000000000000000000000000001'");

        $found = $this->store->recordsNamingUs(100);
        self::assertSame(['a1000000000000000000000000000001'], array_map(static fn (array $r): string => $r['id'], $found), 'live domains and host-name records only');
        self::assertSame('old-site.paxoficloud.com', $found[0]['record']->targetHost());

        $flag = ['a1000000000000000000000000000001' => ['domain_id' => self::LIVE, 'account_id' => self::ALICE]];
        self::assertSame(['a1000000000000000000000000000001'], $this->store->replaceFlags($flag, $this->now));
        self::assertSame([], $this->store->replaceFlags($flag, $this->now), 'already flagged');
        $records = $this->zones->records(self::LIVE);
        self::assertSame([true, false], array_map(static fn ($r): bool => $r->flagged, $records));

        // The customer removes the record: its flag goes with it.
        $pdo->exec("DELETE FROM dns_records WHERE id = 'a1000000000000000000000000000001'");
        self::assertSame(0, self::flagCount());

        $insert->execute(['a1000000000000000000000000000004', self::ALICE, self::LIVE, 'blog', 'CNAME', 'blog.paxofi.com']);
        $this->store->replaceFlags(['a1000000000000000000000000000004' => ['domain_id' => self::LIVE, 'account_id' => self::ALICE]], $this->now);
        $this->store->replaceFlags([], $this->now);
        self::assertSame(0, self::flagCount(), 'a fixed record loses its flag');
    }

    private static function flagCount(): int
    {
        $statement = self::pdo()->query('SELECT COUNT(*) AS n FROM dns_record_flags');
        self::assertNotFalse($statement);

        return (int) $statement->fetchColumn();
    }
}
