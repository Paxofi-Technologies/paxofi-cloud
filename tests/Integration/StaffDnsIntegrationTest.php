<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Dns\DnsEdit;
use PaxofiCloud\Application\Domains\Dns\DnsResendResult;
use PaxofiCloud\Application\Domains\Dns\StaffDnsChange;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Http\Controllers\Admin\AdminCustomerDnsController;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDnsZoneStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAbuseHoldStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Domains\MysqlStaffDnsStore;
use PaxofiCloud\Infrastructure\Email\OutboxSealer;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;

/** MysqlStaffDnsStore on MySQL 8.4 (THREAT-MODEL-PROVISIONING.md PV-360 to PV-363, PV-T-DNS3). */
final class StaffDnsIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string BOB = 'd1000000000000000000000000000002';
    private const string IDENTITY = 'e1000000000000000000000000000001';
    private const string ORDER = 'c1000000000000000000000000000001';
    private const string OLD = 'f1000000000000000000000000000001';
    private const string LIVE = 'f1000000000000000000000000000002';
    private const string STAFF = 'b1000000000000000000000000000001';

    private MysqlStaffDnsStore $staff;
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
        $domains = new MysqlDomainPrivacyStore($connection, $repository, $transactions);
        $this->staff = new MysqlStaffDnsStore($connection, $repository, $transactions, $domains);
        $this->zones = new MysqlDnsZoneStore($connection, $repository, $transactions, $domains);
        $this->now = new \DateTimeImmutable('2026-12-24 09:00:00 UTC');

        $pdo = self::pdo();
        foreach ([self::ALICE, self::BOB] as $account) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'T')")->execute([$account]);
        }
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'p@example.test', REPEAT('9', 64), 'Pat', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))")->execute([self::IDENTITY]);
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role, created_at) VALUES (?, ?, 'owner', NOW(6))")->execute([self::ALICE, self::IDENTITY]);
        $pdo->prepare("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
            VALUES (?, 'PXO-2026-000001', ?, ?, 'fulfilled', 'NGN', 200, 0, 200, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', 'key-0000000000000001', REPEAT('h', 64), NOW(6), NOW(6), NOW(6))")
            ->execute([self::ORDER, self::ALICE, self::IDENTITY]);
        // The same name held twice over time.
        foreach ([[1, self::OLD, '2025-01-01 10:00:00', '2027-01-01 10:00:00'], [2, self::LIVE, '2026-12-01 10:00:00', '2027-12-01 10:00:00']] as [$no, $id, $from, $to]) {
            $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
                VALUES (?, ?, 'domain_register', ?, 1, 100, 0, 100, 100, 'domainnameapi', 50, 'USD', REPEAT('f', 32))")
                ->execute([self::ORDER, $no, $no === 1 ? 'dns-old.com' : 'dns-test.com']);
            $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                VALUES (?, ?, ?, ?, 'dns-test.com', 'domainnameapi', NULL, 1, ?, ?)")->execute([$id, self::ALICE, self::ORDER, $no, $from, $to]);
        }
    }

    /** Adds a record and leaves its change in the given state. */
    private function change(string $name, string $value, JobState $state = JobState::NeedsStaff): string
    {
        $record = DnsRecord::parse(['name' => $name, 'type' => 'A', 'value' => $value], 'dns-test.com');
        $id = $this->zones->apply(DnsEdit::add(self::LIVE, self::ALICE, self::IDENTITY, $record, $this->now), 500, 1000, 3600)->changeIds[0];
        $claimed = $this->zones->claim($this->now, 600);
        self::assertSame($id, $claimed?->id);
        self::assertTrue($this->zones->finish($claimed, $state, $state === JobState::Succeeded ? null : 'writes_disabled', null, $this->now));
        $this->now = $this->now->modify('+1 second');

        return $id;
    }

    /** @return list<mixed> */
    private function rows(string $sql): array
    {
        $statement = self::pdo()->prepare($sql);
        $statement->execute();

        return array_values($statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    private function left(string $domainId): void
    {
        self::pdo()->prepare('INSERT INTO domain_transfers_out (domain_id, account_id, checked_at, started_at, left_at) VALUES (?, ?, NOW(6), NOW(6), NOW(6))')->execute([$domainId, self::ALICE]);
    }

    public function testANameFindsTheNewestDomainStillWithUsAndItsHolder(): void
    {
        self::assertSame(self::LIVE, $this->staff->domainNamed('dns-test.com'));
        self::assertNull($this->staff->domainNamed('dns-test'));
        self::assertNull($this->staff->domainNamed('dns-test.co%'));
        self::assertSame(['order_number' => 'PXO-2026-000001', 'owner_name' => 'Pat', 'owner_email' => 'p@example.test'], $this->staff->holder(self::LIVE));
        $this->left(self::LIVE);
        self::assertSame(self::OLD, $this->staff->domainNamed('dns-test.com'));
        $this->left(self::OLD);
        self::assertNull($this->staff->domainNamed('dns-test.com'));
    }

    public function testTheLatestChangesComeFirstAndAnOldStuckOneIsStillShown(): void
    {
        $stuck = $this->change('stuck', '192.0.2.1');
        $replaced = $this->change('www', '192.0.2.1');
        $sent = $this->change('www', '192.0.2.2', JobState::Succeeded);

        $id = static fn (StaffDnsChange $c): string => $c->id;
        self::assertSame([$sent, $replaced, $stuck], array_map($id, $this->staff->changes(self::LIVE, 20)));
        $short = $this->staff->changes(self::LIVE, 1);
        self::assertSame([$sent, $stuck], array_map($id, $short), 'the newest, then the older one still stuck; not the one a newer change replaced');
        self::assertSame([false, true], array_map(static fn (StaffDnsChange $c): bool => $c->stuck(), $short));
        self::assertSame([], $this->staff->changes(self::OLD, 20));
        self::assertNotNull($this->zones->records(self::LIVE)[0]->updatedAt);
    }

    public function testAStuckChangeRunsAgainAndSendsTheRecordsAsTheyStand(): void
    {
        $id = $this->change('www', '192.0.2.1');
        $before = $this->rows('SELECT * FROM dns_records');

        $result = $this->staff->resend($id, $this->now);
        self::assertSame([DnsResendResult::QUEUED, self::ALICE, self::LIVE], [$result->result, $result->accountId, $result->domainId]);
        self::assertSame($before, $this->rows('SELECT * FROM dns_records'));
        self::assertSame(DnsResendResult::NOT_WAITING, $this->staff->resend($id, $this->now)->result, 'a second click changes nothing');

        $claimed = $this->zones->claim($this->now, 600);
        self::assertSame([$id, 1], [$claimed?->id, $claimed?->attempt], 'the full number of attempts again');
        self::assertNull($this->zones->claim($this->now, 600));
    }

    public function testAReplacedHeldLeftOrExpiredDomainsChangeIsNotSent(): void
    {
        $old = $this->change('www', '192.0.2.1');
        $new = $this->change('www', '192.0.2.2');
        self::assertSame(DnsResendResult::SUPERSEDED, $this->staff->resend($old, $this->now)->result);
        self::assertSame(DnsResendResult::NOT_FOUND, $this->staff->resend(str_repeat('0', 32), $this->now)->result);
        self::assertSame(DnsResendResult::UNAVAILABLE, $this->staff->resend($new, new \DateTimeImmutable('2028-01-15 00:00:00 UTC'))->result);

        $container = AppFactory::create(self::basePath())->container();
        $holds = new MysqlDomainAbuseHoldStore(Resolve::get($container, Connection::class), Resolve::get($container, Repository::class), Resolve::get($container, TransactionManager::class));
        $holds->place(self::LIVE, 'phishing', 'r', self::STAFF, $this->now);
        self::assertSame(DnsResendResult::SUSPENDED, $this->staff->resend($new, $this->now)->result);
        $this->left(self::LIVE);
        self::assertSame(DnsResendResult::UNAVAILABLE, $this->staff->resend($new, $this->now)->result);
        self::assertSame([['state' => 'needs_staff'], ['state' => 'needs_staff']], $this->rows('SELECT state FROM dns_changes'));
    }

    public function testTheControllerIsWired(): void
    {
        putenv('EMAIL_OUTBOX_PUBLIC_KEY=' . OutboxSealer::generateKeyPair()['public']);
        try {
            $container = AppFactory::create(self::basePath())->container();
            self::assertInstanceOf(AdminCustomerDnsController::class, Resolve::get($container, AdminCustomerDnsController::class));
        } finally {
            putenv('EMAIL_OUTBOX_PUBLIC_KEY');
        }
    }
}
