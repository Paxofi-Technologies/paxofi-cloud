<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewCandidate;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewOutcome;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\NewPaymentAttempt;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Ledger\LedgerAccount;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Infrastructure\Billing\MysqlBillingStore;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAutoRenewStore;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use PaxofiCloud\Infrastructure\Payments\MysqlAccountCredit;
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentAttemptStore;
use PDOException;

/**
 * Migration 0058, MysqlDomainAutoRenewStore and MysqlAccountCredit on MySQL
 * 8.4 (THREAT-MODEL-PROVISIONING.md PV-235 to PV-246; THREAT-MODEL-PAYMENTS.md
 * AR-1 to AR-5). Credit comes from a second payment of an invoice that is
 * already paid, which the ledger books as an overpayment (PY-12).
 */
final class AutoRenewIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string ALICE_ID = 'd2000000000000000000000000000001';
    private const string BOB = 'd1000000000000000000000000000002';
    private const string BOB_ID = 'd2000000000000000000000000000002';
    private const string DOMAIN = 'd3000000000000000000000000000001';
    private const int TOTAL = 107_500_000;

    private MysqlDomainAutoRenewStore $store;
    private MysqlAccountCredit $credit;
    private MysqlOrderStore $orders;
    private MysqlPaymentAttemptStore $attempts;
    private MysqlLedger $ledger;
    private BillingDetails $details;
    private string $invoiceId;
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
        $pdo = self::pdo();
        foreach ([[self::ALICE, self::ALICE_ID, 'alice@example.test', 'Alice'], [self::BOB, self::BOB_ID, 'bob@example.test', 'Bob']] as [$account, $identity, $email, $name]) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', ?)")->execute([$account, $name]);
            $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
                VALUES (?, ?, ?, ?, '+2348000000000', '\$argon2id\$v=19\$m=65536,t=4,p=1\$x\$y', 'active', 'v1', NOW(6), NOW(6))")
                ->execute([$identity, $email, hash('sha256', $email), $name]);
            $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role, created_at) VALUES (?, ?, 'owner', NOW(6))")->execute([$account, $identity]);
        }
        $this->details = BillingDetails::fromInput([
            'full_name' => 'Alice Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        (new MysqlBillingStore($connection, $repository))->save(self::ALICE, $this->details, Currency::NGN, new \DateTimeImmutable('2026-12-08 09:00:00 UTC'));
        $this->now = new \DateTimeImmutable('2026-12-08 10:00:00 UTC');
        $this->ledger = new MysqlLedger($connection, $repository, $transactions);
        $this->orders = new MysqlOrderStore($connection, $repository, $transactions, $this->ledger);
        $this->attempts = new MysqlPaymentAttemptStore($connection, $repository, $transactions, $this->ledger);
        $this->store = new MysqlDomainAutoRenewStore($connection, $repository, $transactions);
        $this->credit = new MysqlAccountCredit($connection, $repository, $transactions, $this->ledger);

        $orderId = $this->place('order-key-000000001', null);
        $invoiceId = self::column("SELECT id FROM invoices WHERE order_id = '{$orderId}'");
        self::assertIsString($invoiceId);
        $this->invoiceId = $invoiceId;
        // The registered domain expires in 20 days, inside the 30-day window.
        $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
            VALUES (?, ?, ?, 1, 'paxofi-test.com', 'domainnameapi', 'SIM-1', 1, '2025-12-28 10:00:00', '2026-12-28 10:00:00')")
            ->execute([self::DOMAIN, self::ALICE, $orderId]);
    }

    /** Places a ₦1,075,000 order for Alice: a registration, or a renewal of the domain. */
    private function place(string $key, ?string $renews): string
    {
        $orderId = bin2hex(random_bytes(16));
        $this->orders->place(new NewOrder(
            $orderId,
            bin2hex(random_bytes(16)),
            self::ALICE,
            self::ALICE_ID,
            Currency::NGN,
            new TaxRate('NG', 'VAT', new BasisPoints(750)),
            $this->details,
            'NG',
            false,
            '2026-10-01',
            $key,
            hash('sha256', $key),
            $this->now,
            $this->now->modify('+72 hours'),
            [new NewOrderLine('paxofi-test.com', 100_000_000, 7_500_000, self::TOTAL, 'domainnameapi', 1000, 'USD', str_repeat('f', 32), renewsDomainId: $renews)],
        ));

        return $orderId;
    }

    /** A payment of the first invoice: the first pays it, any later one goes to account credit. */
    private function paid(string $key, string $tx): void
    {
        $attempt = new NewPaymentAttempt(
            bin2hex(random_bytes(16)), PaymentReference::generate($this->now), self::ALICE, $this->invoiceId, self::ALICE_ID, Gateway::Paystack,
            Money::of(self::TOTAL, 'NGN'), $key, hash('sha256', $key), $this->now,
        );
        if (!$this->attempts->create($attempt)) {
            self::pdo()->prepare("INSERT INTO payment_attempts (id, reference, account_id, invoice_id, initiated_by, gateway, state, amount_minor, currency, idempotency_key, request_hash, created_at, state_changed_at)
                VALUES (?, ?, ?, ?, ?, 'paystack', 'pending', ?, 'NGN', ?, ?, NOW(6), NOW(6))")
                ->execute([$attempt->id, $attempt->reference->value, self::ALICE, $this->invoiceId, self::ALICE_ID, self::TOTAL, $key, hash('sha256', $key)]);
        } else {
            self::assertTrue($this->attempts->markCheckoutReady($attempt->id, 'https://checkout.paystack.com/abc', $this->now, $this->now->modify('+120 seconds')));
        }
        $this->attempts->recordSuccess($attempt->id, new GatewayVerification(
            $attempt->reference, PaymentOutcome::Succeeded, Money::of(self::TOTAL, 'NGN'), $tx, $this->now, null,
        ), $this->now);
    }

    private function enable(bool $enabled, string $at, string $account = self::ALICE, string $actor = self::ALICE_ID): void
    {
        $this->store->record(bin2hex(random_bytes(16)), self::DOMAIN, $account, $actor, $enabled, 'v3', new \DateTimeImmutable($at));
    }

    /** @return list<string> */
    private function dueIds(\DateTimeImmutable $now): array
    {
        return array_map(static fn (AutoRenewCandidate $c): string => $c->domainId, $this->store->due($now, 30, 50));
    }

    public function testTheNewestChoiceWinsAndTheHistoryIsKept(): void
    {
        self::assertNull($this->store->current(self::DOMAIN));

        $this->enable(true, '2026-12-01 09:00:00 UTC');
        $this->enable(false, '2026-12-02 09:00:00 UTC');

        $choice = $this->store->current(self::DOMAIN);
        self::assertNotNull($choice);
        self::assertFalse($choice->enabled);
        self::assertSame(self::ALICE_ID, $choice->actorId);
        self::assertSame('v3', $choice->termsVersion);
        self::assertSame(2, self::rowCount('SELECT COUNT(*) FROM domain_auto_renew'), 'PV-235: choices are insert-only');
        self::assertSame([], $this->dueIds($this->now));
    }

    public function testAChoiceMadeUnderAnotherAccountNeverCounts(): void
    {
        $this->enable(true, '2026-12-01 09:00:00 UTC');
        $this->enable(false, '2026-12-02 09:00:00 UTC', self::BOB, self::BOB_ID);

        $choice = $this->store->current(self::DOMAIN);
        self::assertNotNull($choice);
        self::assertTrue($choice->enabled, "Bob's row is not Alice's choice");
        self::assertSame([self::DOMAIN], $this->dueIds($this->now));
        self::assertTrue($this->store->statuses(self::ALICE, [self::DOMAIN])[self::DOMAIN]->enabled);
        self::assertSame([], $this->store->statuses(self::BOB, [self::DOMAIN]), "Bob sees nothing of Alice's domain");
    }

    public function testADomainIsDueOnlyInsideTheWindowAndBeforeGraceEnds(): void
    {
        $this->enable(true, '2026-12-01 09:00:00 UTC');

        self::assertSame([], $this->dueIds(new \DateTimeImmutable('2026-11-20 10:00:00 UTC')), 'more than 30 days out');
        $due = $this->store->due($this->now, 30, 50);
        self::assertCount(1, $due);
        self::assertSame(self::ALICE, $due[0]->accountId);
        self::assertSame('paxofi-test.com', $due[0]->name);
        self::assertSame('2026-12-28 10:00:00', $due[0]->expiresAt->format('Y-m-d H:i:s'));
        self::assertTrue($due[0]->actorActive);
        self::assertSame('alice@example.test', $due[0]->ownerEmail);
        self::assertSame([], $this->dueIds(new \DateTimeImmutable('2027-06-01 10:00:00 UTC')), 'past the grace period');

        self::pdo()->prepare("UPDATE identities SET status = 'suspended' WHERE id = ?")->execute([self::ALICE_ID]);
        $due = $this->store->due($this->now, 30, 50);
        self::assertFalse($due[0]->actorActive, 'PV-238: the worker sees that consent lapsed');
        self::assertNull($due[0]->ownerEmail, 'no active owner to email');
    }

    public function testAnOpenRenewalOrderKeepsTheDomainOutOfTheRun(): void
    {
        $this->enable(true, '2026-12-01 09:00:00 UTC');
        $this->place('order-key-000000002', self::DOMAIN);

        self::assertSame([], $this->dueIds($this->now));
    }

    public function testOneRunPerDayAndTermIsFinishedOnceWithOneEmail(): void
    {
        $this->enable(true, '2026-12-01 09:00:00 UTC');
        $expires = new \DateTimeImmutable('2026-12-28 10:00:00 UTC');

        $run = $this->store->claim(self::DOMAIN, $expires, $this->now);
        self::assertNotNull($run);
        self::assertNull($this->store->claim(self::DOMAIN, $expires, $this->now->modify('+2 hours')), 'PV-237: the same UTC day');
        self::assertSame([], $this->dueIds($this->now->modify('+3 hours')));

        $sent = 0;
        $this->store->finish($run, AutoRenewOutcome::INSUFFICIENT_CREDIT, null, $this->now, function () use (&$sent): void {
            ++$sent;
        });
        $this->store->finish($run, AutoRenewOutcome::RENEWED, null, $this->now, function () use (&$sent): void {
            ++$sent;
        });
        self::assertSame(1, $sent);
        self::assertSame('insufficient_credit', self::column('SELECT outcome FROM domain_auto_renew_runs'));

        $tomorrow = $this->now->modify('+1 day');
        self::assertSame([self::DOMAIN], $this->dueIds($tomorrow));
        $next = $this->store->claim(self::DOMAIN, $expires, $tomorrow);
        self::assertNotNull($next);
        self::assertTrue($this->store->hadOutcome(self::DOMAIN, $expires, AutoRenewOutcome::INSUFFICIENT_CREDIT, $next));
        self::assertFalse($this->store->hadOutcome(self::DOMAIN, $expires, AutoRenewOutcome::INSUFFICIENT_CREDIT, $run));

        $status = $this->store->statuses(self::ALICE, [self::DOMAIN, 'not-an-id'])[self::DOMAIN];
        self::assertTrue($status->enabled);
        self::assertSame('insufficient_credit', $status->lastOutcome, 'the unfinished run does not count yet');
        self::assertNull($status->lastOrderNumber);
    }

    public function testTheTableAllowsOnlyKnownOutcomes(): void
    {
        $this->expectException(PDOException::class);
        self::pdo()->prepare("INSERT INTO domain_auto_renew_runs (id, domain_id, expires_at, run_date, outcome, started_at) VALUES (?, ?, NOW(6), CURDATE(), 'paid', NOW(6))")
            ->execute([bin2hex(random_bytes(16)), self::DOMAIN]);
    }

    public function testCreditPaysTheWholeRenewalOnceAndStartsNothingWhenShort(): void
    {
        $this->paid('pay-key-00000000001', '4099260516');
        $renewal = $this->place('order-key-000000002', self::DOMAIN);

        self::assertSame(0, $this->credit->available(self::ALICE, Currency::NGN));
        self::assertNull($this->credit->payOrder(self::ALICE, $renewal, $this->now), 'AR-5: no part payments');
        self::assertSame('pending_payment', self::column("SELECT status FROM orders WHERE id = '{$renewal}'"));

        $this->paid('pay-key-00000000002', '4099260517');
        self::assertSame(self::TOTAL, $this->credit->available(self::ALICE, Currency::NGN));
        self::assertNull($this->credit->payOrder(self::BOB, $renewal, $this->now), "Bob cannot pay Alice's order");

        $payment = $this->credit->payOrder(self::ALICE, $renewal, $this->now);

        self::assertNotNull($payment);
        self::assertSame($renewal, $payment->orderId);
        self::assertSame(self::TOTAL, $payment->amount->minorUnits);
        self::assertSame('paid', self::column("SELECT status FROM orders WHERE id = '{$renewal}'"));
        self::assertSame('paid', self::column("SELECT status FROM invoices WHERE id = '{$payment->invoiceId}'"));
        self::assertSame(0, $this->ledger->balance(LedgerAccount::CustomerCredit, Currency::NGN, self::ALICE));
        self::assertSame(1, self::rowCount("SELECT COUNT(*) FROM journal_entries WHERE kind = 'credit_applied' AND source_key = 'credit_applied:{$payment->invoiceId}'"));
        self::assertSame(0, $this->credit->available(self::ALICE, Currency::NGN));
        self::assertNull($this->credit->payOrder(self::ALICE, $renewal, $this->now), 'AR-1: paid once');
        self::assertSame([], $this->ledger->verify()->problems);
    }

    /** Payments TF-9, PT-94: not while an online payment for the same invoice may still go through. */
    public function testCreditWaitsForAnOpenOnlinePayment(): void
    {
        $this->paid('pay-key-00000000001', '4099260516');
        $renewal = $this->place('order-key-000000002', self::DOMAIN);
        $this->paid('pay-key-00000000002', '4099260517');
        $invoice = self::column("SELECT id FROM invoices WHERE order_id = '{$renewal}'");
        self::assertIsString($invoice);
        $attempt = new NewPaymentAttempt(
            bin2hex(random_bytes(16)), PaymentReference::generate($this->now), self::ALICE, $invoice, self::ALICE_ID, Gateway::Paystack,
            Money::of(self::TOTAL, 'NGN'), 'pay-key-00000000003', hash('sha256', 'x'), $this->now,
        );
        self::assertTrue($this->attempts->create($attempt));

        self::assertNull($this->credit->payOrder(self::ALICE, $renewal, $this->now));
        self::assertSame('unpaid', self::column("SELECT status FROM invoices WHERE id = '{$invoice}'"));

        $this->attempts->markFailed($attempt->id, 'gateway_down', $this->now);
        self::assertNotNull($this->credit->payOrder(self::ALICE, $renewal, $this->now));
        self::assertFalse($this->attempts->create(new NewPaymentAttempt(
            bin2hex(random_bytes(16)), PaymentReference::generate($this->now), self::ALICE, $invoice, self::ALICE_ID, Gateway::Paystack,
            Money::of(self::TOTAL, 'NGN'), 'pay-key-00000000004', hash('sha256', 'y'), $this->now,
        )), 'a paid invoice takes no online payment');
    }

    private static function column(string $sql): mixed
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    private static function rowCount(string $sql): int
    {
        $value = self::column($sql);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }
}
