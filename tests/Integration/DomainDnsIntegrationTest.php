<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Dns\DnsEdit;
use PaxofiCloud\Application\Domains\Dns\DnsEditResult;
use PaxofiCloud\Application\Domains\Dns\DnsChangeStatus;
use PaxofiCloud\Application\Domains\Dns\EmailSetupEdit;
use PaxofiCloud\Application\Domains\Dns\EmailSetupPlan;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\EmailSetup;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDnsZoneStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PDOException;

/** Migrations 0055, 0056 and MysqlDnsZoneStore on MySQL 8.4 (domain management threat model DM-1, DM-2, DM-14 to DM-16). */
final class DomainDnsIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string BOB = 'd1000000000000000000000000000002';
    private const string IDENTITY = 'e1000000000000000000000000000001';
    private const string ORDER = 'c1000000000000000000000000000001';
    private const string SIM = 'f1000000000000000000000000000001';
    private const string REAL = 'f1000000000000000000000000000002';

    private MysqlDnsZoneStore $store;
    private MysqlDomainPrivacyStore $domains;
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
        $this->store = new MysqlDnsZoneStore($connection, $repository, $transactions, $this->domains);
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
        foreach ([[1, 'dns-test.com', 1, self::SIM], [2, 'dns-test.net', 0, self::REAL]] as [$no, $name, $simulated, $id]) {
            $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
                VALUES (?, ?, 'domain_register', ?, 1, 100, 0, 100, 100, 'domainnameapi', 50, 'USD', REPEAT('f', 32))")
                ->execute([self::ORDER, $no, $name]);
            $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                VALUES (?, ?, ?, ?, ?, 'domainnameapi', NULL, ?, '2026-12-01 10:00:00', '2027-12-01 10:00:00')")
                ->execute([$id, self::ALICE, self::ORDER, $no, $name, $simulated]);
        }
    }

    /** @param array<string, mixed> $fields */
    private static function record(array $fields = []): DnsRecord
    {
        return DnsRecord::parse($fields + ['name' => 'www', 'type' => 'A', 'value' => '192.0.2.1'], 'dns-test.com');
    }

    private function add(?DnsRecord $record = null, string $account = self::ALICE, string $domain = self::SIM): DnsEditResult
    {
        return $this->store->apply(DnsEdit::add($domain, $account, self::IDENTITY, $record ?? self::record(), $this->now), 500, 120, 3600);
    }

    public function testRecordsAreStoredQueuedRunAndShown(): void
    {
        $added = $this->add(self::record(['ttl' => 600]));
        self::assertSame(DnsEditResult::APPLIED, $added->result);
        self::assertNotNull($added->recordId);
        self::assertCount(1, $added->changeIds);
        $this->now = $this->now->modify('+1 second');
        self::assertSame(DnsEditResult::APPLIED, $this->add(self::record(['value' => '192.0.2.2', 'ttl' => 900]))->result);
        self::assertSame(DnsEditResult::DUPLICATE, $this->add()->result);
        self::assertSame(DnsEditResult::CNAME_CONFLICT, $this->add(self::record(['type' => 'CNAME', 'value' => 'host.net']))->result);

        $records = $this->store->records(self::SIM);
        self::assertSame([$added->recordId, 900], [$records[0]->id, $records[0]->record->ttl], 'oldest first; the set shares the newest TTL');
        self::assertEquals(new DnsChangeStatus(true, null), $this->store->status(self::SIM));

        $claimed = $this->store->claim($this->now, 600);
        self::assertNotNull($claimed);
        self::assertSame(['dns-test.com', true, 'www', RecordType::A, self::ORDER], [$claimed->zone, $claimed->simulated, $claimed->name, $claimed->type, $claimed->orderId]);
        self::assertNull($this->store->claim($this->now, 600), 'one running change per record set');
        $set = $this->store->recordSet(self::SIM, 'www', RecordType::A);
        self::assertSame(['192.0.2.1', '192.0.2.2'], array_map(static fn (DnsRecord $r): string => $r->content, $set));
        self::assertTrue($this->store->finish($claimed, JobState::Failed, 'dns_refused', null, $this->now));
        self::assertEquals(new DnsChangeStatus(true, DnsChangeStatus::FAILED), $this->store->status(self::SIM));

        $second = $this->store->claim($this->now, 600);
        self::assertNotNull($second);
        self::assertTrue($this->store->finish($second, JobState::Succeeded, null, null, $this->now));
        self::assertEquals(new DnsChangeStatus(false, null), $this->store->status(self::SIM), 'a later success clears the failure');
    }

    public function testUpdatesAndDeletesWorkByIdWithinTheAccount(): void
    {
        $id = (string) $this->add()->recordId;
        $move = DnsEdit::update(self::SIM, self::ALICE, self::IDENTITY, $id, self::record(['name' => 'shop', 'type' => 'CNAME', 'value' => 'shops.host.net']), $this->now);
        $moved = $this->store->apply($move, 500, 120, 3600);
        self::assertSame([DnsEditResult::APPLIED, $id], [$moved->result, $moved->recordId]);
        self::assertCount(2, $moved->changeIds, 'the old set and the new one');
        self::assertSame(DnsEditResult::UNCHANGED, $this->store->apply($move, 500, 120, 3600)->result);

        self::assertSame(DnsEditResult::NOT_FOUND, $this->store->apply(DnsEdit::delete(self::SIM, self::BOB, self::IDENTITY, $id, $this->now), 500, 120, 3600)->result);
        self::assertSame(DnsEditResult::RECORD_NOT_FOUND, $this->store->apply(DnsEdit::delete(self::SIM, self::ALICE, self::IDENTITY, str_repeat('b', 32), $this->now), 500, 120, 3600)->result);
        self::assertSame(DnsEditResult::APPLIED, $this->store->apply(DnsEdit::delete(self::SIM, self::ALICE, self::IDENTITY, $id, $this->now), 500, 120, 3600)->result);
        self::assertSame([], $this->store->records(self::SIM));
    }

    public function testAnotherAccountARealDomainAndThePastGraceAreRefused(): void
    {
        self::assertSame(DnsEditResult::NOT_FOUND, $this->add(account: self::BOB)->result);
        self::assertSame(DnsEditResult::UNAVAILABLE, $this->add(domain: self::REAL)->result);
        $this->now = new \DateTimeImmutable('2028-02-01 00:00:00 UTC');
        self::assertSame(DnsEditResult::UNAVAILABLE, $this->add()->result);
        $count = self::pdo()->query('SELECT COUNT(*) FROM dns_changes');
        self::assertNotFalse($count);
        self::assertSame(0, (int) $count->fetchColumn());
    }

    public function testChangesPerAccountPerHourAndRecordsPerZoneAreCapped(): void
    {
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(DnsEditResult::APPLIED, $this->store->apply(DnsEdit::add(self::SIM, self::ALICE, self::IDENTITY, self::record(['name' => 'h' . $i]), $this->now), 500, 3, 3600)->result);
            $this->now = $this->now->modify('+1 minute');
        }
        $limited = $this->store->apply(DnsEdit::add(self::SIM, self::ALICE, self::IDENTITY, self::record(['name' => 'h9']), $this->now), 500, 3, 3600);
        self::assertSame(DnsEditResult::TOO_MANY, $limited->result);
        self::assertSame(3600 - 3 * 60, $limited->retryAfter);

        self::assertSame(DnsEditResult::ZONE_FULL, $this->store->apply(DnsEdit::add(self::SIM, self::ALICE, self::IDENTITY, self::record(['name' => 'h9']), $this->now), 3, 120, 3600)->result);
    }

    public function testTheDatabaseRefusesWhatTheApplicationNeverWrites(): void
    {
        $insert = self::pdo()->prepare("INSERT INTO dns_records (id, account_id, domain_id, name, type, ttl, content, created_at, updated_at)
            VALUES (REPEAT('a', 32), ?, ?, ?, ?, ?, ?, NOW(6), NOW(6))");
        foreach ([
            ['WWW', 'A', 3600, '192.0.2.1', 'chk_dns_records_name'],
            ['www', 'NS', 3600, 'ns1.host.net', 'chk_dns_records_type'],
            ['www', 'A', 60, '192.0.2.1', 'chk_dns_records_ttl'],
            ['www', 'TXT', 3600, "a\nb", 'chk_dns_records_content'],
        ] as [$name, $type, $ttl, $content, $check]) {
            try {
                $insert->execute([self::ALICE, self::SIM, $name, $type, $ttl, $content]);
                self::fail('stored: ' . $check);
            } catch (PDOException $e) {
                self::assertStringContainsString($check, $e->getMessage());
            }
        }
    }

    public function testALostLeaseIsReclaimed(): void
    {
        $this->add();
        self::assertNotNull($this->store->claim($this->now, 600));
        self::assertSame([], $this->store->reclaimExpired($this->now, 5));
        $reclaimed = $this->store->reclaimExpired($this->now->modify('+601 seconds'), 5);
        self::assertCount(1, $reclaimed);
        self::assertSame([self::ALICE, self::ORDER, self::SIM, false], [$reclaimed[0]->accountId, $reclaimed[0]->orderId, $reclaimed[0]->domainId, $reclaimed[0]->needsStaff]);
    }

    /** THREAT-MODEL-PROVISIONING.md PV-368, PV-369, PV-372. */
    public function testEmailIsSetUpWholeOrNotAtAll(): void
    {
        foreach ([['name' => '@', 'type' => 'MX', 'priority' => 10, 'value' => 'mail.old.example'], ['name' => 'autodiscover'], ['name' => '@', 'type' => 'TXT', 'value' => 'v=spf1 a -all', 'ttl' => 600]] as $fields) {
            self::assertSame(DnsEditResult::APPLIED, $this->add(self::record($fields))->result);
        }
        while (($c = $this->store->claim($this->now, 600)) !== null) {
            $this->store->finish($c, JobState::Succeeded, null, null, $this->now);
        }
        $this->now = $this->now->modify('+1 minute');
        $setup = EmailSetup::parse(['provider' => 'microsoft', 'mail_host' => 'dns-test-com.mail.protection.outlook.com', 'verification' => 'MS=ms12345678'], 'dns-test.com');
        $domain = $this->domains->find(self::ALICE, self::SIM);
        self::assertNotNull($domain);
        $plan = EmailSetupPlan::decide($domain, $this->store->records(self::SIM), $setup, 500, $this->now)->fingerprint();
        $apply = fn (string $seen, bool $replace, string $account = self::ALICE, int $limit = 120): DnsEditResult => $this->store->applyEmailSetup(new EmailSetupEdit(self::SIM, $account, self::IDENTITY, $setup, $seen, $replace, $this->now), 500, $limit, 3600);

        $before = $this->store->records(self::SIM);
        self::assertSame(DnsEditResult::NOT_FOUND, $apply($plan, true, self::BOB)->result);
        self::assertSame(DnsEditResult::PLAN_CHANGED, $apply(str_repeat('0', 64), true)->result);
        self::assertSame(DnsEditResult::CONFIRM_REMOVAL, $apply($plan, false)->result);
        self::assertSame(DnsEditResult::TOO_MANY, $apply($plan, true, limit: 6)->result, 'three made, four more needed');
        self::assertEquals($before, $this->store->records(self::SIM));

        self::assertSame(DnsEditResult::APPLIED, $apply($plan, true)->result);
        $lines = array_map(static fn ($z): string => $z->record->name . ' ' . $z->record->type->value . ' ' . $z->record->ttl . ' ' . $z->record->content, $this->store->records(self::SIM));
        sort($lines);
        self::assertSame([
            '@ MX 3600 0 dns-test-com.mail.protection.outlook.com',
            '@ TXT 600 MS=ms12345678',
            '@ TXT 600 v=spf1 a include:spf.protection.outlook.com -all',
            'autodiscover CNAME 3600 autodiscover.outlook.com',
        ], $lines);
        $sent = [];
        while (($c = $this->store->claim($this->now, 600)) !== null) {
            $sent[] = $c->name . ' ' . $c->type->value;
            $this->store->finish($c, JobState::Succeeded, null, null, $this->now);
        }
        self::assertSame(['@ MX', 'autodiscover A', 'autodiscover CNAME', '@ TXT'], $sent, 'the removed set is sent before the name that replaces it');
    }

    /** PV-372: an edit that changes a record's type clears the old set first. */
    public function testAChangedTypeIsSentOldSetFirst(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $id = $this->add(self::record(['name' => 'h' . $i]))->recordId;
            self::assertNotNull($id);
            $edited = $this->store->apply(DnsEdit::update(self::SIM, self::ALICE, self::IDENTITY, $id, self::record(['name' => 'h' . $i, 'type' => 'CNAME', 'value' => 'host.net']), $this->now->modify('+1 second')), 500, 120, 3600);
            self::assertCount(2, $edited->changeIds);
            $sent = [];
            while (($c = $this->store->claim($this->now->modify('+1 second'), 600)) !== null) {
                $sent[] = $c->type->value;
                $this->store->finish($c, JobState::Succeeded, null, null, $this->now->modify('+1 second'));
            }
            self::assertSame(['A', 'A', 'CNAME'], $sent);
        }
    }
}
