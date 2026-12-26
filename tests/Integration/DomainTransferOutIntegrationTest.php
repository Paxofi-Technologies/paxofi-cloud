<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\TransferOut\DomainLockState;
use PaxofiCloud\Application\Domains\TransferOut\LockRequest;
use PaxofiCloud\Application\Domains\TransferOut\LockRequestResult;
use PaxofiCloud\Application\Domains\TransferOut\NewLockRequest;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutStatus;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainExpiryReminderStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainLocks;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainTransfersIn;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningAlertStore;
use PDOException;

/**
 * Migration 0061 and MysqlDomainLocks on MySQL 8.4: lock requests, the
 * transfer-out watch and a domain that has left us (THREAT-MODEL-PROVISIONING.md
 * PV-275 to PV-282; PV-T137).
 */
final class DomainTransferOutIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd4000000000000000000000000000001';
    private const string BOB = 'd4000000000000000000000000000002';
    private const string OWNER = 'e4000000000000000000000000000001';
    private const string ORDER = 'c4000000000000000000000000000001';
    private const string DOMAIN = 'f4000000000000000000000000000001';
    private const array AVAILABLE = ['go54:simulated'];

    private MysqlDomainLocks $locks;
    private MysqlDomainPrivacyStore $domains;
    private MysqlDomainExpiryReminderStore $reminders;
    private MysqlDomainTransfersIn $transfersIn;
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
        $this->locks = new MysqlDomainLocks($connection, $repository, $transactions, $this->domains);
        $this->reminders = new MysqlDomainExpiryReminderStore($connection, $repository, $transactions);
        $this->transfersIn = new MysqlDomainTransfersIn($connection, $repository, $transactions);
        $this->now = new \DateTimeImmutable('2026-12-19 09:00:00 UTC');

        $pdo = self::pdo();
        foreach ([self::ALICE, self::BOB] as $account) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'T')")->execute([$account]);
        }
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'owner@example.test', REPEAT('6', 64), 'Ada Owner', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))")->execute([self::OWNER]);
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([self::ALICE, self::OWNER]);
        $pdo->prepare("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
            VALUES (?, 'PXO-2026-000950', ?, ?, 'fulfilled', 'NGN', 100, 0, 100, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', 'key-0000000000000950', REPEAT('h', 64), NOW(6), NOW(6), NOW(6))")
            ->execute([self::ORDER, self::ALICE, self::OWNER]);
        $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id, whois_privacy)
            VALUES (?, 1, 'domain_register', 'leaving-test.com.ng', 1, 100, 0, 100, 100, 'go54', 50, 'NGN', REPEAT('f', 32), 'private')")->execute([self::ORDER]);
        $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
            VALUES (?, ?, ?, 1, 'leaving-test.com.ng', 'go54', 'SIM-1', 1, '2026-06-01 10:00:00', '2026-12-25 10:00:00')")
            ->execute([self::DOMAIN, self::ALICE, self::ORDER]);
    }

    private function add(string $kind, ?string $actor = self::OWNER, string $account = self::ALICE): LockRequestResult
    {
        return $this->locks->add(new NewLockRequest(self::DOMAIN, $account, $kind, $actor, $this->now), self::AVAILABLE, 5, 86400);
    }

    private function runAll(): void
    {
        while (($claimed = $this->locks->claim($this->now, 600)) !== null) {
            self::assertTrue($this->locks->finish($claimed, JobState::Succeeded, null, null, $this->now));
        }
    }

    private static function column(string $sql): mixed
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    public function testANewDomainIsLockedByTheWorkerThenUnlockedByTheCustomer(): void
    {
        self::assertCount(1, $this->locks->neverLocked(self::AVAILABLE, 10));
        self::assertSame([], $this->locks->neverLocked(['domainnameapi:real'], 10), 'PV-280: only registrars with a lock call');
        self::assertTrue($this->locks->queueLock(self::DOMAIN, self::ALICE, $this->now));
        self::assertFalse($this->locks->queueLock(self::DOMAIN, self::ALICE, $this->now), 'one open lock at a time');
        self::assertSame([], $this->locks->neverLocked(self::AVAILABLE, 10));
        $this->runAll();
        self::assertSame(DomainLockState::LOCKED, $this->locks->state(self::ALICE, self::DOMAIN, $this->now)?->lock);

        self::assertSame(LockRequestResult::UNCHANGED, $this->add(LockRequest::LOCK)->result);
        $this->now = $this->now->modify('+1 minute');
        self::assertSame(LockRequestResult::NOT_FOUND, $this->add(LockRequest::UNLOCK, self::OWNER, self::BOB)->result);
        self::assertSame(LockRequestResult::UNAVAILABLE, $this->locks->add(new NewLockRequest(self::DOMAIN, self::ALICE, LockRequest::UNLOCK, self::OWNER, $this->now), [], 5, 86400)->result);
        self::assertSame(LockRequestResult::ADDED, $this->add(LockRequest::UNLOCK)->result);
        self::assertSame(LockRequestResult::PENDING, $this->add(LockRequest::LOCK)->result);
        self::assertSame(LockRequestResult::ADDED, $this->add(LockRequest::AUTH_CODE)->result, 'a code request is its own family');

        $claimed = [];
        while (($c = $this->locks->claim($this->now, 600)) !== null) {
            $claimed[] = $c;
            $this->locks->finish($c, JobState::Succeeded, null, null, $this->now);
        }
        $code = array_values(array_filter($claimed, static fn ($c): bool => $c->kind === LockRequest::AUTH_CODE))[0] ?? null;
        self::assertSame(['owner@example.test', 'Ada Owner'], [$code?->ownerEmail, $code?->ownerName], 'PV-278: the verified owner');
        $state = $this->locks->state(self::ALICE, self::DOMAIN, $this->now);
        self::assertSame([DomainLockState::UNLOCKED, null, false, 1], [$state?->lock, $state?->openLockKind, $state?->codeOpen, $state?->codeRequestsToday]);
    }

    /** PV-305, PV-306, PV-308: what the daily sync's last read changes for the customer, transfer out and staff. */
    public function testTheDomainListShowsTheLockAndAnyChangeThatIsWaiting(): void
    {
        $seen = [$this->listedLock()];
        $this->locks->queueLock(self::DOMAIN, self::ALICE, $this->now);
        $seen[] = $this->listedLock();
        $this->runAll();
        $seen[] = $this->listedLock();
        $this->now = $this->now->modify('+1 minute');
        $this->add(LockRequest::UNLOCK);
        $seen[] = $this->listedLock();
        $this->runAll();
        $seen[] = $this->listedLock();
        $this->now = $this->now->modify('+1 minute');
        $this->add(LockRequest::AUTH_CODE);
        $seen[] = $this->listedLock();

        self::assertSame([
            ['state' => 'unknown', 'pending' => null],
            ['state' => 'unknown', 'pending' => 'lock'],
            ['state' => 'locked', 'pending' => null],
            ['state' => 'locked', 'pending' => 'unlock'],
            ['state' => 'unlocked', 'pending' => null],
            ['state' => 'unlocked', 'pending' => null],
        ], $seen, 'PV-386: a waiting change never shows as done, and a code request is not a lock');
    }

    /** @return array{state: string, pending: ?string} */
    private function listedLock(): array
    {
        $domain = $this->domains->find(self::ALICE, self::DOMAIN);
        self::assertNotNull($domain);

        return $domain->toArray()['transfer_lock'];
    }

    public function testTheLastRegistryReadReachesTheDomainTransferOutAndTheSummary(): void
    {
        $read = self::pdo()->prepare("INSERT INTO domain_registry_reads (domain_id, read_at, code, registry_expiry) VALUES (?, UTC_TIMESTAMP(6) - INTERVAL 1 HOUR, 'found', '2026-12-20')");
        $read->execute([self::DOMAIN]);
        $domain = $this->domains->find(self::ALICE, self::DOMAIN);
        self::assertSame(['2026-12-20', '2026-12-20 10:00:00', false], [$domain?->registryExpiry?->format('Y-m-d'), $domain?->windowExpiry()->format('Y-m-d H:i:s'), $domain?->goneAtRegistrar]);

        self::pdo()->exec("UPDATE domain_registry_reads SET read_at = UTC_TIMESTAMP(6) - INTERVAL 4 DAY WHERE domain_id = '" . self::DOMAIN . "'");
        self::assertNull($this->domains->find(self::ALICE, self::DOMAIN)?->registryExpiry, 'a read older than 72 hours is not used');

        self::pdo()->exec("UPDATE domain_registry_reads SET code = 'not_at_registrar', gone_at = UTC_TIMESTAMP(6) WHERE domain_id = '" . self::DOMAIN . "'");
        self::assertTrue($this->domains->find(self::ALICE, self::DOMAIN)?->goneAtRegistrar);
        self::assertSame(LockRequestResult::CONTACT_SUPPORT, $this->add(LockRequest::UNLOCK)->result);
        self::assertSame(LockRequestResult::CONTACT_SUPPORT, $this->add(LockRequest::AUTH_CODE)->result);
        self::assertSame(LockRequestResult::ADDED, $this->add(LockRequest::LOCK)->result, 'locking only protects');

        $alerts = new MysqlProvisioningAlertStore(Resolve::get(AppFactory::create(self::basePath())->container(), Repository::class));
        self::assertSame(0, $alerts->waitingJobs()->unread);
        self::pdo()->exec("UPDATE domain_registry_reads SET code = 'registrar_error', gone_at = NULL, unknown_since = UTC_TIMESTAMP(6) - INTERVAL 2 DAY WHERE domain_id = '" . self::DOMAIN . "'");
        self::assertSame(0, $alerts->waitingJobs()->unread, 'two days unknown is not yet reported');
        self::pdo()->exec("UPDATE domain_registry_reads SET unknown_since = UTC_TIMESTAMP(6) - INTERVAL 3 DAY - INTERVAL 1 MINUTE WHERE domain_id = '" . self::DOMAIN . "'");
        self::assertSame(1, $alerts->waitingJobs()->unread, 'PV-308');
    }

    public function testTheCodeLimitCountsPeopleNotTheWorker(): void
    {
        $this->locks->queueLock(self::DOMAIN, self::ALICE, $this->now);
        $this->runAll();
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(LockRequestResult::ADDED, $this->locks->add(new NewLockRequest(self::DOMAIN, self::ALICE, LockRequest::AUTH_CODE, self::OWNER, $this->now), self::AVAILABLE, 3, 86400)->result);
            $this->runAll();
        }
        $refused = $this->locks->add(new NewLockRequest(self::DOMAIN, self::ALICE, LockRequest::AUTH_CODE, self::OWNER, $this->now), self::AVAILABLE, 3, 86400);
        self::assertSame(LockRequestResult::TOO_MANY, $refused->result);
        self::assertSame(86400, $refused->retryAfter);
    }

    public function testAWatchedTransferOutStartsAndTheDomainLeaves(): void
    {
        $this->add(LockRequest::UNLOCK);
        $this->runAll();
        $due = $this->locks->unlockedDue($this->now->modify('+1 second'), 10);
        self::assertCount(1, $due);
        self::assertSame('owner@example.test', $due[0]->ownerEmail);

        self::assertTrue($this->locks->checked(self::DOMAIN, self::ALICE, TransferOutStatus::PENDING, $this->now));
        self::assertFalse($this->locks->checked(self::DOMAIN, self::ALICE, TransferOutStatus::PENDING, $this->now), 'the start is recorded once');
        self::assertSame([], $this->locks->unlockedDue($this->now, 10), 'checked just now');
        self::assertNotNull($this->locks->state(self::ALICE, self::DOMAIN, $this->now)?->transferStartedAt);
        self::assertNotEmpty($this->reminders->due($this->now, 10), 'still ours while pending');

        self::assertTrue($this->locks->checked(self::DOMAIN, self::ALICE, TransferOutStatus::GONE, $this->now));
        // PV-282: gone from the customer's domains and actions, from reminders, and free to be transferred in again.
        self::assertNull($this->locks->state(self::ALICE, self::DOMAIN, $this->now));
        self::assertNull($this->domains->find(self::ALICE, self::DOMAIN));
        self::assertSame([], $this->domains->forAccount(self::ALICE, 10, 0));
        self::assertNotNull($this->domains->find(null, self::DOMAIN), 'staff still see it');
        self::assertSame([], $this->reminders->due($this->now, 10));
        self::assertNull($this->transfersIn->holder('leaving-test.com.ng'));
        self::assertSame(LockRequestResult::NOT_FOUND, $this->add(LockRequest::LOCK)->result);
    }

    public function testACancelledTransferOutIsCleared(): void
    {
        $this->add(LockRequest::UNLOCK);
        $this->runAll();
        $this->locks->checked(self::DOMAIN, self::ALICE, TransferOutStatus::PENDING, $this->now);
        self::assertTrue($this->locks->checked(self::DOMAIN, self::ALICE, TransferOutStatus::NONE, $this->now));
        self::assertNull(self::column("SELECT started_at FROM domain_transfers_out WHERE domain_id = '" . self::DOMAIN . "'"));
    }

    public function testTheSchemaRefusesAnUnknownKindAndAPersonlessUnlock(): void
    {
        foreach ([['transfer', self::OWNER], ['unlock', null]] as [$kind, $actor]) {
            try {
                self::pdo()->prepare("INSERT INTO domain_lock_requests (id, domain_id, account_id, kind, actor_id, requested_at, state, next_attempt_at, state_changed_at)
                    VALUES (REPEAT('9', 32), ?, ?, ?, ?, NOW(6), 'queued', NOW(6), NOW(6))")->execute([self::DOMAIN, self::ALICE, $kind, $actor]);
                self::fail("accepted {$kind}");
            } catch (PDOException $e) {
                self::assertSame(3819, $e->errorInfo[1] ?? null, $e->getMessage());
            }
        }
    }
}
