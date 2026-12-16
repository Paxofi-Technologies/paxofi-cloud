<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Payments\Compensation;
use PaxofiCloud\Application\Payments\CompensationOutcome;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\NewPaymentAttempt;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\RefundRefused;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Ledger\LedgerAccount;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Payments\RefundDestination;
use PaxofiCloud\Domain\Payments\RefundReason;
use PaxofiCloud\Domain\Payments\RefundState;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\StaffJobAction;
use PaxofiCloud\Infrastructure\Billing\MysqlBillingStore;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Orders\MysqlAdminOrderSearch;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use PaxofiCloud\Infrastructure\Payments\MysqlAccountCredit;
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentAttemptStore;
use PaxofiCloud\Infrastructure\Payments\MysqlRefundStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningJobStore;
use PDOException;

/**
 * Migration 0059 and the credit return in MysqlRefundStore on MySQL 8.4
 * (THREAT-MODEL-PROVISIONING.md PV-246, PV-253 to PV-257, PV-T125 to PV-T127, closes
 * R-45; THREAT-MODEL-PAYMENTS.md RC-1 to RC-5, PT-86 to PT-88). Alice's
 * credit comes from a second payment of her registration invoice (PY-12);
 * the renewal is paid from that credit (AR-1) and then fails at the
 * registrar.
 */
final class CreditReturnIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string ALICE_ID = 'd2000000000000000000000000000001';
    private const string BOLA = 'b1000000000000000000000000000001';
    private const string CHIKA = 'b1000000000000000000000000000002';
    private const string DOMAIN = 'd3000000000000000000000000000001';
    /** ₦215,000 with VAT: under the PY-23 threshold. */
    private const int TOTAL = 21_500_000;

    private MysqlOrderStore $orders;
    private MysqlPaymentAttemptStore $attempts;
    private MysqlAccountCredit $credit;
    private MysqlRefundStore $refunds;
    private MysqlProvisioningJobStore $jobs;
    private MysqlLedger $ledger;
    private Repository $repository;
    private BillingDetails $details;
    private string $registrationInvoice;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $this->repository = $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        $transactions = Resolve::get($container, TransactionManager::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $pdo = self::pdo();
        $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'Alice')")->execute([self::ALICE]);
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'alice@example.test', ?, 'Alice', '+2348000000000', '\$argon2id\$v=19\$m=65536,t=4,p=1\$x\$y', 'active', 'v1', NOW(6), NOW(6))")
            ->execute([self::ALICE_ID, hash('sha256', 'alice@example.test')]);
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role, created_at) VALUES (?, ?, 'owner', NOW(6))")->execute([self::ALICE, self::ALICE_ID]);
        foreach ([[self::BOLA, 'bola@example.test', 'Bola'], [self::CHIKA, 'chika@example.test', 'Chika']] as [$id, $email, $name]) {
            $pdo->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, ?, ?, ?, 'active', NOW(6), ?)")
                ->execute([$id, $email, hash('sha256', $email), $name, random_bytes(32)]);
        }
        $this->details = BillingDetails::fromInput([
            'full_name' => 'Alice Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        (new MysqlBillingStore($connection, $repository))->save(self::ALICE, $this->details, Currency::NGN, new \DateTimeImmutable('2026-12-08 09:00:00 UTC'));
        $this->now = new \DateTimeImmutable('2026-12-08 10:00:00 UTC');
        $this->ledger = new MysqlLedger($connection, $repository, $transactions);
        $this->orders = new MysqlOrderStore($connection, $repository, $transactions, $this->ledger);
        $this->attempts = new MysqlPaymentAttemptStore($connection, $repository, $transactions, $this->ledger);
        $this->credit = new MysqlAccountCredit($connection, $repository, $transactions, $this->ledger);
        $this->refunds = new MysqlRefundStore($connection, $repository, $transactions, $this->ledger);
        $this->jobs = new MysqlProvisioningJobStore($connection, $repository, $transactions);

        $registration = $this->place('order-key-000000001', null, self::TOTAL);
        $invoice = self::column("SELECT id FROM invoices WHERE order_id = '{$registration}'");
        self::assertIsString($invoice);
        $this->registrationInvoice = $invoice;
        $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
            VALUES (?, ?, ?, 1, 'paxofi-test.com', 'domainnameapi', 'SIM-1', 1, '2025-12-28 10:00:00', '2026-12-28 10:00:00')")
            ->execute([self::DOMAIN, self::ALICE, $registration]);
    }

    /** Places an order for Alice of one line with VAT at 7.5%: a registration, or a renewal of the domain. */
    private function place(string $key, ?string $renews, int $total): string
    {
        $tax = intdiv($total * 75, 1075);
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
            [new NewOrderLine('paxofi-test.com', $total - $tax, $tax, $total, 'domainnameapi', 1000, 'USD', str_repeat('f', 32), renewsDomainId: $renews)],
        ));

        return $orderId;
    }

    /** A gateway payment of the registration invoice: the first pays it, a later one goes to account credit (PY-12). */
    private function payRegistration(string $key, string $tx, int $amount): void
    {
        $attempt = new NewPaymentAttempt(
            bin2hex(random_bytes(16)), PaymentReference::generate($this->now), self::ALICE, $this->registrationInvoice, self::ALICE_ID, Gateway::Paystack,
            Money::of($amount, 'NGN'), $key, hash('sha256', $key), $this->now,
        );
        if (!$this->attempts->create($attempt)) {
            self::pdo()->prepare("INSERT INTO payment_attempts (id, reference, account_id, invoice_id, initiated_by, gateway, state, amount_minor, currency, idempotency_key, request_hash, created_at, state_changed_at)
                VALUES (?, ?, ?, ?, ?, 'paystack', 'pending', ?, 'NGN', ?, ?, NOW(6), NOW(6))")
                ->execute([$attempt->id, $attempt->reference->value, self::ALICE, $this->registrationInvoice, self::ALICE_ID, $amount, $key, hash('sha256', $key)]);
        } else {
            self::assertTrue($this->attempts->markCheckoutReady($attempt->id, 'https://checkout.paystack.com/abc', $this->now, $this->now->modify('+120 seconds')));
        }
        $this->attempts->recordSuccess($attempt->id, new GatewayVerification(
            $attempt->reference, PaymentOutcome::Succeeded, Money::of($amount, 'NGN'), $tx, $this->now, null,
        ), $this->now);
    }

    /**
     * Gives Alice $total of credit, places a renewal for $total and pays it from that credit.
     *
     * @return array{0: string, 1: string} the renewal order and its invoice
     */
    private function renewalPaidFromCredit(int $total): array
    {
        $this->payRegistration('pay-key-00000000001', '4099260516', self::TOTAL);
        $this->payRegistration('pay-key-00000000002', '4099260517', $total);
        self::assertSame($total, $this->credit->available(self::ALICE, Currency::NGN));
        $renewal = $this->place('order-key-000000002', self::DOMAIN, $total);
        $payment = $this->credit->payOrder(self::ALICE, $renewal, $this->now);
        self::assertNotNull($payment);
        self::assertSame(0, $this->credit->available(self::ALICE, Currency::NGN));

        return [$renewal, $payment->invoiceId];
    }

    /** Starts the renewal and ends its one job in $state with $code. */
    private function renewalJobEnds(string $orderId, JobState $state, string $code): string
    {
        $this->jobs->start($orderId, $this->now);
        $job = $this->jobs->claim([JobKind::DomainRenew], $this->now, 600);
        self::assertNotNull($job);
        self::assertTrue($this->jobs->finish($job, $state, $code, null, false, null, $this->now));

        return $job->id;
    }

    private function compensate(string $orderId): Compensation
    {
        $result = $this->refunds->compensate($orderId, bin2hex(random_bytes(16)), $this->now);
        self::assertNotNull($result);

        return $result;
    }

    public function testARenewalPaidFromCreditThatFailsGoesBackToCreditOnceWithACreditNote(): void
    {
        // PV-246, PV-253, PV-254, PV-256, RC-1, RC-2, RC-4; PV-T125, PT-86.
        [$renewal, $invoice] = $this->renewalPaidFromCredit(self::TOTAL);
        $this->renewalJobEnds($renewal, JobState::Failed, 'registrar_refused');
        self::assertSame('failed', self::column("SELECT status FROM orders WHERE id = '{$renewal}'"));
        self::assertSame([$renewal], $this->refunds->dueForCompensation(5));

        $result = $this->compensate($renewal);

        self::assertSame([CompensationOutcome::Requested, null, true], [$result->outcome, $result->code, $result->created], 'no longer no_payment (R-45)');
        $refund = $result->refund;
        self::assertNotNull($refund);
        self::assertSame(
            [RefundState::Completed, false, self::TOTAL, RefundDestination::Credit, RefundReason::ProvisioningFailed, null],
            [$refund->state, $refund->needsApproval, $refund->amount->minorUnits, $refund->destination, $refund->reason, $refund->requestedBy],
        );
        self::assertNotNull($refund->creditNoteNumber);
        self::assertTrue($refund->invoiceFullyCredited);
        self::assertNull(self::column("SELECT attempt_id FROM refunds WHERE id = '{$refund->refundId}'"));
        self::assertSame('compensation', self::column("SELECT requested_via FROM refunds WHERE id = '{$refund->refundId}'"));
        self::assertSame('refunded', self::column("SELECT status FROM invoices WHERE id = '{$invoice}'"));
        self::assertSame('failed', self::column("SELECT status FROM orders WHERE id = '{$renewal}'"), 'the order keeps its fulfilment status');

        // The money is back where it came from, and nowhere else.
        self::assertSame(self::TOTAL, $this->credit->available(self::ALICE, Currency::NGN));
        self::assertSame([], $this->refunds->dueForSubmission(50), 'RC-2: nothing is paid out to a gateway');
        self::assertSame(1, self::rows("SELECT COUNT(*) FROM credit_notes WHERE invoice_id = '{$invoice}' AND total_minor = " . self::TOTAL));
        self::assertSame([], $this->ledger->verify()->problems);

        // PV-256: once only.
        self::assertSame([], $this->refunds->dueForCompensation(5));
        self::assertFalse($this->compensate($renewal)->created);
        self::assertSame(1, self::rows("SELECT COUNT(*) FROM refunds WHERE invoice_id = '{$invoice}'"));
        self::assertSame(self::TOTAL, $this->credit->available(self::ALICE, Currency::NGN));

        // PV-257: staff see it on the order and on the Refunds screen, with no payment.
        $detail = (new MysqlAdminOrderSearch($this->repository))->detail($renewal);
        self::assertIsArray($detail);
        self::assertIsArray($detail['refunds']);
        self::assertIsArray($detail['refunds'][0]);
        self::assertSame([null, 'credit', true], [$detail['refunds'][0]['payment_reference'], $detail['refunds'][0]['destination'], $detail['refunds'][0]['automatic']]);
        $listed = array_values(array_filter($this->refunds->list(null, 50), static fn (array $r): bool => $r['id'] === $refund->refundId))[0];
        self::assertSame([null, null, MysqlRefundStore::AUTOMATIC_REQUESTER], [$listed['payment_reference'], $listed['gateway'], $listed['requested_by_name']]);
    }

    public function testAGivenUpRenewalWaitsForAnApproverBeforeTheCreditComesBack(): void
    {
        // PV-255, RC-3, AC-2; PV-T126, PT-87.
        [$renewal, $invoice] = $this->renewalPaidFromCredit(self::TOTAL);
        $job = $this->renewalJobEnds($renewal, JobState::NeedsStaff, 'writes_disabled');
        self::assertSame([], $this->refunds->dueForCompensation(5), 'an open job keeps the order unfinished');
        $this->jobs->staffAction($job, StaffJobAction::GiveUp, false, $this->now);

        $refund = $this->compensate($renewal)->refund;
        self::assertNotNull($refund);
        self::assertSame([RefundState::PendingApproval, true, RefundDestination::Credit], [$refund->state, $refund->needsApproval, $refund->destination], 'below the threshold, still four-eyes');
        self::assertNull($refund->creditNoteNumber);
        self::assertSame(0, $this->credit->available(self::ALICE, Currency::NGN), 'nothing comes back before approval');
        self::assertSame('paid', self::column("SELECT status FROM invoices WHERE id = '{$invoice}'"));

        self::assertSame(RefundRefused::NOT_YOURS, self::refusal(fn () => $this->refunds->cancel($refund->refundId, self::BOLA, false, $this->now)), 'only an approver may cancel it');
        $approved = $this->refunds->approve($refund->refundId, self::BOLA, $this->now);

        self::assertSame(RefundState::Completed, $approved->state);
        self::assertNotNull($approved->creditNoteNumber);
        self::assertSame(self::BOLA, self::column("SELECT approved_by FROM refunds WHERE id = '{$refund->refundId}'"));
        self::assertSame(self::TOTAL, $this->credit->available(self::ALICE, Currency::NGN));
        self::assertSame('refunded', self::column("SELECT status FROM invoices WHERE id = '{$invoice}'"));
        self::assertSame(RefundRefused::NOT_PENDING, self::refusal(fn () => $this->refunds->approve($refund->refundId, self::CHIKA, $this->now)), 'approved once');
        self::assertSame(1, self::rows("SELECT COUNT(*) FROM credit_notes WHERE invoice_id = '{$invoice}'"));
        self::assertSame([], $this->ledger->verify()->problems);
    }

    public function testAboveTheThresholdItWaitsAndARejectedReturnGivesNothingBack(): void
    {
        // PY-23 threshold, PV-255; PV-T126.
        $total = 107_500_000;
        [$renewal, $invoice] = $this->renewalPaidFromCredit($total);
        $this->renewalJobEnds($renewal, JobState::Failed, 'registrar_refused');

        $refund = $this->compensate($renewal)->refund;
        self::assertNotNull($refund);
        self::assertSame([RefundState::PendingApproval, true, $total], [$refund->state, $refund->needsApproval, $refund->amount->minorUnits]);

        $rejected = $this->refunds->reject($refund->refundId, self::CHIKA, $this->now);

        self::assertSame(RefundState::Rejected, $rejected->state);
        self::assertSame(0, $this->credit->available(self::ALICE, Currency::NGN));
        self::assertSame(0, self::rows("SELECT COUNT(*) FROM credit_notes WHERE invoice_id = '{$invoice}'"));
        self::assertSame(0, $this->ledger->balance(LedgerAccount::CustomerCredit, Currency::NGN, self::ALICE));
        self::assertSame([], $this->refunds->dueForCompensation(5), 'PV-40: a rejected automatic refund is not created again');
    }

    public function testAnInvoiceThatNoPaymentOrCreditPaidStillGoesToStaff(): void
    {
        // RC-1: only an invoice that credit paid goes back to credit; no credit is invented for one nothing paid.
        $this->payRegistration('pay-key-00000000001', '4099260516', self::TOTAL);
        $renewal = $this->place('order-key-000000002', self::DOMAIN, self::TOTAL);
        self::pdo()->exec("UPDATE invoices SET status = 'paid' WHERE order_id = '{$renewal}'");
        self::pdo()->exec("UPDATE orders SET status = 'paid' WHERE id = '{$renewal}'");
        $this->renewalJobEnds($renewal, JobState::Failed, 'registrar_refused');

        $result = $this->compensate($renewal);

        self::assertSame([CompensationOutcome::NeedsStaff, Compensation::NO_PAYMENT, null], [$result->outcome, $result->code, $result->refund]);
        self::assertSame(0, $this->credit->available(self::ALICE, Currency::NGN));
    }

    public function testTheTableAllowsARefundWithoutAPaymentOnlyAsACreditReturn(): void
    {
        // RC-2: a refund with no payment attempt can never be a gateway refund or a staff refund.
        [, $invoice] = $this->renewalPaidFromCredit(self::TOTAL);
        $this->expectException(PDOException::class);
        self::pdo()->prepare("INSERT INTO refunds (id, account_id, attempt_id, invoice_id, destination, state, amount_minor, currency, reason, needs_approval,
                requested_by, requested_via, requested_at, state_changed_at)
            VALUES (?, ?, NULL, ?, 'gateway', 'pending_approval', 100, 'NGN', 'provisioning_failed', 1, NULL, 'compensation', NOW(6), NOW(6))")
            ->execute([bin2hex(random_bytes(16)), self::ALICE, $invoice]);
    }

    private static function refusal(\Closure $action): string
    {
        try {
            $action();
        } catch (RefundRefused $e) {
            return $e->reason;
        }
        self::fail('Expected a refusal.');
    }

    private static function rows(string $sql): int
    {
        $value = self::column($sql);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }

    private static function column(string $sql): mixed
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }
}
