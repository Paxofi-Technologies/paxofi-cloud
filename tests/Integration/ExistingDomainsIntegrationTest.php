<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainRefused;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainsAdmin;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainSync;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAssignmentStore;
use PaxofiCloud\Infrastructure\Domains\MysqlExistingDomainStore;
use PaxofiCloud\Infrastructure\Domains\MysqlRenewalGuardStore;
use PaxofiCloud\Infrastructure\Domains\MysqlSharedEmailStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedDomainList;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingCircuit;
use PaxofiCloud\Tests\Support\ScriptedDomainLister;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;

/** Domains found at the registrars, on MySQL (migration 0077; THREAT-MODEL-EXISTING-DOMAINS.md ED-1 to ED-6, ED-17 to ED-21). */
final class ExistingDomainsIntegrationTest extends IntegrationTestCase
{
    private const string ADMIN = 'a0000000000000000000000000000000';
    private const string SUPPORT = 'e0000000000000000000000000000000';

    private MysqlExistingDomainStore $store;
    private MutableClock $clock;
    private InMemoryAuditLog $audit;
    private ScriptedDomainLister $dna;
    private ScriptedDomainLister $namecheap;
    private ExistingDomainsAdmin $admin;
    /** @var list<int> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->store = new MysqlExistingDomainStore($connection, $repository, Resolve::get($container, TransactionManager::class));
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-26 12:00:00 UTC'));
        $this->audit = new InMemoryAuditLog();
        $this->dna = new ScriptedDomainLister('domainnameapi');
        $this->namecheap = new ScriptedDomainLister('namecheap');
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::ADMIN, 'active', StaffRole::SuperAdmin);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $trail = AuditFixtures::trail($this->audit);
        $this->admin = new ExistingDomainsAdmin(new StaffAuthorizer($directory, $trail), $this->store, new MysqlDomainAssignmentStore($connection, $repository, Resolve::get($container, TransactionManager::class)), new ScriptedRateLimiter(), $trail, $this->clock, true, new MysqlSharedEmailStore($connection, $repository), new MysqlRenewalGuardStore($connection, $repository));
    }

    /** @param array<string, int> $open */
    private function sync(array $open = []): ExistingDomainSync
    {
        return new ExistingDomainSync($this->store, [$this->dna, $this->namecheap], new RecordingCircuit($open), AuditFixtures::trail($this->audit), $this->clock, function (int $ms): void {
            $this->sleeps[] = $ms;
        }, 'testing');
    }

    /**
     * @param 'waiting'|'hidden'|'gone' $state
     * @return list<string>
     */
    private function names(string $state = 'waiting'): array
    {
        return array_column($this->store->search($state, null, '', 100), 'name');
    }

    public function testTheListsAndOwnersAreReadALittleAtATimeAndOnlyAMaskIsKept(): void
    {
        $this->dna->domains = array_fill_keys(array_map(static fn (int $n): string => "shop-{$n}.com", range(1, 6)), 'Sade.Obi@gmail.com');
        $this->namecheap->domains = ['cheap.com' => null];
        $sync = $this->sync();
        $runs = [];
        for ($i = 0; $i < 5; $i++) {
            $runs[] = $sync->runOnce();
        }

        self::assertSame([1, 1, 5, 2, 0], $runs);
        self::assertSame(array_fill(0, 5, 1000), $this->sleeps, 'a second between two reads');
        $found = $this->store->search('waiting', null, 'shop-1', 10);
        self::assertSame(['shop-1.com', 's•••@g•••.com', true], [$found[0]['name'], $found[0]['owner_hint'], $found[0]['owner_read']]);
        $cheap = $this->store->search('waiting', 'namecheap', '', 10);
        self::assertSame([null, true], [$cheap[0]['owner_hint'], $cheap[0]['owner_read']]);
        self::assertSame(['waiting' => 7, 'hidden' => 0, 'gone' => 0, 'with_email' => 6, 'already_here' => 0, 'matched' => 0], $this->store->counts());

        // E-09: no address in the rows or the audit.
        $rows = self::pdo()->query('SELECT * FROM registrar_domains');
        self::assertNotFalse($rows);
        self::assertStringNotContainsStringIgnoringCase('sade.obi', json_encode([$rows->fetchAll(), $this->audit->events], JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR));

        // The next day only the lists are read again; the owners are read after a week.
        $this->dna->calls = [];
        $this->clock->advance('+25 hours');
        self::assertSame([1, 1, 0], [$sync->runOnce(), $sync->runOnce(), $sync->runOnce()]);
        self::assertSame(['list'], $this->dna->calls);
    }

    public function testADomainIsGoneOnlyAfterTwoCompleteListsTwelveHoursApart(): void
    {
        $this->dna->domains = ['kept.com' => null, 'sold.com' => null];
        $sync = $this->sync();
        $sync->runOnce();
        $again = function (string $after) use ($sync): void {
            $this->clock->advance($after);
            $this->store->request('domainnameapi', $this->clock->now());
            $sync->runOnce();
        };

        $this->dna->domains = ['kept.com' => null];
        $again('+1 hour');
        $again('+11 hours');
        self::assertSame(['kept.com', 'sold.com'], $this->names(), 'the two lists are not yet 12 hours apart');

        $this->dna->domains = 'registrar_error';
        $again('+2 hours');
        self::assertSame(['kept.com', 'sold.com'], $this->names(), 'E-06: a failed list changes nothing');

        $this->dna->domains = ['kept.com' => null];
        $again('+1 minute');
        self::assertSame([['kept.com'], ['sold.com']], [$this->names(), $this->names('gone')]);

        $this->dna->domains = ['kept.com' => null, 'sold.com' => null];
        $again('+1 hour');
        self::assertSame(['kept.com', 'sold.com'], $this->names(), 'back again');
    }

    public function testAFailureIsKeptRetriedAfterAnHourAndAuditedOnce(): void
    {
        $this->dna->domains = 'registrar_unauthorised';
        $sync = $this->sync(['namecheap' => 60]);
        self::assertSame([1, 0], [$sync->runOnce(), $sync->runOnce()], 'E-10: an open breaker leaves Namecheap alone');
        self::assertSame([], $this->namecheap->calls);
        $this->clock->advance('+61 minutes');
        $sync->runOnce();

        self::assertSame(['list', 'list'], $this->dna->calls);
        self::assertSame('registrar_unauthorised', $this->store->sync('domainnameapi')->lastCode);
        self::assertSame([AuditEventType::EXISTING_DOMAINS_SYNCED], $this->audit->types());
        $this->dna->domains = [];
        $this->clock->advance('+61 minutes');
        $sync->runOnce();
        self::assertNull($this->store->sync('domainnameapi')->lastCode);
    }

    public function testARateLimitedOwnerReadRestsTheRegistrarAndABadDomainOnlyItself(): void
    {
        $this->dna->domains = ['a-one.com' => 'a@example.com', 'b-two.com' => 'b@example.com'];
        $this->dna->ownerFailures = ['a-one.com' => 'rate_limited', 'b-two.com' => 'rate_limited'];
        $sync = $this->sync(['namecheap' => 60]);
        $sync->runOnce();
        self::assertSame([1, 0], [$sync->runOnce(), $sync->runOnce()]);
        $this->clock->advance('+11 minutes');
        $this->dna->ownerFailures = [($this->dna->calls[1]) => 'registrar_error'];
        self::assertSame([1, 1, 0], [$sync->runOnce(), $sync->runOnce(), $sync->runOnce()]);
        self::assertSame(1, $this->store->counts()['with_email']);
    }

    public function testADomainACustomerHasHereIsNotListedUntilItLeft(): void
    {
        $this->dna->domains = ['mine.com' => null, 'free.com' => null];
        $this->sync()->runOnce();
        $this->customerDomain('mine.com', 'domainnameapi');
        self::assertSame(['free.com'], $this->names());
        self::assertSame([1, 1], [$this->store->counts()['waiting'], $this->store->counts()['already_here']]);
        self::assertSame(['free.com'], array_column($this->store->ownersDue(['domainnameapi'], $this->clock->now(), 10), 'name'));

        self::pdo()->exec("INSERT INTO domain_transfers_out (domain_id, account_id, checked_at, left_at) SELECT id, account_id, NOW(6), NOW(6) FROM domains");
        self::assertSame(['free.com', 'mine.com'], $this->names());
    }

    public function testStaffAskForASyncOnceEveryTenMinutes(): void
    {
        $client = AuditFixtures::client();
        $this->admin->sync(self::ADMIN, $client, ['registrar' => 'namecheap']);
        $this->admin->sync(self::ADMIN, $client, ['registrar' => null]);
        self::assertNotNull($this->store->sync('domainnameapi')->requestedAt);
        self::assertSame(array_fill(0, 3, AuditEventType::EXISTING_DOMAINS_SYNC_REQUESTED), $this->audit->types(), 'the second asks only for the two not asked yet');

        $reasons = [];
        foreach ([['registrar' => null], ['registrar' => 'dynadot'], ['registrar' => 'evil'], []] as $input) {
            try {
                $this->admin->sync(self::ADMIN, $client, $input);
            } catch (ExistingDomainRefused $e) {
                $reasons[] = [$e->reason, $e->retryAfter];
            }
        }
        self::assertSame([['too_many_attempts', 600], ['invalid', 0], ['invalid', 0], ['invalid', 0]], $reasons);
    }

    public function testARequestMakesOwnersDueAndOneLeftDuringASyncStays(): void
    {
        $this->dna->domains = ['shop.com' => 'a@example.com'];
        $sync = $this->sync(['namecheap' => 60]);
        $sync->runOnce();
        $sync->runOnce();
        $this->clock->advance('+1 hour');
        $this->store->request('domainnameapi', $this->clock->now());
        $before = $this->store->sync('domainnameapi');
        $this->clock->advance('+1 second');
        $this->store->request('domainnameapi', $this->clock->now());
        $this->store->saveList($before, $this->dna->listDomains(), $this->clock->now(), $this->clock->now());
        self::assertNotNull($this->store->sync('domainnameapi')->requestedAt, 'the later request is still to be answered');
        self::assertCount(1, $this->store->ownersDue(['domainnameapi'], $this->clock->now(), 10));
    }

    public function testHidingAndShowing(): void
    {
        $this->dna->domains = ['paxofi-own.com' => null, 'customer.com' => null];
        $this->sync()->runOnce();
        $client = AuditFixtures::client();
        $id = $this->store->search('waiting', null, 'paxofi', 10)[0]['id'];
        $this->audit->events = [];

        $this->admin->hide(self::ADMIN, $client, ['id' => $id, 'hidden' => true]);
        self::assertSame([['customer.com'], ['paxofi-own.com']], [$this->names(), $this->names('hidden')]);
        $reasons = [];
        foreach ([['id' => $id, 'hidden' => true], ['id' => str_repeat('f', 32), 'hidden' => true], ['id' => 'x', 'hidden' => true], ['id' => $id]] as $input) {
            try {
                $this->admin->hide(self::ADMIN, $client, $input);
            } catch (ExistingDomainRefused $e) {
                $reasons[] = $e->reason;
            }
        }
        self::assertSame(['not_found', 'not_found', 'invalid', 'invalid'], $reasons);
        $this->admin->hide(self::ADMIN, $client, ['id' => $id, 'hidden' => false]);
        self::assertCount(2, $this->names());
        self::assertSame([AuditEventType::EXISTING_DOMAIN_HIDDEN, AuditEventType::EXISTING_DOMAIN_SHOWN], $this->audit->types());
    }

    public function testSupportMayLookButNotChange(): void
    {
        $client = AuditFixtures::client();
        $overview = $this->admin->overview(self::SUPPORT, $client, ['state' => ['x'], 'search' => '%_']);
        self::assertSame([false, []], [$overview['can_manage'], $overview['domains']]);
        $denied = 0;
        foreach ([fn () => $this->admin->sync(self::SUPPORT, $client, ['registrar' => null]), fn () => $this->admin->hide(self::SUPPORT, $client, [])] as $change) {
            try {
                $change();
            } catch (StaffPermissionDenied) {
                $denied++;
            }
        }
        self::assertSame(2, $denied);
    }

    public function testTheSimulatedListWorksOnATestSite(): void
    {
        $sync = new ExistingDomainSync($this->store, [new SimulatedDomainList('namecheap', $this->clock, 'staging')], new RecordingCircuit(), AuditFixtures::trail($this->audit), $this->clock, static function (int $ms): void {
        }, 'staging');
        while ($sync->runOnce() > 0) {
        }
        self::assertSame([6, 5], [$this->store->counts()['waiting'], $this->store->counts()['with_email']]);
    }

    public function testRealListsRunOnlyInProductionAndSimulatedOnesNeverThere(): void
    {
        $refused = 0;
        foreach ([[false, 'staging'], [true, 'production']] as [$simulated, $appEnv]) {
            try {
                new ExistingDomainSync($this->store, [new ScriptedDomainLister('namecheap', $simulated)], new RecordingCircuit(), AuditFixtures::trail(), $this->clock, static function (int $ms): void {
                }, $appEnv);
            } catch (\LogicException) {
                $refused++;
            }
        }
        self::assertSame(2, $refused, 'E-09');
    }

    private function customerDomain(string $name, string $registrar): void
    {
        $pdo = self::pdo();
        $pdo->exec("INSERT INTO accounts (id, type, name) VALUES (REPEAT('1', 32), 'personal', 'T')");
        $pdo->exec("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (REPEAT('2', 32), 'ada@example.ng', REPEAT('8', 64), 'Ada Obi', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))");
        $pdo->exec("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
            VALUES (REPEAT('3', 32), 'PXO-2026-000001', REPEAT('1', 32), REPEAT('2', 32), 'fulfilled', 'NGN', 200, 0, 200, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', 'key-0000000000000001', REPEAT('h', 64), NOW(6), NOW(6), NOW(6))");
        $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
            VALUES (REPEAT('3', 32), 1, 'domain_register', ?, 1, 100, 0, 100, 100, ?, 50, 'USD', REPEAT('f', 32))")->execute([$name, $registrar]);
        $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
            VALUES (REPEAT('4', 32), REPEAT('1', 32), REPEAT('3', 32), 1, ?, ?, NULL, 0, '2025-12-01 10:00:00', '2027-12-01 10:00:00')")->execute([$name, $registrar]);
    }
}
