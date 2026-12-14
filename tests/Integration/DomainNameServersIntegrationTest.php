<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\NameServers\NameServerRequestResult;
use PaxofiCloud\Application\Domains\NameServers\NewNameServerChange;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainNameServerStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PDOException;

/**
 * Migration 0052 and MysqlDomainNameServerStore on MySQL 8.4
 * (THREAT-MODEL-PROVISIONING.md PV-165, PV-167 to PV-170, PV-173; PV-T97, PV-T98, PV-T100).
 */
final class DomainNameServersIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string BOB = 'd1000000000000000000000000000002';
    private const string IDENTITY = 'e1000000000000000000000000000001';
    private const string ORDER = 'c1000000000000000000000000000001';
    private const string DNA = 'f1000000000000000000000000000001';
    private const string NC = 'f1000000000000000000000000000002';
    private const array HOSTS = ['ns1.host.net', 'ns2.host.net'];

    private MysqlDomainPrivacyStore $domains;
    private MysqlDomainNameServerStore $store;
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
        $this->store = new MysqlDomainNameServerStore($connection, $repository, $transactions, $this->domains);
        $this->now = new \DateTimeImmutable('2026-12-14 09:00:00 UTC');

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
        foreach ([[1, 'ns-test.com', 'domainnameapi', self::DNA], [2, 'ns-test.net', 'namecheap', self::NC]] as [$no, $name, $registrar, $id]) {
            $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
                VALUES (?, ?, 'domain_register', ?, 1, 100, 0, 100, 100, ?, 50, 'USD', REPEAT('f', 32))")
                ->execute([self::ORDER, $no, $name, $registrar]);
            $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, NULL, 0, '2026-12-01 10:00:00', '2027-12-01 10:00:00')")
                ->execute([$id, self::ALICE, self::ORDER, $no, $name, $registrar]);
        }
    }

    /** @param list<string> $hosts */
    private function ask(array $hosts = self::HOSTS, string $account = self::ALICE, string $domain = self::DNA): NameServerRequestResult
    {
        return $this->store->add(new NewNameServerChange($domain, $account, $hosts, self::IDENTITY, $this->now), 5, 86400);
    }

    private function runNext(JobState $state, ?string $code = null): void
    {
        $claimed = $this->store->claim($this->now, 600);
        self::assertNotNull($claimed);
        self::assertSame(['ns-test.com', 'domainnameapi', false], [$claimed->domain, $claimed->registrar, $claimed->simulated]);
        self::assertTrue($this->store->finish($claimed, $state, $code, null, $this->now));
    }

    public function testAChangeIsQueuedRunAndThenShownAsCurrent(): void
    {
        $domain = $this->domains->find(self::ALICE, self::DNA);
        self::assertNotNull($domain);
        self::assertSame([null, null, null], [$domain->nameServers, $domain->nameServerChange, $domain->nameServersUnchangeable]);

        self::assertSame(NameServerRequestResult::ADDED, $this->ask()->result);
        $queued = $this->domains->find(self::ALICE, self::DNA);
        self::assertNotNull($queued);
        self::assertSame(self::HOSTS, $queued->nameServerChange?->hosts);
        self::assertTrue($queued->nameServerChangeOpen());
        self::assertSame(NameServerRequestResult::PENDING, $this->ask(['a.b.co', 'c.d.co'])->result);

        $this->runNext(JobState::Succeeded);
        $done = $this->domains->find(self::ALICE, self::DNA);
        self::assertNotNull($done);
        self::assertSame(self::HOSTS, $done->nameServers);
        self::assertSame(NameServerRequestResult::UNCHANGED, $this->ask(array_reverse(self::HOSTS))->result);

        // A later refused change keeps the last succeeded list as current.
        $this->now = $this->now->modify('+1 minute');
        self::assertSame(NameServerRequestResult::ADDED, $this->ask(['a.b.co', 'c.d.co'])->result);
        $this->runNext(JobState::Failed, 'nameservers_refused');
        $after = $this->domains->find(self::ALICE, self::DNA);
        self::assertNotNull($after);
        self::assertSame(self::HOSTS, $after->nameServers);
        self::assertSame(['a.b.co', 'c.d.co'], $after->nameServerChange?->hosts);
        self::assertSame(JobState::Failed, $after->nameServerChange->state);
    }

    public function testAnotherAccountAnUnsupportedRegistrarAndThePastGraceAreRefused(): void
    {
        self::assertSame(NameServerRequestResult::NOT_FOUND, $this->ask(account: self::BOB)->result);
        self::assertSame(NameServerRequestResult::UNAVAILABLE, $this->ask(domain: self::NC)->result);
        $this->now = new \DateTimeImmutable('2028-02-01 00:00:00 UTC');
        self::assertSame(NameServerRequestResult::UNAVAILABLE, $this->ask()->result);
        $count = self::pdo()->query('SELECT COUNT(*) FROM domain_nameserver_changes');
        self::assertNotFalse($count);
        self::assertSame(0, (int) $count->fetchColumn());
    }

    public function testFiveRequestsADayPerDomain(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            self::assertSame(NameServerRequestResult::ADDED, $this->ask(['ns1.h' . $i . '.net', 'ns2.h' . $i . '.net'])->result);
            $this->runNext(JobState::Failed, 'nameservers_refused');
            $this->now = $this->now->modify('+1 minute');
        }
        $refused = $this->ask(['a.b.co', 'c.d.co']);
        self::assertSame(NameServerRequestResult::TOO_MANY, $refused->result);
        self::assertSame(86400 - 5 * 60, $refused->retryAfter);
    }

    public function testTheDatabaseRefusesAMalformedHostList(): void
    {
        $insert = self::pdo()->prepare("INSERT INTO domain_nameserver_changes (id, domain_id, account_id, nameservers, actor_id, requested_at, state, next_attempt_at, state_changed_at)
            VALUES (REPEAT('a', 32), ?, ?, ?, ?, NOW(6), 'queued', NOW(6), NOW(6))");
        foreach (['ns1.host.net', 'NS1.HOST.NET,ns2.host.net', 'ns1.host.net, ns2.host.net', 'a.b,c.d,e.f,g.h,i.j', 'ns1.host.net,https://x.y'] as $bad) {
            try {
                $insert->execute([self::DNA, self::ALICE, $bad, self::IDENTITY]);
                self::fail('stored: ' . $bad);
            } catch (PDOException $e) {
                self::assertStringContainsString('chk_domain_nameserver_changes_hosts', $e->getMessage());
            }
        }
    }

    public function testALostLeaseIsReclaimed(): void
    {
        $this->ask();
        self::assertNotNull($this->store->claim($this->now, 600));
        self::assertSame([], $this->store->reclaimExpired($this->now, 5));
        $reclaimed = $this->store->reclaimExpired($this->now->modify('+601 seconds'), 5);
        self::assertCount(1, $reclaimed);
        self::assertSame([self::ALICE, self::ORDER, false], [$reclaimed[0]->accountId, $reclaimed[0]->orderId, $reclaimed[0]->needsStaff]);
    }
}
