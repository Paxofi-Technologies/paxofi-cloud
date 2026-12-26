<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainRefused;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainSync;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomain;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainList;
use PaxofiCloud\Application\Domains\Existing\RenewalGuard;
use PaxofiCloud\Application\Domains\Existing\RenewalGuardAdmin;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAssignmentStore;
use PaxofiCloud\Infrastructure\Domains\MysqlExistingDomainStore;
use PaxofiCloud\Infrastructure\Domains\MysqlRenewalGuardStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingCircuit;
use PaxofiCloud\Tests\Support\ScriptedDomainLister;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PaxofiCloud\Tests\Support\ScriptedRenewalSetting;

/** The renewal guard on MySQL (migration 0080; THREAT-MODEL-EXISTING-DOMAINS.md ED-23 to ED-30, E-12 to E-15). */
final class RenewalGuardIntegrationTest extends IntegrationTestCase
{
    private const string OPERATOR = 'a0000000000000000000000000000000';
    private const string SUPPORT = 'e0000000000000000000000000000000';
    private const string ACCOUNT = 'c0000000000000000000000000000001';
    private const string OWNER = 'd0000000000000000000000000000001';
    private const string CODE = '123456';

    private MysqlExistingDomainStore $entries;
    private MysqlDomainAssignmentStore $assignments;
    private MysqlRenewalGuardStore $store;
    private MutableClock $clock;
    private InMemoryAuditLog $audit;
    private ScriptedRenewalSetting $setting;
    private RenewalGuardAdmin $admin;
    /** @var list<string> */
    private array $told = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        $transactions = Resolve::get($container, TransactionManager::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->entries = new MysqlExistingDomainStore($connection, $repository, $transactions);
        $this->assignments = new MysqlDomainAssignmentStore($connection, $repository, $transactions);
        $this->store = new MysqlRenewalGuardStore($connection, $repository);
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-26 12:00:00 UTC'));
        $this->audit = new InMemoryAuditLog();
        $this->setting = new ScriptedRenewalSetting('domainnameapi');
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::OPERATOR, 'active', StaffRole::ProvisioningOperator);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $trail = AuditFixtures::trail($this->audit);
        $this->admin = new RenewalGuardAdmin(new StaffAuthorizer($directory, $trail), $this->store, new ScriptedRateLimiter(), static fn (string $staff, string $code): bool => $code === self::CODE, $trail, $this->clock);
        $pdo = self::pdo();
        $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'Ada')")->execute([self::ACCOUNT]);
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'ada@example.ng', REPEAT('8', 64), 'Ada Obi', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))")->execute([self::OWNER]);
    }

    private function guard(?RecordingCircuit $circuit = null): RenewalGuard
    {
        return new RenewalGuard($this->store, [$this->setting], $circuit ?? new RecordingCircuit(), static fn (): bool => false, function (array $unpaid): void {
            $this->told[] = $unpaid['name'];
        }, AuditFixtures::trail($this->audit), $this->clock, 'testing');
    }

    /** @param array<string, array{?bool, string}> $domains name => [renews itself, expiry] */
    private function listed(array $domains, string $registrar = 'domainnameapi'): void
    {
        $list = [];
        foreach ($domains as $name => [$renews, $expires]) {
            $list[] = new RegistrarDomain($name, true, null, new \DateTimeImmutable($expires . ' UTC'), $renews);
        }
        $lister = new ScriptedDomainLister($registrar);
        $lister->list = new RegistrarDomainList($list);
        $this->entries->request($registrar, $this->clock->now());
        (new ExistingDomainSync($this->entries, [$lister], new RecordingCircuit(), AuditFixtures::trail($this->audit), $this->clock, static function (int $ms): void {
        }, 'testing'))->runOnce();
    }

    /** @return string the entry in the list */
    private function entry(string $name): string
    {
        $found = self::pdo()->prepare('SELECT id FROM registrar_domains WHERE name = ?');
        $found->execute([$name]);
        $id = $found->fetchColumn();
        self::assertIsString($id);

        return $id;
    }

    private function withCustomer(string $name, string $expires, string $id = 'f0000000000000000000000000000001'): string
    {
        self::pdo()->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, source, registered_at, expires_at)
            VALUES (?, ?, NULL, NULL, ?, 'domainnameapi', NULL, 1, 'existing', '2025-01-01', ?)")->execute([$id, self::ACCOUNT, $name, $expires]);

        return $id;
    }

    private function renewalOrder(string $domainId, string $status): string
    {
        $order = bin2hex(random_bytes(16));
        $pdo = self::pdo();
        $pdo->prepare("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
            VALUES (?, 'PXO-2026-000001', ?, ?, ?, 'NGN', 100, 0, 100, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', 'key-0000000000000001', REPEAT('h', 64), NOW(6), NOW(6), NOW(6))")
            ->execute([$order, self::ACCOUNT, self::OWNER, $status]);
        $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id, renews_domain_id)
            VALUES (?, 1, 'domain_renew', 'shop.com', 1, 100, 0, 100, 100, 'domainnameapi', 50, 'USD', REPEAT('f', 32), ?)")->execute([$order, $domainId]);

        return $order;
    }

    /** @return list<string> */
    private function unpaid(): array
    {
        return array_column($this->store->unpaid(10), 'name');
    }

    public function testOnlyCustomersDomainsAreTurnedOffByThemselves(): void
    {
        // E-12, ED-25, ED-26.
        $this->listed(['shop.com' => [true, '2027-05-01'], 'nobody.com' => [true, '2027-01-01'], 'off.com' => [false, '2027-05-01']]);
        $this->withCustomer('shop.com', '2027-05-01');
        $this->withCustomer('off.com', '2027-05-01', 'f0000000000000000000000000000002');
        $guard = $this->guard();

        $runs = [$guard->runOnce(), $guard->runOnce()];

        self::assertSame([1, 0], $runs);
        self::assertSame(['shop.com'], $this->setting->asked);
        self::assertSame([['nobody.com', false]], array_map(static fn (array $r): array => [$r['name'], $r['with_customer']], $this->store->renewing(10)));
        self::assertSame(['on' => 1, 'off' => 2, 'unknown' => 0, 'checked_at' => null], $this->store->summary()['domainnameapi']);
        $done = array_values(array_filter($this->audit->events, static fn (AuditEvent $e): bool => $e->type === AuditEventType::REGISTRAR_RENEWAL_TURNED_OFF));
        self::assertCount(1, $done);
        self::assertSame(['customer', $this->entry('shop.com')], [$done[0]->details['why'] ?? null, $done[0]->details['entry'] ?? null]);
    }

    public function testTurnedOnAgainIsTurnedOffAgainAndRecorded(): void
    {
        // E-13, ED-30.
        $this->listed(['shop.com' => [true, '2027-05-01']]);
        $this->withCustomer('shop.com', '2027-05-01');
        $guard = $this->guard();
        $guard->runOnce();
        $this->clock->advance('+1 day');
        $this->listed(['shop.com' => [true, '2027-05-01']]);
        $guard->runOnce();
        $this->clock->advance('+1 day');
        $this->listed(['shop.com' => [null, '2027-05-01']]);

        self::assertSame(['shop.com', 'shop.com'], $this->setting->asked);
        $changes = array_values(array_filter($this->audit->events, static fn (AuditEvent $e): bool => $e->type === AuditEventType::REGISTRAR_RENEWAL_CHANGED));
        self::assertSame(['on', 'on', 'unknown'], array_map(static fn (AuditEvent $e): mixed => $e->details['state'] ?? null, $changes));
        self::assertSame(1, $this->store->summary()['domainnameapi']['unknown'], 'ED-24: never taken as off');
    }

    public function testAnAnswerThatItIsStillOnIsTriedAgainLater(): void
    {
        $this->listed(['shop.com' => [true, '2027-05-01']]);
        $this->withCustomer('shop.com', '2027-05-01');
        $guard = $this->guard();
        $this->setting->answers = [false, 'registrar_error', true];
        $runs = [$guard->runOnce(), $guard->runOnce()];
        self::assertSame('still_on', $this->store->renewing(10)[0]['code']);
        $this->clock->advance('+6 hours');
        $guard->runOnce();
        self::assertSame('registrar_error', $this->store->renewing(10)[0]['code']);
        $this->clock->advance('+6 hours');
        $guard->runOnce();

        self::assertSame([1, 0], $runs);
        self::assertSame([], $this->store->renewing(10));
    }

    public function testNothingIsAskedOfARegistrarThatIsDown(): void
    {
        $this->listed(['shop.com' => [true, '2027-05-01']]);
        $this->withCustomer('shop.com', '2027-05-01');

        self::assertSame(0, $this->guard(new RecordingCircuit(['domainnameapi' => 60]))->runOnce());
        self::assertSame([], $this->setting->asked);
    }

    public function testStaffTurnOffADomainWithoutACustomer(): void
    {
        $this->listed(['nobody.com' => [true, '2027-01-01'], 'off.com' => [false, '2027-01-01']]);
        $client = AuditFixtures::client();
        $id = $this->entry('nobody.com');
        $refused = [];
        foreach ([['id' => $id, 'code' => '000000'], ['id' => $this->entry('off.com'), 'code' => self::CODE], ['id' => $id], ['id' => 'x', 'code' => self::CODE]] as $input) {
            try {
                $this->admin->turnOff(self::OPERATOR, $client, $input);
                $refused[] = 'done';
            } catch (ExistingDomainRefused $e) {
                $refused[] = $e->reason;
            }
        }
        self::assertSame(['step_up_failed', 'not_found', 'invalid', 'invalid'], $refused);
        self::assertSame(0, $this->guard()->runOnce());

        $this->admin->turnOff(self::OPERATOR, $client, ['id' => $id, 'code' => self::CODE]);
        self::assertTrue($this->store->renewing(10)[0]['turning_off']);
        self::assertSame(1, $this->guard()->runOnce());
        self::assertSame(['nobody.com'], $this->setting->asked);
        self::assertSame([], $this->store->renewing(10));

        $this->expectException(StaffPermissionDenied::class);
        $this->admin->turnOff(self::SUPPORT, $client, ['id' => $id, 'code' => self::CODE]);
    }

    public function testARenewalNobodyPaidForIsToldOnceAndListed(): void
    {
        // ED-27.
        $this->listed(['shop.com' => [false, '2027-01-02'], 'nobody.com' => [null, '2027-01-02'], 'week.com' => [null, '2027-01-02']]);
        $this->withCustomer('shop.com', '2027-01-02');
        $this->clock->advance('+1 day');
        $this->listed(['shop.com' => [false, '2028-01-02'], 'nobody.com' => [null, '2028-01-02'], 'week.com' => [null, '2027-01-09']]);
        $guard = $this->guard();
        $guard->runOnce();
        self::assertSame([], $this->told, 'a paid renewal has a day to arrive');

        $this->clock->advance('+1 day');
        $guard->runOnce();
        $this->clock->advance('+1 day');
        $this->listed(['shop.com' => [false, '2028-01-02'], 'nobody.com' => [null, '2028-01-02'], 'week.com' => [null, '2027-01-09']]);
        $guard->runOnce();

        sort($this->told);
        self::assertSame(['nobody.com', 'shop.com'], $this->told);
        $unpaid = $this->store->unpaid(10);
        self::assertSame(['nobody.com', 'shop.com'], $this->unpaid());
        self::assertSame(['2027-01-02', '2028-01-02', true], [$unpaid[1]['expires_before']->format('Y-m-d'), $unpaid[1]['expires_at']->format('Y-m-d'), $unpaid[1]['with_customer']]);

        $client = AuditFixtures::client();
        $this->admin->close(self::OPERATOR, $client, ['id' => $unpaid[1]['id']]);
        self::assertSame(['nobody.com'], $this->unpaid());
        $this->expectExceptionObject(new ExistingDomainRefused(ExistingDomainRefused::NOT_FOUND));
        $this->admin->close(self::OPERATOR, $client, ['id' => $unpaid[1]['id']]);
    }

    public function testAPaidRenewalIsNeverReported(): void
    {
        // E-14: still running, then finished late.
        $this->listed(['shop.com' => [false, '2027-01-02']]);
        $domain = $this->withCustomer('shop.com', '2027-01-02');
        $order = $this->renewalOrder($domain, 'fulfilling');
        $quiet = [];
        $this->clock->advance('+1 day');
        $this->listed(['shop.com' => [false, '2028-01-02']]);
        $guard = $this->guard();
        $this->clock->advance('+3 days');
        $guard->runOnce();
        $quiet[] = [$this->told, $this->unpaid()];

        self::pdo()->prepare("INSERT INTO domain_renewals (id, domain_id, order_id, line_no, years, expires_before, expires_at, simulated, renewed_at)
            VALUES (REPEAT('c', 32), ?, ?, 1, 1, '2027-01-02', '2028-01-02', 1, NOW(6))")->execute([$domain, $order]);
        self::pdo()->prepare("UPDATE orders SET status = 'fulfilled' WHERE id = ?")->execute([$order]);
        $this->clock->advance('+1 day');
        $guard->runOnce();
        $quiet[] = [$this->told, $this->unpaid()];

        self::assertSame([[[], []], [[], []]], $quiet);

        // The registrar renewed once more than was paid for.
        $this->listed(['shop.com' => [false, '2029-01-02']]);
        $this->clock->advance('+1 day');
        $guard->runOnce();
        self::assertSame(['shop.com'], $this->told);
    }

    public function testARenewalSeenByCheckingOneDomainCountsToo(): void
    {
        // ED-28: Dynadot and go54 give no list.
        $this->assignments->saveCheck('go54', 'shop.ng', 'found', new \DateTimeImmutable('2027-01-02 UTC'), $this->clock->now());
        $this->assignments->saveCheck('go54', 'shop.ng', 'found', new \DateTimeImmutable('2028-01-02 UTC'), $this->clock->now());
        $this->clock->advance('+1 day');
        $this->guard()->runOnce();

        self::assertSame(['shop.ng'], $this->unpaid());
    }

    public function testTheCheckByHandIsRecordedAndDueAgainAfterNinetyDays(): void
    {
        // ED-28.
        $due = fn (string $registrar): bool => RenewalGuardAdmin::state($registrar, $this->store->summary()[$registrar] ?? null, $this->clock->now())['check_due'];
        $states = [$due('namecheap'), $due('domainnameapi')];
        $this->admin->checked(self::OPERATOR, AuditFixtures::client(), ['registrar' => 'namecheap']);
        $states[] = $due('namecheap');
        $this->clock->advance('+91 days');
        $states[] = $due('namecheap');
        self::assertSame([true, false, false, true], $states);

        $this->expectExceptionObject(new ExistingDomainRefused(ExistingDomainRefused::INVALID));
        $this->admin->checked(self::OPERATOR, AuditFixtures::client(), ['registrar' => 'domainnameapi']);
    }
}
