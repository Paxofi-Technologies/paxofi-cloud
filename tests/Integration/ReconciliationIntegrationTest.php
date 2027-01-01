<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Payments\ListedPayment;
use PaxofiCloud\Application\Reconciliation\Comparison;
use PaxofiCloud\Application\Reconciliation\DomainReconciliation;
use PaxofiCloud\Application\Reconciliation\HostingReconciliation;
use PaxofiCloud\Application\Reconciliation\NightlyRun;
use PaxofiCloud\Application\Reconciliation\PaymentReconciliation;
use PaxofiCloud\Application\Reconciliation\ReconciliationAlerts;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Reconciliation\Area;
use PaxofiCloud\Domain\Reconciliation\Difference;
use PaxofiCloud\Domain\Reconciliation\DifferenceKind;
use PaxofiCloud\Domain\Reconciliation\DifferenceState;
use PaxofiCloud\Domain\Reconciliation\Source;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Reconciliation\MysqlOurDomains;
use PaxofiCloud\Infrastructure\Reconciliation\MysqlOurHosting;
use PaxofiCloud\Infrastructure\Reconciliation\MysqlOurPayments;
use PaxofiCloud\Infrastructure\Reconciliation\MysqlReconciliationStore;
use PaxofiCloud\Infrastructure\Reconciliation\SimulatedAccountLister;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedPaymentGateways;

/** The nightly reconciliation on MySQL (migration 0100; THREAT-MODEL-RECONCILIATION.md RC-3 to RC-9, RC-T1, RC-T2, RC-T8). */
final class ReconciliationIntegrationTest extends HostingIntegrationTestCase
{
    private const string REF = 'PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6';

    private Connection $connection;
    private Repository $repository;
    private TransactionManager $transactions;
    private MysqlReconciliationStore $reconciliation;
    private RecordingOutbox $outbox;
    private NightlyRun $night;

    protected function setUp(): void
    {
        parent::setUp();
        $container = AppFactory::create(self::basePath())->container();
        $this->connection = Resolve::get($container, Connection::class);
        $this->repository = Resolve::get($container, Repository::class);
        $this->transactions = Resolve::get($container, TransactionManager::class);
        $this->reconciliation = new MysqlReconciliationStore($this->connection, $this->repository, $this->transactions);
        self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, webauthn_user_handle, status, created_at) VALUES (?, 'staff@example.test', REPEAT('5', 64), 'Bola Staff', REPEAT('s', 32), 'active', NOW(6))")->execute([self::STAFF]);
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::STAFF, 'active', StaffRole::SuperAdmin);
        $directory->profiles[self::STAFF] = ['email' => 'staff@example.test', 'full_name' => 'Bola Staff'];
        $this->outbox = new RecordingOutbox();
        $this->night = new NightlyRun($this->reconciliation, new ReconciliationAlerts($directory, $this->outbox, new RecordingLogger()), AuditFixtures::trail(), $this->clock, new RecordingLogger());
    }

    /** @return list<array{string, string, string, string, bool, string}> */
    private function found(?DifferenceState $state = null): array
    {
        return array_map(static fn (array $row): array => [$row['kind'], $row['subject'], $row['ours'], $row['theirs'], $row['critical'], $row['state']], $this->reconciliation->differences($state, null, 200, 0));
    }

    private function finish(\Closure $step, string $forward): void
    {
        $this->clock->advance($forward);
        for ($i = 0; $i < 10 && $step() > 0; ++$i) {
        }
    }

    public function testAMissedPaymentIsHandedToItsOrdinaryCheckAndNothingElseMoves(): void
    {
        $orderId = $this->paid('simulate-verified-one.com');
        $invoiceId = self::rows("SELECT id FROM invoices WHERE order_id = '{$orderId}'")[0]['id'];
        // The order's own payment; the gateway lists it too.
        $own = self::rows('SELECT reference, gateway_transaction_id, paid_minor FROM payment_attempts')[0];
        $attempt = function (string $last, string $state, ?string $transaction, bool $page = true) use ($invoiceId): string {
            $at = $this->clock->now()->format('Y-m-d H:i:s');
            $values = [str_pad(strtolower($last), 32, '0'), self::REF . $last, self::ALICE, $invoiceId, self::ALICE_ID, $state, 'key-000000000000' . $last, $page ? 'https://checkout.paystack.com/x' : null, $at, $at, $transaction, $transaction === null ? null : 500_000, $transaction === null ? null : 'NGN'];
            $insert = self::pdo()->prepare(
                "INSERT INTO payment_attempts (id, reference, account_id, invoice_id, initiated_by, gateway, state, amount_minor, currency, idempotency_key, request_hash, checkout_url, created_at, state_changed_at, gateway_transaction_id, paid_minor, paid_currency)
                 VALUES (?, ?, ?, ?, ?, 'paystack', ?, 500000, 'NGN', ?, REPEAT('a', 64), ?, ?, ?, ?, ?, ?)",
            );
            $insert->execute($values);

            return self::REF . $last;
        };
        $abandoned = $attempt('A', 'abandoned', null);
        $booked = $attempt('B', 'succeeded', '11');
        $gone = $attempt('C', 'succeeded', '12');
        $gateways = new ScriptedPaymentGateways();
        self::assertIsString($own['gateway_transaction_id']);
        self::assertIsString($own['reference']);
        self::assertIsInt($own['paid_minor']);
        $page = [new ListedPayment($own['gateway_transaction_id'], $own['reference'], new Money($own['paid_minor'], Currency::NGN)), new ListedPayment('10', $abandoned, new Money(500_000, Currency::NGN)), new ListedPayment('11', $booked, new Money(500_000, Currency::NGN))];
        $gateways->pages = [$page];
        $ours = new class (new MysqlOurPayments($this->connection, $this->repository, $this->transactions, 'staging')) implements \PaxofiCloud\Application\Reconciliation\OurPayments {
            public function __construct(private MysqlOurPayments $real)
            {
            }

            /** A stored key would need the payments key ring. */
            public function gateways(): array
            {
                return $this->real->gateways() === [] ? [\PaxofiCloud\Domain\Payments\Gateway::Paystack] : [];
            }

            public function byReference(\PaxofiCloud\Domain\Payments\Gateway $gateway, array $references): array
            {
                return $this->real->byReference($gateway, $references);
            }

            public function booked(\PaxofiCloud\Domain\Payments\Gateway $gateway, \DateTimeImmutable $from, \DateTimeImmutable $until): array
            {
                return $this->real->booked($gateway, $from, $until);
            }

            public function checkNow(string $attemptId, \DateTimeImmutable $now): bool
            {
                return $this->real->checkNow($attemptId, $now);
            }

            public function transfer(\PaxofiCloud\Domain\Payments\Gateway $gateway, string $gatewayTransactionId, string $reference, \DateTimeImmutable $now): bool
            {
                return $this->real->transfer($gateway, $gatewayTransactionId, $reference, $now);
            }
        };
        $reconciliation = new PaymentReconciliation($ours, $gateways, $this->reconciliation, $this->night, $this->clock);
        $before = [self::rows('SELECT * FROM invoices ORDER BY id'), self::rows('SELECT * FROM journal_entries ORDER BY id'), self::rows("SELECT * FROM payment_attempts WHERE state = 'succeeded' ORDER BY id")];
        $this->finish($reconciliation->runOnce(...), '+2 hours');

        self::assertSame([
            ['payment_not_there', $gone, '5000.00 NGN', 'not a success', true, 'open'],
            ['payment_missed', $abandoned, 'abandoned', '5000.00 NGN', false, 'open'],
        ], $this->found());
        self::assertSame([['state' => 'unknown', 'due' => 1]], self::rows('SELECT state, next_check_at IS NOT NULL AS due FROM payment_attempts WHERE reference = \'' . $abandoned . '\''));
        self::assertSame($before, [self::rows('SELECT * FROM invoices ORDER BY id'), self::rows('SELECT * FROM journal_entries ORDER BY id'), self::rows("SELECT * FROM payment_attempts WHERE state = 'succeeded' ORDER BY id")]);
        self::assertCount(1, $this->outbox->queued);

        // The next night the check has not settled it, and it is serious: reported once.
        $gateways->pages = [$page];
        $this->finish($reconciliation->runOnce(...), '+1 day');
        self::assertSame(['payment_missed', $abandoned, 'unknown', '5000.00 NGN', true, 'open'], array_column($this->found(), null, 0)['payment_missed'] ?? null);
        self::assertSame(['1', '1'], array_map(static fn (array $m): string => $m['parameters']['number'], $this->outbox->queued));

        // An empty list says nothing about older rows (RC-9); a settled one closes itself.
        self::pdo()->exec("UPDATE payment_attempts SET state = 'succeeded', gateway_transaction_id = '10', paid_minor = 500000, paid_currency = 'NGN' WHERE reference = '{$abandoned}'");
        $this->finish($reconciliation->runOnce(...), '+61 seconds');
        self::assertSame([['payment_missed', $abandoned, 'unknown', '5000.00 NGN', true, 'solved']], $this->found(DifferenceState::Solved));
        self::assertCount(1, $this->found());
    }

    public function testDomainsAreComparedWithWhatTheDailyReadsBrought(): void
    {
        $now = $this->clock->now();
        $domain = function (string $id, string $name, ?string $theirs, ?string $gone = null, ?string $left = null) use ($now): void {
            self::pdo()->prepare("INSERT INTO domains (id, account_id, name, registrar, simulated, source, registered_at, expires_at) VALUES (?, ?, ?, 'namecheap', 1, 'existing', '2026-01-10', '2027-06-10')")->execute([str_repeat($id, 32), self::ALICE, $name]);
            if ($theirs !== null) {
                self::pdo()->prepare("INSERT INTO domain_registry_reads (domain_id, read_at, code, registry_expiry, missing_since, gone_at, differs_expiry) VALUES (?, ?, 'found', ?, ?, ?, ?)")
                    ->execute([str_repeat($id, 32), $now->format('Y-m-d H:i:s'), $theirs, $gone, $gone, $theirs === '2027-06-10' ? null : $theirs]);
            }
            if ($left !== null) {
                self::pdo()->prepare('INSERT INTO domain_transfers_out (domain_id, account_id, checked_at, started_at, left_at) VALUES (?, ?, ?, ?, ?)')->execute([str_repeat($id, 32), self::ALICE, $left, $left, $left]);
            }
        };
        $listed = static function (string $id, string $name, string $first, ?string $hidden = null): void {
            self::pdo()->prepare("INSERT INTO registrar_domains (id, registrar, name, active, owner_due_at, first_seen_at, last_seen_at, hidden_at, hidden_by) VALUES (?, 'namecheap', ?, 1, NOW(6), ?, ?, ?, ?)")
                ->execute([str_repeat($id, 32), $name, $first, $first, $hidden, $hidden === null ? null : str_repeat('9', 32)]);
        };
        $domain('1', 'same.com', '2027-06-10');
        $domain('2', 'later.com', '2028-06-10');
        $domain('3', 'gone.com', '2027-06-10', '2026-11-30 00:00:00');
        $domain('4', 'moved.com', '2027-06-10', '2026-11-30 00:00:00', '2026-11-29 00:00:00');
        $listed('a', 'old.com', '2026-10-01 00:00:00');
        $listed('b', 'same.com', '2026-10-05 00:00:00');
        $listed('c', 'stranger.com', '2026-11-20 00:00:00');
        $listed('d', 'aside.com', '2026-11-20 00:00:00', '2026-11-21 00:00:00');
        $listed('e', 'justnow.com', '2026-12-01 11:00:00');
        self::pdo()->prepare("INSERT INTO registrar_domain_syncs (registrar, tried_at, completed_at) VALUES ('namecheap', ?, ?)")->execute(array_fill(0, 2, $now->format('Y-m-d H:i:s')));
        $reconciliation = new DomainReconciliation(new MysqlOurDomains($this->repository), $this->night, $this->clock);

        $this->finish($reconciliation->runOnce(...), '+1 hour');
        self::assertEqualsCanonicalizing([
            ['domain_not_there', 'gone.com', 'a customer has it', 'not in our account', true, 'open'],
            ['domain_expiry', 'later.com', '2027-06-10', '2028-06-10', false, 'open'],
            ['domain_not_ours', 'stranger.com', 'no customer', 'in our account', false, 'open'],
        ], $this->found());
        self::assertSame([['Namecheap', null, 3]], array_map(static fn (array $s): array => [$s['label'], $s['code'], $s['compared']], $this->reconciliation->sources()));
        // PV-306 already wrote to staff about it.
        self::assertSame([], $this->outbox->queued);
        self::assertSame('2027-06-10 00:00:00.000000', self::rows("SELECT expires_at FROM domains WHERE name = 'later.com'")[0]['expires_at']);

        // Solved at the registrar: the rows close by themselves. A new domain that was never read is said, not hidden.
        self::pdo()->exec("UPDATE domain_registry_reads SET read_at = '2026-12-02 12:00:00', gone_at = NULL, missing_since = NULL, registry_expiry = '2027-06-10', differs_expiry = NULL");
        self::pdo()->exec("UPDATE registrar_domain_syncs SET completed_at = '2026-12-02 12:00:00'");
        $domain('5', 'unread.com', null);
        $this->finish($reconciliation->runOnce(...), '+1 day');
        self::assertSame([['domain_not_ours', 'justnow.com'], ['domain_not_ours', 'stranger.com']], array_map(static fn (array $f): array => [$f[0], $f[1]], self::sorted($this->found())));
        self::assertSame('some_not_read', $this->reconciliation->sources()[0]['code']);

        // A list that is too old closes nothing.
        self::pdo()->exec("UPDATE registrar_domains SET hidden_at = NOW(6), hidden_by = REPEAT('9', 32)");
        $this->finish($reconciliation->runOnce(...), '+2 days');
        self::assertCount(2, $this->found());
        self::assertSame('list_too_old', $this->reconciliation->sources()[0]['code']);
    }

    public function testHostingIsComparedWithTheServersOwnList(): void
    {
        self::pdo()->prepare("INSERT INTO hosting_simulated_accounts (server_id, user_name, domain, package, created_at) VALUES (?, 'stranger', 'stranger.com', 'paxofi_starter', NOW(6))")->execute([self::SERVER]);
        $reconciliation = new HostingReconciliation($this->servers, new SimulatedAccountLister($this->repository, 'testing'), new MysqlOurHosting($this->repository), $this->night, $this->clock);
        $this->finish($reconciliation->runOnce(...), '+1 hour');
        self::assertSame([['hosting_not_ours', 'stranger.com (stranger)', 'no such service', 'active', false, 'open']], $this->found());

        self::pdo()->exec("UPDATE hosting_simulated_accounts SET suspend_reason = 'x'");
        $this->finish($reconciliation->runOnce(...), '+1 day');
        self::assertSame('stopped', $this->found()[0][3]);
        self::pdo()->exec('DELETE FROM hosting_simulated_accounts');
        $this->finish($reconciliation->runOnce(...), '+1 day');
        self::assertSame([], $this->found());
        self::assertCount(1, $this->found(DifferenceState::Solved));

        // A server that went from the console keeps its rows.
        $this->reconciliation->setSources(Area::Hosting, []);
        self::assertSame([], $this->reconciliation->sources());
        self::assertCount(1, $this->found(DifferenceState::Solved));
    }

    public function testWhatStaffSolvedStaysSolvedUntilItChanges(): void
    {
        $source = new Source('paystack', Area::Payments, 'Paystack');
        $this->reconciliation->setSources(Area::Payments, [$source]);
        $compare = function (string $theirs) use ($source): void {
            $this->clock->advance('+1 day');
            $now = $this->clock->now();
            $this->reconciliation->completed($source, new Comparison([new Difference(DifferenceKind::PaymentAmount, 'R1', '1.00 NGN', $theirs)], 1, closesOthers: false), $now, $now);
        };
        $compare('2.00 NGN');
        $row = $this->reconciliation->differences(null, null, 10, 0)[0];
        self::assertSame(1, $this->reconciliation->tell($source, $this->clock->now()));
        self::assertSame(0, $this->reconciliation->tell($source, $this->clock->now()));
        self::assertTrue($this->reconciliation->change($row['id'], DifferenceState::Open, DifferenceState::Solved, 'Paid back.', self::STAFF, $this->clock->now()));
        self::assertFalse($this->reconciliation->change($row['id'], DifferenceState::Open, DifferenceState::Seen, null, self::STAFF, $this->clock->now()));
        self::assertSame('Paid back.', $this->reconciliation->notes([$row['id']])[$row['id']][0]['body'] ?? null);

        $compare('2.00 NGN');
        self::assertSame(['open' => 0, 'critical' => 0], $this->reconciliation->counts());
        self::assertSame('Bola Staff', $this->reconciliation->difference($row['id'])['changed_by'] ?? null);
        $compare('3.00 NGN');
        self::assertSame(['open' => 1, 'critical' => 1], $this->reconciliation->counts());
        self::assertSame(1, $this->reconciliation->tell($source, $this->clock->now()));

        // A request made while a comparison runs is not lost.
        $this->reconciliation->request($this->clock->now()->modify('+1 second'));
        $now = $this->clock->now();
        $this->reconciliation->completed($source, new Comparison([], 0, closesOthers: false), $now, $now);
        self::assertNotNull($this->reconciliation->sources()[0]['requested_at']);
        $this->reconciliation->failed($source, 'timeout', $now);
        self::assertSame(['timeout', null], [$this->reconciliation->sources()[0]['code'], $this->reconciliation->sources()[0]['requested_at']]);
        self::assertCount(1, $this->found());
    }

    /**
     * @param list<array{string, string, string, string, bool, string}> $rows
     * @return list<array{string, string, string, string, bool, string}>
     */
    private static function sorted(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => $a[1] <=> $b[1]);

        return $rows;
    }
}
