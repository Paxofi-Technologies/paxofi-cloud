<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Dns\DnsEdit;
use PaxofiCloud\Application\Domains\Dns\DnsEditResult;
use PaxofiCloud\Application\Domains\Dns\DnsResendResult;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomain;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainStore;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Http\Controllers\Admin\AdminCustomerDnsController;
use PaxofiCloud\Http\Controllers\OutsideDomainsController;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDnsZoneStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Domains\MysqlOutsideDomainStore;
use PaxofiCloud\Infrastructure\Domains\MysqlStaffDnsStore;
use PaxofiCloud\Infrastructure\Domains\MysqlZoneCleanupStore;
use PaxofiCloud\Infrastructure\Email\OutboxSealer;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingSalesStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PDOException;

/** Migration 0098 and MysqlOutsideDomainStore on MySQL 8.4 (THREAT-MODEL-PROVISIONING.md §4.51). */
final class OutsideDomainsIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string BOB = 'd1000000000000000000000000000002';
    private const string IDENTITY = 'e1000000000000000000000000000001';
    private const string ORDER = 'c1000000000000000000000000000001';
    private const string ANN = 'b1000000000000000000000000000001';
    private const string BEN = 'b1000000000000000000000000000002';

    private MysqlOutsideDomainStore $store;
    private MysqlDnsZoneStore $zones;
    private MysqlStaffDnsStore $staff;
    private MysqlZoneCleanupStore $cleanup;
    private MysqlHostingSalesStore $switch;
    private \DateTimeImmutable $now;
    private int $line = 0;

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
        $this->store = new MysqlOutsideDomainStore($connection, $repository, $transactions);
        $this->zones = new MysqlDnsZoneStore($connection, $repository, $transactions, $domains, $this->store);
        $this->staff = new MysqlStaffDnsStore($connection, $repository, $transactions, $domains, $this->store);
        $this->cleanup = new MysqlZoneCleanupStore($connection, $repository);
        $this->switch = new MysqlHostingSalesStore($connection, $repository);
        // Registered domains are held or not by the database's clock.
        $this->now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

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
    }

    private function outside(string $name, string $account = self::ALICE, bool $verified = true): string
    {
        $id = bin2hex(random_bytes(16));
        self::assertSame(OutsideDomainStore::ADDED, $this->store->add(new OutsideDomain($id, $account, $name, false, bin2hex(random_bytes(16)), self::IDENTITY, $this->now), 10));
        if ($verified) {
            self::assertTrue($this->store->verify($id, $this->now));
        }

        return $id;
    }

    /** A domain registered with us; it ended a year ago when `$live` is false. */
    private function registered(string $name, string $account = self::ALICE, bool $live = true): string
    {
        $id = bin2hex(random_bytes(16));
        $no = ++$this->line;
        self::pdo()->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
            VALUES (?, ?, 'domain_register', ?, 1, 100, 0, 100, 100, 'domainnameapi', 50, 'USD', REPEAT('f', 32))")->execute([self::ORDER, $no, $name]);
        self::pdo()->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
            VALUES (?, ?, ?, ?, ?, 'domainnameapi', NULL, 0, NOW(6) - INTERVAL 730 DAY, NOW(6) + INTERVAL ? DAY)")->execute([$id, $account, self::ORDER, $no, $name, $live ? 200 : -365]);

        return $id;
    }

    private function record(string $domain, string $name = 'www', string $account = self::ALICE, string $value = '192.0.2.1'): DnsEditResult
    {
        return $this->zones->apply(DnsEdit::add($domain, $account, self::IDENTITY, DnsRecord::parse(['name' => $name, 'type' => 'A', 'value' => $value], 'shop.com'), $this->now), 500, 120, 3600);
    }

    private static function value(string $sql): string
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);
        $value = $statement->fetchColumn();
        self::assertTrue(is_string($value) || is_int($value));

        return (string) $value;
    }

    public function testTheSwitchStartsOffAndIsNotTheHostingOne(): void
    {
        self::assertSame('off', $this->switch->level(OperatingSwitch::OutsideDns));
        self::pdo()->exec("UPDATE operating_switches SET is_on = 1, order_level = 'on' WHERE switch_key = 'outside_dns'");
        self::assertSame(['on', 'off'], [$this->switch->level(OperatingSwitch::OutsideDns), $this->switch->level()]);
        foreach (["order_level = 'backup'", 'order_level = NULL'] as $set) {
            try {
                self::pdo()->exec("UPDATE operating_switches SET {$set} WHERE switch_key = 'outside_dns'");
                self::fail('accepted: ' . $set);
            } catch (PDOException $e) {
                self::assertSame(3819, $e->errorInfo[1] ?? null);
            }
        }
    }

    public function testAddingIsCountedPerAccountAndRefusedForItsOwnRegisteredDomain(): void
    {
        $this->registered('mine.com');
        $this->registered('ended.com', live: false);
        $new = fn (string $name, string $account = self::ALICE, int $max = 3): string => $this->store->add(new OutsideDomain(bin2hex(random_bytes(16)), $account, $name, false, str_repeat('a', 32), self::IDENTITY, $this->now), $max);
        self::assertSame(OutsideDomainStore::OWN, $new('mine.com'));
        self::assertSame(OutsideDomainStore::ADDED, $new('mine.com', self::BOB), 'said when its proof is read, not here');
        self::assertSame(OutsideDomainStore::ADDED, $new('ended.com'));
        self::assertSame(OutsideDomainStore::EXISTS, $new('ended.com'));
        self::assertSame(OutsideDomainStore::ADDED, $new('b.com'));
        self::assertSame(OutsideDomainStore::ADDED, $new('a.com'));
        self::assertSame(OutsideDomainStore::FULL, $new('c.com'));
        self::assertSame(['a.com', 'b.com', 'ended.com'], array_column($this->store->all(self::ALICE), 'name'));
    }

    public function testProofsAreReadInTheOrderTheyWereAskedAndOneHolderIsVerified(): void
    {
        $first = $this->outside('shop.com', verified: false);
        $second = $this->outside('shop.com', self::BOB, verified: false);
        self::assertSame([], $this->store->proofsDue(5));
        $this->store->requestCheck($second, $this->now);
        $this->store->requestCheck($first, $this->now->modify('+1 second'));
        self::assertSame([$second, $first], array_column($this->store->proofsDue(5), 'id'));
        self::assertCount(1, $this->store->proofsDue(1));

        $this->store->proofRead($second, OutsideDomain::MISSING, $this->now);
        self::assertSame([$first], array_column($this->store->proofsDue(5), 'id'));
        self::assertTrue($this->store->verify($first, $this->now));
        self::assertSame(DnsEditResult::APPLIED, $this->record($first)->result);
        self::assertNull($this->store->named('nothing.com'));
        self::assertSame($first, $this->store->named('shop.com')?->id);

        // The newer proof takes the name; the earlier records and changes end.
        self::assertTrue($this->store->verify($second, $this->now));
        self::assertSame($second, $this->store->named('shop.com')?->id);
        self::assertNull($this->store->find(null, $first));
        self::assertSame([], $this->zones->records($first));
        self::assertNull($this->zones->claim($this->now, 600));
        self::assertSame([$first], array_column($this->store->leftovers(5), 'id'));
        self::assertSame([$first], array_column($this->store->leftovers(5, 'shop.com', false, $second), 'id'));
        self::assertSame([], $this->store->leftovers(5, 'shop.com', true, $second));
        $this->store->zoneGone($first, $this->now);
        self::assertSame([], $this->store->leftovers(5));

        try {
            self::pdo()->prepare("INSERT INTO outside_domains (id, account_id, name, simulated, token, added_by, added_at, verified_at) VALUES (REPEAT('1', 32), ?, 'shop.com', 0, REPEAT('1', 32), ?, NOW(6), NOW(6))")->execute([self::ALICE, self::IDENTITY]);
            self::fail('two verified holders');
        } catch (PDOException $e) {
            self::assertSame(1062, $e->errorInfo[1] ?? null);
        }
    }

    public function testANameRegisteredHereIsNotVerified(): void
    {
        $this->registered('shop.com');
        $id = $this->outside('shop.com', self::BOB, verified: false);
        $this->store->requestCheck($id, $this->now);
        self::assertFalse($this->store->verify($id, $this->now));
        $domain = $this->store->find(self::BOB, $id);
        self::assertSame([OutsideDomain::HELD, null, null, true], [$domain?->lastCode, $domain?->verifiedAt, $domain?->checkRequestedAt, $domain?->registeredHere]);

        // One that ended, or was transferred away, is not held any more.
        $this->registered('old.com', live: false);
        $this->outside('old.com', self::BOB);
        $away = $this->registered('away.com');
        self::pdo()->prepare('INSERT INTO domain_transfers_out (domain_id, account_id, checked_at, started_at, left_at) VALUES (?, ?, NOW(6), NOW(6), NOW(6))')->execute([$away, self::ALICE]);
        $this->outside('away.com');
        self::assertSame([], $this->store->arrivals(5), 'nothing moves to a domain that left');
        self::assertNull($this->store->moveTo($away, $this->now));
    }

    /** PV-405: records and changes of an outside domain go the way every zone's do, inside its own account. */
    public function testRecordsAreKeptSentAndResentLikeAnyOther(): void
    {
        $id = $this->outside('shop.com');
        self::assertSame(DnsEditResult::NOT_FOUND, $this->record($id, account: self::BOB)->result);
        $waiting = $this->outside('unproven.com', verified: false);
        self::assertSame(DnsEditResult::UNAVAILABLE, $this->record($waiting)->result);
        $change = $this->record($id)->changeIds[0];

        $claimed = $this->zones->claim($this->now, 600);
        self::assertNotNull($claimed);
        self::assertSame([$change, $id, self::ALICE, $id, 'shop.com', false], [$claimed->id, $claimed->domainId, $claimed->accountId, $claimed->orderId, $claimed->zone, $claimed->simulated]);
        $lost = $this->zones->reclaimExpired($this->now->modify('+1 hour'), 1);
        self::assertSame([[$change, self::ALICE, $id, true]], array_map(static fn ($c): array => [$c->id, $c->accountId, $c->orderId, $c->needsStaff], $lost));

        self::assertSame(['order_number' => null, 'owner_name' => 'Pat', 'owner_email' => 'p@example.test'], $this->staff->holder($id));
        self::assertSame([DnsResendResult::QUEUED, self::ALICE, $id], (static fn (DnsResendResult $r): array => [$r->result, $r->accountId, $r->domainId])($this->staff->resend($change, $this->now)));
        $again = $this->zones->claim($this->now, 600);
        self::assertNotNull($again);
        self::assertTrue($this->zones->finish($again, JobState::Succeeded, null, null, $this->now));
    }

    public function testNameServerReadingsAndRemoval(): void
    {
        $id = $this->outside('shop.com');
        $this->outside('unproven.com', verified: false);
        self::assertSame([$id], array_column($this->store->nameServersDue($this->now, 5), 'id'));
        $this->store->nameServersRead($id, true, $this->now);
        self::assertSame([], $this->store->nameServersDue($this->now->modify('+2 hours'), 5), 'daily once it uses ours');
        self::assertCount(1, $this->store->nameServersDue($this->now->modify('+25 hours'), 5));
        $this->store->nameServersRead($id, null, $this->now->modify('+1 day'));
        self::assertTrue($this->store->find(null, $id)?->usesOurs, 'no answer keeps the last one');
        $this->store->nameServersRead($id, false, $this->now->modify('+2 days'));
        self::assertCount(1, $this->store->nameServersDue($this->now->modify('+50 hours'), 5), 'hourly in the first week');
        self::assertSame($this->now->modify('+30 days')->format('Y-m-d H:i'), $this->store->named('shop.com')?->removedAfter()?->format('Y-m-d H:i'));
        $this->store->requestCheck($id, $this->now);
        self::assertSame([], $this->store->proofsDue(5), 'a proven domain is not proven again');

        $this->record($id);
        self::assertTrue($this->store->remove($id, 'not_used', $this->now));
        self::assertFalse($this->store->remove($id, 'not_used', $this->now));
        self::assertSame([], $this->zones->records($id));
        self::assertSame('domain_removed', self::value("SELECT last_code FROM dns_changes WHERE domain_id = '{$id}'"));
        $this->outside('shop.com');
    }

    /** PV-411. */
    public function testASuspendedDomainStopsAndItsRecordsComeBack(): void
    {
        $id = $this->outside('shop.com');
        $this->record($id);
        self::assertTrue($this->store->suspend($id, self::ANN, 'Phishing', $this->now));
        self::assertFalse($this->store->suspend($id, self::BEN, 'Again', $this->now));
        self::assertNull($this->zones->claim($this->now, 600));
        self::assertSame(DnsEditResult::UNAVAILABLE, $this->record($id, 'shop')->result);
        self::assertSame([$id], array_column($this->store->leftovers(5), 'id'));
        $this->store->zoneGone($id, $this->now);
        self::assertSame([], $this->store->nameServersDue($this->now, 5));
        $other = $this->outside('shop.com', self::BOB, verified: false);
        self::assertFalse($this->store->verify($other, $this->now), 'nobody else takes a suspended name');

        self::assertFalse($this->store->restore($id, self::ANN, $this->now));
        self::assertTrue($this->store->restore($id, self::BEN, $this->now));
        self::assertSame([], $this->store->leftovers(5));
        self::assertSame(['www', 'shop.com'], (static fn ($c): array => [$c?->name, $c?->zone])($this->zones->claim($this->now, 600)));
    }

    /** PV-410. */
    public function testRecordsMoveToTheSameCustomersRegisteredDomain(): void
    {
        $id = $this->outside('shop.com');
        $this->record($id);
        $this->record($id, value: '192.0.2.2');
        $this->record($id, 'shop');
        $mine = $this->registered('shop.com');
        self::assertTrue($this->store->find(self::ALICE, $id)?->registeredHere);
        self::assertSame(DnsEditResult::UNAVAILABLE, $this->record($id, 'new')->result);

        self::assertSame([$mine], $this->store->arrivals(5));
        self::assertSame($id, $this->store->moveTo($mine, $this->now));
        self::assertNull($this->store->moveTo($mine, $this->now));
        self::assertSame([], $this->store->arrivals(5));
        self::assertCount(3, $this->zones->records($mine));
        self::assertSame([], $this->zones->records($id));
        self::assertSame([], $this->store->leftovers(5), 'the zone is the registered domain\'s now');
        self::assertSame('2', self::value("SELECT COUNT(*) FROM dns_changes WHERE domain_id = '{$mine}' AND state = 'queued'"));

        // Another customer's domain, and one with records already, take nothing over.
        $this->outside('bob.com', self::BOB);
        $alices = $this->registered('bob.com');
        self::assertSame([], $this->store->arrivals(5));
        self::assertNull($this->store->moveTo($alices, $this->now));
        $this->outside('both.com');
        $both = $this->registered('both.com');
        self::pdo()->prepare("INSERT INTO dns_records (id, account_id, domain_id, name, type, ttl, content, created_at, updated_at) VALUES (REPEAT('9', 32), ?, ?, 'www', 'A', 3600, '192.0.2.9', NOW(6), NOW(6))")->execute([self::ALICE, $both]);
        self::assertSame([], $this->store->arrivals(5));
        self::assertNull($this->store->moveTo($both, $this->now));
    }

    /** PV-410 with PV-348 and PV-401: a departed domain's clean-up leaves the zone an outside domain uses. */
    public function testTheCleanUpKnowsTheNameIsInUse(): void
    {
        $this->registered('shop.com', live: false);
        $this->cleanup->recordDepartures($this->now);
        $due = fn (): array => array_map(static fn ($z): array => [$z->nameHeld, $z->nameInUse], $this->cleanup->due($this->now, $this->now->modify('-1 day'), 5));
        self::assertSame([[false, false]], $due());
        $id = $this->outside('shop.com', self::BOB);
        self::assertSame([[true, false]], $due());
        $this->record($id, account: self::BOB);
        $claimed = $this->zones->claim($this->now, 600);
        self::assertNotNull($claimed);
        self::assertTrue($this->zones->finish($claimed, JobState::Succeeded, null, null, $this->now));
        self::assertSame([[true, true]], $due());
    }

    public function testTheControllersAreWired(): void
    {
        putenv('EMAIL_OUTBOX_PUBLIC_KEY=' . OutboxSealer::generateKeyPair()['public']);
        $container = AppFactory::create(self::basePath())->container();
        self::assertInstanceOf(OutsideDomainsController::class, Resolve::get($container, OutsideDomainsController::class));
        self::assertInstanceOf(AdminCustomerDnsController::class, Resolve::get($container, AdminCustomerDnsController::class));
    }
}
