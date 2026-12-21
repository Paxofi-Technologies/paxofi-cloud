<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Abuse\AbuseHoldResult;
use PaxofiCloud\Application\Domains\NameServers\NameServerRequestResult;
use PaxofiCloud\Application\Domains\NameServers\NewNameServerChange;
use PaxofiCloud\Application\Domains\Privacy\NewPrivacyChange;
use PaxofiCloud\Application\Domains\Privacy\PrivacyRequestResult;
use PaxofiCloud\Application\Domains\TransferOut\LockRequest;
use PaxofiCloud\Application\Domains\TransferOut\LockRequestResult;
use PaxofiCloud\Application\Domains\TransferOut\NewLockRequest;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAbuseHoldStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainLocks;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainNameServerStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PDOException;

/**
 * Migration 0067 and MysqlDomainAbuseHoldStore on MySQL 8.4: a hold stops
 * waiting changes, refuses new ones except locking, shows on the domain, and
 * is lifted only by a second person (THREAT-MODEL-PROVISIONING.md PV-336 to
 * PV-339; PV-T156, PV-T157).
 */
final class DomainAbuseHoldIntegrationTest extends IntegrationTestCase
{
    private const string ACCOUNT = 'd5000000000000000000000000000001';
    private const string OWNER = 'e5000000000000000000000000000001';
    private const string ORDER = 'c5000000000000000000000000000001';
    private const string DOMAIN = 'f5000000000000000000000000000001';
    private const string STAFF = 'b5000000000000000000000000000001';
    private const string STAFF_TWO = 'b5000000000000000000000000000002';
    private const array AVAILABLE = ['go54:simulated'];

    private MysqlDomainAbuseHoldStore $holds;
    private MysqlDomainPrivacyStore $domains;
    private MysqlDomainLocks $locks;
    private MysqlDomainNameServerStore $nameServers;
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
        $this->domains = new MysqlDomainPrivacyStore($connection, $repository, $transactions);
        $this->holds = new MysqlDomainAbuseHoldStore($connection, $repository, $transactions);
        $this->locks = new MysqlDomainLocks($connection, $repository, $transactions, $this->domains);
        $this->nameServers = new MysqlDomainNameServerStore($connection, $repository, $transactions, $this->domains);
        $this->now = new \DateTimeImmutable('2026-12-21 09:00:00 UTC');

        $pdo = self::pdo();
        $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'T')")->execute([self::ACCOUNT]);
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'owner@example.test', REPEAT('7', 64), 'Ada Owner', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))")->execute([self::OWNER]);
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([self::ACCOUNT, self::OWNER]);
        $pdo->prepare("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
            VALUES (?, 'PXO-2026-000960', ?, ?, 'fulfilled', 'NGN', 100, 0, 100, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', 'key-0000000000000960', REPEAT('h', 64), NOW(6), NOW(6), NOW(6))")
            ->execute([self::ORDER, self::ACCOUNT, self::OWNER]);
        $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id, whois_privacy)
            VALUES (?, 1, 'domain_register', 'held-test.com.ng', 1, 100, 0, 100, 100, 'go54', 50, 'NGN', REPEAT('f', 32), 'private')")->execute([self::ORDER]);
        $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
            VALUES (?, ?, ?, 1, 'held-test.com.ng', 'go54', 'SIM-1', 1, '2026-06-01 10:00:00', '2027-06-01 10:00:00')")
            ->execute([self::DOMAIN, self::ACCOUNT, self::ORDER]);
    }

    private function lockRequest(string $kind): LockRequestResult
    {
        return $this->locks->add(new NewLockRequest(self::DOMAIN, self::ACCOUNT, $kind, self::OWNER, $this->now), self::AVAILABLE, 5, 86400);
    }

    private static function column(string $sql): mixed
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    public function testAHoldStopsWaitingChangesAndRefusesNewOnesButLocking(): void
    {
        self::assertSame(LockRequestResult::ADDED, $this->lockRequest(LockRequest::AUTH_CODE)->result);

        $placed = $this->holds->place(self::DOMAIN, 'phishing', 'Registrar abuse desk report', self::STAFF, $this->now);

        self::assertSame(AbuseHoldResult::DONE, $placed->result);
        self::assertSame(['held-test.com.ng', 'owner@example.test', 'Ada Owner', self::ACCOUNT], [$placed->domainName, $placed->ownerEmail, $placed->ownerName, $placed->accountId]);
        self::assertSame("failed\tabuse_hold", self::column("SELECT CONCAT(state, CHAR(9), last_code) FROM domain_lock_requests WHERE kind = 'auth_code'"), 'PV-336: the waiting code request stops');
        self::assertSame(AbuseHoldResult::ALREADY_HELD, $this->holds->place(self::DOMAIN, 'spam', 'Again', self::STAFF_TWO, $this->now)->result);

        $domain = $this->domains->find(self::ACCOUNT, self::DOMAIN);
        self::assertNotNull($domain);
        self::assertSame('phishing', $domain->toArray()['suspended']);
        self::assertSame(self::STAFF, $domain->abuseHold?->placedBy);

        self::assertSame(LockRequestResult::SUSPENDED, $this->lockRequest(LockRequest::UNLOCK)->result);
        self::assertSame(LockRequestResult::SUSPENDED, $this->lockRequest(LockRequest::AUTH_CODE)->result);
        self::assertSame(LockRequestResult::ADDED, $this->lockRequest(LockRequest::LOCK)->result, 'locking stays allowed');
        self::assertSame(NameServerRequestResult::SUSPENDED, $this->nameServers->add(new NewNameServerChange(self::DOMAIN, self::ACCOUNT, ['ns1.example.net', 'ns2.example.net'], self::OWNER, $this->now), 5, 86400)->result);
        self::assertSame(PrivacyRequestResult::SUSPENDED, $this->domains->add(new NewPrivacyChange(self::DOMAIN, null, WhoisPrivacy::Private, NewPrivacyChange::STAFF, self::STAFF, 'r', null, $this->now), 5, 86400)->result);
    }

    public function testTheRegistrarHoldIsRecordedOnceAndASecondPersonLiftsTheHold(): void
    {
        self::assertSame(AbuseHoldResult::NOT_HELD, $this->holds->release(self::DOMAIN, 'Nothing to lift', self::STAFF, $this->now)->result);
        $this->holds->place(self::DOMAIN, 'malware', 'Report', self::STAFF, $this->now);

        self::assertSame(AbuseHoldResult::DONE, $this->holds->recordRegistrarHold(self::DOMAIN, self::STAFF_TWO, $this->now)->result);
        self::assertSame(AbuseHoldResult::ALREADY_RECORDED, $this->holds->recordRegistrarHold(self::DOMAIN, self::STAFF, $this->now)->result);
        self::assertSame(self::STAFF_TWO, $this->holds->open(self::DOMAIN)?->registrarHoldBy);

        self::assertSame(AbuseHoldResult::SAME_STAFF, $this->holds->release(self::DOMAIN, 'Done', self::STAFF, $this->now)->result);
        self::assertNotNull($this->holds->open(self::DOMAIN));
        self::assertSame(AbuseHoldResult::DONE, $this->holds->release(self::DOMAIN, 'Site cleaned', self::STAFF_TWO, $this->now)->result);
        self::assertNull($this->holds->open(self::DOMAIN));
        self::assertNull($this->domains->find(self::ACCOUNT, self::DOMAIN)?->abuseHold);
        self::assertSame(LockRequestResult::ADDED, $this->lockRequest(LockRequest::UNLOCK)->result, 'changes are allowed again');

        // A new hold can follow a lifted one; the history stays.
        self::assertSame(AbuseHoldResult::DONE, $this->holds->place(self::DOMAIN, 'spam', 'New report', self::STAFF_TWO, $this->now)->result);
        self::assertEquals(2, self::column('SELECT COUNT(*) FROM domain_abuse_holds'));
    }

    public function testTheTableItselfRefusesASecondOpenHoldAndASelfRelease(): void
    {
        $this->holds->place(self::DOMAIN, 'fraud', 'Report', self::STAFF, $this->now);
        $pdo = self::pdo();
        foreach ([
            "INSERT INTO domain_abuse_holds (id, domain_id, account_id, category, reason, placed_by, placed_at)
                VALUES (REPEAT('9', 32), '" . self::DOMAIN . "', '" . self::ACCOUNT . "', 'spam', 'x', '" . self::STAFF_TWO . "', NOW(6))",
            "UPDATE domain_abuse_holds SET released_by = placed_by, released_at = NOW(6), release_reason = 'x'",
            "UPDATE domain_abuse_holds SET released_by = '" . self::STAFF_TWO . "', released_at = NOW(6)",
            "UPDATE domain_abuse_holds SET category = 'rude'",
        ] as $sql) {
            try {
                $pdo->exec($sql);
                self::fail('MySQL accepted: ' . $sql);
            } catch (PDOException) {
            }
        }
        self::assertSame(AbuseHoldResult::NOT_FOUND, $this->holds->place('f5999999999999999999999999999999', 'spam', 'x', self::STAFF, $this->now)->result);
    }
}
