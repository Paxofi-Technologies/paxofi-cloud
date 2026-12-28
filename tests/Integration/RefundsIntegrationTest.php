<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Payments\GatewayRefund;
use PaxofiCloud\Application\Payments\GatewayRefundStatus;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\NewPaymentAttempt;
use PaxofiCloud\Application\Payments\NewRefund;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\RefundHint;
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
use PaxofiCloud\Infrastructure\Billing\MysqlBillingStore;
use PaxofiCloud\Infrastructure\Billing\MysqlInvoiceDocumentStore;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Orders\MysqlAdminOrderSearch;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use PaxofiCloud\Infrastructure\Payments\CreditAvailability;
use PaxofiCloud\Infrastructure\Payments\MysqlAccountCredit;
use PaxofiCloud\Infrastructure\Payments\MysqlExternalRefundStore;
use PaxofiCloud\Infrastructure\Payments\MysqlWebhookStatusStore;
use PaxofiCloud\Infrastructure\Payments\MysqlGatewayEventStore;
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentAttemptStore;
use PaxofiCloud\Infrastructure\Payments\MysqlRefundStore;
use PaxofiCloud\Tests\Support\InterleavingRepository;
use PDOException;

/**
 * Migration 0034 and MysqlRefundStore on MySQL 8.4 (THREAT-MODEL-PAYMENTS.md
 * PY-22 to PY-25; PT-39 to PT-46). The order is ₦1,000,000 + 7.5% VAT, so
 * a full refund (₦1,075,000) is above the ₦500,000 four-eyes threshold.
 */
final class RefundsIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string ALICE_ID = 'd2000000000000000000000000000001';
    private const string BOLA = 'b1000000000000000000000000000001';
    private const string CHIKA = 'b1000000000000000000000000000002';
    private const int TOTAL = 107_500_000;

    private MysqlPaymentAttemptStore $attempts;
    private MysqlRefundStore $refunds;
    private MysqlLedger $ledger;
    private string $orderId;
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
        $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'Test')")->execute([self::ALICE]);
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'alice@example.test', ?, 'Alice', '+2348000000000', '\$argon2id\$v=19\$m=65536,t=4,p=1\$x\$y', 'active', 'v1', NOW(6), NOW(6))")
            ->execute([self::ALICE_ID, hash('sha256', 'alice@example.test')]);
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role, created_at) VALUES (?, ?, 'owner', NOW(6))")->execute([self::ALICE, self::ALICE_ID]);
        foreach ([[self::BOLA, 'bola@example.test', 'Bola'], [self::CHIKA, 'chika@example.test', 'Chika']] as [$id, $email, $name]) {
            $pdo->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, ?, ?, ?, 'active', NOW(6), ?)")
                ->execute([$id, $email, hash('sha256', $email), $name, random_bytes(32)]);
        }
        $details = BillingDetails::fromInput([
            'full_name' => 'Alice Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        (new MysqlBillingStore($connection, $repository))->save(self::ALICE, $details, Currency::NGN, new \DateTimeImmutable('2026-12-08 09:00:00 UTC'));
        $this->now = new \DateTimeImmutable('2026-12-08 10:00:00 UTC');
        $this->ledger = new MysqlLedger($connection, $repository, $transactions);
        $this->orderId = bin2hex(random_bytes(16));
        (new MysqlOrderStore($connection, $repository, $transactions, $this->ledger))->place(new NewOrder(
            $this->orderId,
            bin2hex(random_bytes(16)),
            self::ALICE,
            self::ALICE_ID,
            Currency::NGN,
            new TaxRate('NG', 'VAT', new BasisPoints(750)),
            $details,
            'NG',
            false,
            '2026-10-01',
            'order-key-000000001',
            hash('sha256', 'order-key-000000001'),
            $this->now,
            $this->now->modify('+72 hours'),
            [new NewOrderLine('paxofi-test.com', 100_000_000, 7_500_000, self::TOTAL, 'domainnameapi', 1000, 'USD', str_repeat('f', 32))],
        ));
        $invoiceId = self::column("SELECT id FROM invoices WHERE order_id = '{$this->orderId}'");
        self::assertIsString($invoiceId);
        $this->invoiceId = $invoiceId;
        $this->attempts = new MysqlPaymentAttemptStore($connection, $repository, $transactions, $this->ledger);
        $this->refunds = new MysqlRefundStore($connection, $repository, $transactions, $this->ledger);
    }

    /** A pending attempt for the whole invoice, confirmed by the gateway: 'applied' for the first, 'credited' after. */
    private function paid(string $key, string $tx): PaymentReference
    {
        $attempt = new NewPaymentAttempt(
            bin2hex(random_bytes(16)), PaymentReference::generate($this->now), self::ALICE, $this->invoiceId, self::ALICE_ID, Gateway::Paystack,
            Money::of(self::TOTAL, 'NGN'), $key, hash('sha256', $key), $this->now,
        );
        // A second payment for an invoice that is already paid cannot be started through create(); insert it as the webhook path would find it.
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

        return $attempt->reference;
    }

    private function request(PaymentReference $payment, int $amount, RefundDestination $destination = RefundDestination::Gateway, string $by = self::BOLA): \PaxofiCloud\Application\Payments\RefundOutcome
    {
        return $this->refunds->request(new NewRefund(bin2hex(random_bytes(16)), $payment, $amount, $destination, RefundReason::CustomerRequest, 'internal note', $by, $this->now));
    }

    private function refusal(\Closure $action): string
    {
        try {
            $action();
        } catch (RefundRefused $e) {
            return $e->reason;
        }
        self::fail('Expected a refusal.');
    }

    public function testASmallGatewayRefundIsApprovedAtOnceWithACreditNote(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');

        $outcome = $this->request($payment, 10_750_000);

        self::assertSame(RefundState::Approved, $outcome->state, 'waits for the payments worker');
        self::assertFalse($outcome->needsApproval);
        self::assertSame('CN-2026-000001', $outcome->creditNoteNumber);
        self::assertFalse($outcome->invoiceFullyCredited);
        self::assertSame(['10000000', '750000', '0', '10750000'], array_values(self::row("SELECT net_minor, tax_minor, surcharge_minor, total_minor FROM credit_notes")));
        self::assertSame(-10_750_000, $this->ledger->balance(LedgerAccount::CustomerCredit, Currency::NGN, self::ALICE));
        self::assertSame(750_000, $this->ledger->balance(LedgerAccount::TaxPayable, Currency::NGN) + 7_500_000, 'VAT reversed in proportion');
        self::assertSame('paid', self::column("SELECT status FROM invoices WHERE id = '{$this->invoiceId}'"));
        self::assertSame('succeeded', self::column('SELECT state FROM payment_attempts'), 'nothing has been paid out yet');
        self::assertSame([], $this->ledger->verify()->problems);
    }

    public function testFourEyesAboveTheThresholdAndAFullCreditRefundCancelsTheOrder(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $outcome = $this->request($payment, self::TOTAL, RefundDestination::Credit);
        self::assertSame(RefundState::PendingApproval, $outcome->state);
        self::assertTrue($outcome->needsApproval);
        self::assertSame(0, self::rowCount('SELECT COUNT(*) FROM credit_notes'), 'nothing is issued before approval');

        self::assertSame(RefundRefused::OWN_REFUND, $this->refusal(fn () => $this->refunds->approve($outcome->refundId, self::BOLA, $this->now)));

        $approved = $this->refunds->approve($outcome->refundId, self::CHIKA, $this->now);

        self::assertSame(RefundState::Completed, $approved->state);
        self::assertTrue($approved->invoiceFullyCredited);
        self::assertTrue($approved->orderCancelled);
        self::assertSame('refunded', self::column("SELECT status FROM invoices WHERE id = '{$this->invoiceId}'"));
        self::assertSame('cancelled', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));
        self::assertSame('refunded', self::column('SELECT state FROM payment_attempts'));
        self::assertSame(-self::TOTAL, $this->ledger->balance(LedgerAccount::CustomerCredit, Currency::NGN, self::ALICE));
        self::assertSame(0, $this->ledger->balance(LedgerAccount::RevenueDomains, Currency::NGN));
        self::assertSame(0, $this->ledger->balance(LedgerAccount::TaxPayable, Currency::NGN));
        self::assertSame(RefundRefused::NOT_PENDING, $this->refusal(fn () => $this->refunds->approve($outcome->refundId, self::CHIKA, $this->now)));
        self::assertSame(RefundRefused::NOT_REFUNDABLE, $this->refusal(fn () => $this->request($payment, 1)));
        self::assertSame([], $this->ledger->verify()->problems);
    }

    public function testTheTableRefusesASelfApprovalEvenIfTheCodeIsBypassed(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $outcome = $this->request($payment, self::TOTAL);

        $this->expectException(PDOException::class);
        self::pdo()->prepare("UPDATE refunds SET state = 'approved', approved_by = ?, approved_at = NOW(6) WHERE id = ?")->execute([self::BOLA, $outcome->refundId]);
    }

    public function testSplittingARefundStillNeedsASecondApprover(): void
    {
        // PT-39: ₦200,000 + ₦200,000 pass alone; the third takes the payment's refunds past ₦500,000.
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        self::assertFalse($this->request($payment, 20_000_000)->needsApproval);
        self::assertFalse($this->request($payment, 20_000_000)->needsApproval);
        self::assertTrue($this->request($payment, 20_000_000)->needsApproval);
    }

    public function testPendingRefundsCountAgainstWhatIsRefundableAndRejectionFreesIt(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $big = $this->request($payment, 100_000_000);

        self::assertSame(RefundRefused::EXCEEDS_REFUNDABLE, $this->refusal(fn () => $this->request($payment, 7_500_001)));
        $this->request($payment, 7_500_000);
        self::assertSame(RefundRefused::NOT_REFUNDABLE, $this->refusal(fn () => $this->request($payment, 1)));

        self::assertSame(RefundState::Rejected, $this->refunds->reject($big->refundId, self::CHIKA, $this->now)->state);
        self::assertSame(RefundState::Approved, $this->request($payment, 5_000_000)->state);
        self::assertSame(RefundRefused::NOT_PENDING, $this->refusal(fn () => $this->refunds->approve($big->refundId, self::CHIKA, $this->now)));
    }

    public function testOnlyTheRequesterOrAnApproverMayCancel(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $outcome = $this->request($payment, self::TOTAL);

        self::assertSame(RefundRefused::NOT_YOURS, $this->refusal(fn () => $this->refunds->cancel($outcome->refundId, self::CHIKA, false, $this->now)));
        self::assertSame(RefundState::Cancelled, $this->refunds->cancel($outcome->refundId, self::BOLA, false, $this->now)->state);
        self::assertSame(self::BOLA, self::column('SELECT closed_by FROM refunds'));
    }

    public function testAPaymentThatWentToCreditIsRefundedOnlyThroughTheGatewayWithoutACreditNote(): void
    {
        $this->paid('pay-key-00000000001', '4099260516');
        $second = $this->paid('pay-key-00000000002', '4099260517');
        self::assertSame(-self::TOTAL, $this->ledger->balance(LedgerAccount::CustomerCredit, Currency::NGN, self::ALICE));

        self::assertSame(RefundRefused::CREDIT_NOT_ALLOWED, $this->refusal(fn () => $this->request($second, 1_000, RefundDestination::Credit)));
        $outcome = $this->request($second, 1_000);

        self::assertSame(RefundState::Approved, $outcome->state);
        self::assertNull($outcome->creditNoteNumber);
        self::assertSame(0, self::rowCount('SELECT COUNT(*) FROM credit_notes'));
    }

    public function testCreditSpentOnAnotherInvoiceCannotAlsoBeRefunded(): void
    {
        // AR-4: the second payment went to credit, and the credit then paid a renewal.
        $this->paid('pay-key-00000000001', '4099260516');
        $second = $this->paid('pay-key-00000000002', '4099260517');
        $credit = $this->accountCredit();
        $renewal = $this->placeAnother('order-key-000000002');
        self::assertNotNull($credit->payOrder(self::ALICE, $renewal, $this->now));

        self::assertSame(RefundRefused::EXCEEDS_CREDIT, $this->refusal(fn () => $this->request($second, 1_000)));
        self::assertSame(0, self::rowCount('SELECT COUNT(*) FROM refunds'));
        self::assertSame([], $this->ledger->verify()->problems);
    }

    public function testARefundWaitingToBePaidOutHoldsItsCreditBack(): void
    {
        // AR-2: a gateway refund of credit takes that credit when it pays out, so it is not spendable meanwhile.
        $this->paid('pay-key-00000000001', '4099260516');
        $second = $this->paid('pay-key-00000000002', '4099260517');
        self::assertSame(RefundState::Approved, $this->request($second, 1_000)->state);
        $credit = $this->accountCredit();

        self::assertSame(self::TOTAL - 1_000, $credit->available(self::ALICE, Currency::NGN));
        $renewal = $this->placeAnother('order-key-000000002');
        self::assertNull($credit->payOrder(self::ALICE, $renewal, $this->now));
        self::assertSame('pending_payment', self::column("SELECT status FROM orders WHERE id = '{$renewal}'"));
    }

    private function accountCredit(): MysqlAccountCredit
    {
        $container = AppFactory::create(self::basePath())->container();

        $connection = Resolve::get($container, Connection::class);
        $repository = Resolve::get($container, Repository::class);
        $transactions = Resolve::get($container, TransactionManager::class);

        // The ledger shares this container's connection, so its posting runs inside the same transaction as the account lock.
        return new MysqlAccountCredit($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions));
    }

    /** A second ₦1,075,000 order for Alice, unpaid. */
    private function placeAnother(string $key): string
    {
        $container = AppFactory::create(self::basePath())->container();
        $orderId = bin2hex(random_bytes(16));
        $connection = Resolve::get($container, Connection::class);
        $repository = Resolve::get($container, Repository::class);
        $transactions = Resolve::get($container, TransactionManager::class);
        (new MysqlOrderStore($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions)))->place(new NewOrder(
            $orderId,
            bin2hex(random_bytes(16)),
            self::ALICE,
            self::ALICE_ID,
            Currency::NGN,
            new TaxRate('NG', 'VAT', new BasisPoints(750)),
            BillingDetails::fromInput([
                'full_name' => 'Alice Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
            ]),
            'NG',
            false,
            '2026-10-01',
            $key,
            hash('sha256', $key),
            $this->now,
            $this->now->modify('+72 hours'),
            [new NewOrderLine('paxofi-second.com', 100_000_000, 7_500_000, self::TOTAL, 'domainnameapi', 1000, 'USD', str_repeat('f', 32))],
        ));

        return $orderId;
    }

    public function testOnlySettledPaymentsCanBeRefunded(): void
    {
        $attempt = new NewPaymentAttempt(
            bin2hex(random_bytes(16)), PaymentReference::generate($this->now), self::ALICE, $this->invoiceId, self::ALICE_ID, Gateway::Paystack,
            Money::of(self::TOTAL, 'NGN'), 'pay-key-00000000003', hash('sha256', 'pay-key-00000000003'), $this->now,
        );
        $this->attempts->create($attempt);

        self::assertSame(RefundRefused::NOT_REFUNDABLE, $this->refusal(fn () => $this->request($attempt->reference, 1_000)));
        self::assertSame(RefundRefused::NOT_FOUND, $this->refusal(fn () => $this->request(PaymentReference::generate($this->now), 1_000)));
        self::assertSame(RefundRefused::NOT_FOUND, $this->refusal(fn () => $this->refunds->approve(str_repeat('0', 32), self::CHIKA, $this->now)));
    }

    public function testCreditNotesAreNumberedWithoutGapsAndAddUpToTheInvoice(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        foreach ([33_333_333, 33_333_333, self::TOTAL - 66_666_666] as $amount) {
            // The first is within the threshold; the next two take the payment's total past it and need Chika.
            $outcome = $this->request($payment, $amount, RefundDestination::Credit);
            if ($outcome->state === RefundState::PendingApproval) {
                $this->refunds->approve($outcome->refundId, self::CHIKA, $this->now);
            }
        }

        self::assertSame(['CN-2026-000001', 'CN-2026-000002', 'CN-2026-000003'], self::columnList('SELECT number FROM credit_notes ORDER BY number'));
        self::assertEquals(self::TOTAL, self::column('SELECT SUM(total_minor) FROM credit_notes'));
        self::assertEquals(7_500_000, self::column('SELECT SUM(tax_minor) FROM credit_notes'));
        self::assertSame('refunded', self::column("SELECT status FROM invoices WHERE id = '{$this->invoiceId}'"));
        self::assertSame([], $this->ledger->verify()->problems);
    }

    public function testTheListShowsNamesAndTheCreditNote(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $this->request($payment, 1_000);
        $pending = $this->request($payment, self::TOTAL - 1_000);

        $all = $this->refunds->list(null, 50);
        self::assertCount(2, $all);
        $pendingRows = $this->refunds->list(RefundState::PendingApproval, 50);
        self::assertSame([$pending->refundId], array_column($pendingRows, 'id'));
        self::assertSame('Bola', $pendingRows[0]['requested_by_name']);
        self::assertSame('internal note', $pendingRows[0]['note']);
        $approved = $this->refunds->list(RefundState::Approved, 50);
        self::assertSame('CN-2026-000001', $approved[0]['credit_note_number']);
        self::assertSame(['invoice_number' => self::column("SELECT number FROM invoices WHERE id = '{$this->invoiceId}'"), 'order_number' => self::column("SELECT number FROM orders WHERE id = '{$this->orderId}'"), 'owner_email' => 'alice@example.test', 'owner_name' => 'Alice'], $this->refunds->noticeDetails($pending->refundId));
    }

    public function testCreditNoteAmountsMustAddUp(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $this->request($payment, 1_000);

        $this->expectException(PDOException::class);
        self::pdo()->exec('UPDATE credit_notes SET total_minor = 0');
    }

    public function testAPayoutIsClaimedOnceAndCompletedOnceWithTheLedgerEntry(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $refund = $this->request($payment, 10_750_000);
        self::assertSame([$refund->refundId], $this->refunds->dueForSubmission(5));

        $payout = $this->refunds->claim($refund->refundId, $this->now, $this->now->modify('+120 seconds'));
        self::assertNotNull($payout);
        self::assertSame('4099260516', $payout->gatewayTransactionId);
        self::assertSame(10_750_000, $payout->amount->minorUnits);
        self::assertSame(['submitted', '1', '0'], array_values(self::row("SELECT state, payout_tries, checks FROM refunds WHERE id = '{$refund->refundId}'")));
        self::assertNull($this->refunds->claim($refund->refundId, $this->now, $this->now->modify('+120 seconds')), 'PY-27: one submission');
        self::assertSame([], $this->refunds->dueForSubmission(5));

        $this->refunds->recordGatewayId($refund->refundId, '3018284');
        self::assertSame([], $this->refunds->dueForCheck($this->now->modify('+119 seconds'), 20), 'not due before the first check');
        $due = $this->refunds->dueForCheck($this->now->modify('+120 seconds'), 20);
        self::assertCount(1, $due);
        self::assertSame('3018284', $due[0]->gatewayRefundId);

        $this->refunds->reschedule($refund->refundId, 1, $this->now->modify('+600 seconds'));
        $this->refunds->reschedule($refund->refundId, 1, $this->now->modify('+9 days'));
        self::assertSame(['1', '2026-12-08 10:10:00.000000'], array_values(self::row("SELECT checks, next_check_at FROM refunds WHERE id = '{$refund->refundId}'")), 'a stale reschedule changes nothing');

        $completed = $this->refunds->complete($refund->refundId, $this->now->modify('+10 minutes'));
        self::assertNotNull($completed);
        self::assertSame(RefundState::Completed, $completed->state);
        self::assertNull($this->refunds->complete($refund->refundId, $this->now->modify('+11 minutes')), 'completed once');
        self::assertSame('partially_refunded', self::column('SELECT state FROM payment_attempts'));
        self::assertSame(0, $this->ledger->balance(LedgerAccount::CustomerCredit, Currency::NGN, self::ALICE), 'the credit the refund created is paid out');
        self::assertSame(1, self::rowCount("SELECT COUNT(*) FROM refunds WHERE state = 'completed' AND next_check_at IS NULL AND completed_at IS NOT NULL"));
        self::assertSame([], $this->ledger->verify()->problems);
    }

    public function testAFullPayoutMarksTheAttemptRefunded(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $refund = $this->request($payment, self::TOTAL);
        $this->refunds->approve($refund->refundId, self::CHIKA, $this->now);
        self::assertNotNull($this->refunds->claim($refund->refundId, $this->now, $this->now->modify('+120 seconds')));
        self::assertNotNull($this->refunds->complete($refund->refundId, $this->now));

        self::assertSame('refunded', self::column('SELECT state FROM payment_attempts'));
        self::assertSame([], $this->ledger->verify()->problems);
    }

    public function testAFailedPayoutStillCountsAndIsRetriedAtMostThreeTimes(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $refund = $this->request($payment, 10_750_000);
        self::assertSame(RefundRefused::NOT_RETRYABLE, $this->refusal(fn () => $this->refunds->retry($refund->refundId, $this->now)));

        for ($try = 1; $try <= 3; ++$try) {
            self::assertNotNull($this->refunds->claim($refund->refundId, $this->now, $this->now->modify('+120 seconds')), "try {$try}");
            $failed = $this->refunds->fail($refund->refundId, 'gateway_refused', $this->now);
            self::assertNotNull($failed);
            self::assertSame(RefundState::Failed, $failed->state);
            self::assertSame(
                RefundRefused::EXCEEDS_REFUNDABLE,
                $this->refusal(fn () => $this->request($payment, self::TOTAL - 10_750_000 + 1)),
                'a failed payout still holds its amount (PY-31)',
            );
            if ($try < 3) {
                self::assertSame(RefundState::Approved, $this->refunds->retry($refund->refundId, $this->now)->state);
                self::assertNull(self::column("SELECT failure_reason FROM refunds WHERE id = '{$refund->refundId}'"));
            }
        }

        self::assertSame(RefundRefused::TRIES_EXHAUSTED, $this->refusal(fn () => $this->refunds->retry($refund->refundId, $this->now)));
        self::assertNull($this->refunds->fail($refund->refundId, 'gateway_refused', $this->now), 'failed only once');
        self::assertSame('succeeded', self::column('SELECT state FROM payment_attempts'));
        self::assertSame(-10_750_000, $this->ledger->balance(LedgerAccount::CustomerCredit, Currency::NGN, self::ALICE), 'nothing paid out, the credit stays');
    }

    /** A refund whose last check has passed with no answer (PS-2). */
    private function unanswered(): \PaxofiCloud\Application\Payments\RefundOutcome
    {
        $refund = $this->request($this->paid('pay-key-00000000001', '4099260516'), 10_750_000);
        self::assertNotNull($this->refunds->claim($refund->refundId, $this->now, $this->now->modify('+120 seconds')));
        self::assertSame(RefundRefused::NOT_SETTLEABLE, $this->refusal(fn () => $this->refunds->settle($refund->refundId, true, self::BOLA, $this->now)), 'the checks have not ended');
        self::assertNotNull($this->refunds->endChecks($refund->refundId, $this->now->modify('+30 days')));
        self::assertNull($this->refunds->endChecks($refund->refundId, $this->now->modify('+31 days')), 'told once');

        return $refund;
    }

    private function spendable(): int
    {
        return (new CreditAvailability(Resolve::get(AppFactory::create(self::basePath())->container(), Repository::class)))->available(self::ALICE, Currency::NGN);
    }

    /** PS-2. */
    public function testAnUnansweredRefundStaysHeldUntilTwoMembersSayItWasNotPaid(): void
    {
        $refund = $this->unanswered();
        self::assertSame(['submitted', null, '30'], array_values(self::row("SELECT state, next_check_at, checks FROM refunds WHERE id = '{$refund->refundId}'")));
        self::assertSame(0, $this->spendable(), 'held back');
        self::assertTrue($this->refunds->list(null, 10)[0]['needs_decision']);

        self::assertSame(RefundState::Submitted, $this->refunds->settle($refund->refundId, false, self::BOLA, $this->now)->state);
        self::assertSame(RefundRefused::OWN_ANSWER, $this->refusal(fn () => $this->refunds->settle($refund->refundId, false, self::BOLA, $this->now)));
        self::assertSame(0, $this->spendable(), 'one person changes nothing');
        self::assertSame(RefundState::Submitted, $this->refunds->settle($refund->refundId, true, self::CHIKA, $this->now)->state, 'a different answer waits for its own confirmation');
        self::assertSame(['paid', 'Chika'], [$this->refunds->list(null, 10)[0]['settle_answer'], $this->refunds->list(null, 10)[0]['settle_by_name']]);
        self::assertSame(RefundState::Submitted, $this->refunds->settle($refund->refundId, false, self::CHIKA, $this->now)->state, 'they may change their answer');
        self::assertSame(RefundState::Failed, $this->refunds->settle($refund->refundId, false, self::BOLA, $this->now)->state);

        self::assertSame(10_750_000, $this->spendable(), 'credit again');
        $row = $this->refunds->list(null, 10)[0];
        self::assertSame([false, 'staff_not_paid', 'Chika', 'Bola'], [$row['needs_decision'], $row['failure_reason'], $row['settle_by_name'], $row['settled_by_name']]);
        self::assertSame(RefundRefused::NOT_SETTLEABLE, $this->refusal(fn () => $this->refunds->settle($refund->refundId, true, self::CHIKA, $this->now)));

        // Sent again: a clean start, with nobody's old answer.
        $this->refunds->retry($refund->refundId, $this->now);
        self::assertNotNull($this->refunds->claim($refund->refundId, $this->now, $this->now->modify('+120 seconds')));
        self::assertSame([null, null, null, '0'], array_values(self::row("SELECT checks_ended_at, settle_answer, settled_by, checks FROM refunds WHERE id = '{$refund->refundId}'")));
    }

    /** PS-2. */
    public function testTwoMembersSayingItWasPaidBookTheRefundOnce(): void
    {
        $refund = $this->unanswered();
        $this->refunds->settle($refund->refundId, true, self::BOLA, $this->now);
        self::assertSame(RefundState::Completed, $this->refunds->settle($refund->refundId, true, self::CHIKA, $this->now)->state);

        self::assertNull($this->refunds->complete($refund->refundId, $this->now), 'a late answer from the gateway books nothing more');
        self::assertSame(0, $this->ledger->balance(LedgerAccount::CustomerCredit, Currency::NGN, self::ALICE));
        self::assertSame('partially_refunded', self::column('SELECT state FROM payment_attempts'));
        self::assertSame([], $this->ledger->verify()->problems);
    }

    /** PS-2: the table itself refuses one person deciding alone. */
    public function testTheTableRefusesOnePersonDecidingAlone(): void
    {
        $refund = $this->unanswered();
        $this->refunds->settle($refund->refundId, true, self::BOLA, $this->now);
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('chk_refunds_settle_two_people');
        self::pdo()->exec('UPDATE refunds SET settled_by = settle_by');
    }

    /** PS-2: failed here, completed at the gateway. */
    public function testAFailedRefundThatWasPaidIsHeldAgainAndBooked(): void
    {
        $refund = $this->request($this->paid('pay-key-00000000001', '4099260516'), 10_750_000);
        $container = AppFactory::create(self::basePath())->container();
        $external = new MysqlExternalRefundStore(Resolve::get($container, Connection::class), Resolve::get($container, Repository::class));
        self::assertFalse($external->reopenOurs($refund->refundId, '3018284', $this->now), 'not failed');
        self::assertNotNull($this->refunds->claim($refund->refundId, $this->now, $this->now->modify('+120 seconds')));
        self::assertNotNull($this->refunds->fail($refund->refundId, 'gateway_failed', $this->now));
        self::assertSame(10_750_000, $this->spendable());

        self::assertTrue($external->reopenOurs($refund->refundId, '3018284', $this->now->modify('+2 days')));
        self::assertFalse($external->reopenOurs($refund->refundId, '3018284', $this->now->modify('+2 days')), 'once');
        self::assertSame(0, $this->spendable(), 'held back at once');
        self::assertSame('3018284', $this->refunds->dueForCheck($this->now->modify('+2 days'), 5)[0]->gatewayRefundId ?? null);
        self::assertNotNull($this->refunds->complete($refund->refundId, $this->now->modify('+2 days')));
        self::assertSame([], $this->ledger->verify()->problems);
    }

    public function testOnlyApprovedGatewayRefundsAreClaimed(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $pending = $this->request($payment, self::TOTAL - 1_000);
        $credit = $this->request($payment, 1_000, RefundDestination::Credit);

        self::assertNull($this->refunds->claim($pending->refundId, $this->now, $this->now));
        self::assertNull($this->refunds->claim($credit->refundId, $this->now, $this->now));
        self::assertNull($this->refunds->claim(str_repeat('0', 32), $this->now, $this->now));
        self::assertSame([], $this->refunds->dueForSubmission(5));
    }

    public function testAPaymentWithoutATransactionIdFailsInsteadOfGuessing(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $refund = $this->request($payment, 10_750_000);
        self::pdo()->exec('UPDATE payment_attempts SET gateway_transaction_id = NULL');

        self::assertNull($this->refunds->claim($refund->refundId, $this->now, $this->now));
        self::assertSame(['failed', 'no_transaction', '0'], array_values(self::row("SELECT state, failure_reason, payout_tries FROM refunds WHERE id = '{$refund->refundId}'")));
    }

    public function testARefundEventBringsTheNextCheckForwardOnce(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $refund = $this->request($payment, 10_750_000);
        self::assertNotNull($this->refunds->claim($refund->refundId, $this->now, $this->now->modify('+1 hour')));
        $container = AppFactory::create(self::basePath())->container();
        $events = new MysqlGatewayEventStore(Resolve::get($container, Connection::class), Resolve::get($container, TransactionManager::class), Resolve::get($container, Repository::class));
        $at = $this->now->modify('+5 minutes');

        self::assertTrue($events->recordRefund(new RefundHint(Gateway::Paystack, 'refund.processed', $payment, null), str_repeat('a', 64), $at));
        self::assertSame('2026-12-08 10:05:00.000000', self::column("SELECT next_check_at FROM refunds WHERE id = '{$refund->refundId}'"));
        self::assertFalse($events->recordRefund(new RefundHint(Gateway::Paystack, 'refund.processed', $payment, null), str_repeat('a', 64), $at), 'a repeat is recorded once');
        self::assertTrue($events->recordRefund(new RefundHint(Gateway::Paystack, 'refund.processed', null, '4099260516'), str_repeat('b', 64), $at->modify('+1 minute')));
        self::assertSame('2026-12-08 10:05:00.000000', self::column("SELECT next_check_at FROM refunds WHERE id = '{$refund->refundId}'"), 'never pushed later');
        self::assertFalse($events->recordRefund(new RefundHint(Gateway::Paystack, 'refund.processed', PaymentReference::generate($this->now), null), str_repeat('c', 64), $at), 'unknown payment');
        self::assertFalse($events->recordRefund(new RefundHint(Gateway::Flutterwave, 'refund.processed', null, '4099260516'), str_repeat('d', 64), $at), 'another gateway');
        self::assertSame(2, self::rowCount("SELECT COUNT(*) FROM gateway_events WHERE event = 'refund.processed'"));
        self::assertNotNull($this->refunds->endChecks($refund->refundId, $at));
        self::assertTrue($events->recordRefund(new RefundHint(Gateway::Paystack, 'refund.late', $payment, null), str_repeat('e', 64), $at));
        self::assertSame('2026-12-08 10:05:00.000000', self::column("SELECT next_check_at FROM refunds WHERE id = '{$refund->refundId}'"), 'PS-2: a late event still brings a check');
        self::assertSame('submitted', self::column("SELECT state FROM refunds WHERE id = '{$refund->refundId}'"), 'an event never settles a refund (PY-30)');
    }

    /** Payments §13 (ER-1 to ER-6, PT-62, PT-64, PT-65). */
    public function testARefundMadeOutsideIsFoundCountedAndShown(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $container = AppFactory::create(self::basePath())->container();
        $connection = Resolve::get($container, Connection::class);
        $repository = Resolve::get($container, Repository::class);
        $events = new MysqlGatewayEventStore($connection, Resolve::get($container, TransactionManager::class), $repository);
        $store = new MysqlExternalRefundStore($connection, $repository);
        $at = $this->now->modify('+5 minutes');

        // ER-1: a refund webhook schedules one check per payment; a repeat or a second event keeps one row.
        $none = $store->dueChecks($at, 10);
        self::assertSame([], $none);
        self::assertTrue($events->recordRefund(new RefundHint(Gateway::Paystack, 'refund.pending', $payment, null), str_repeat('a', 64), $at));
        self::assertTrue($events->recordRefund(new RefundHint(Gateway::Paystack, 'refund.processed', $payment, null), str_repeat('b', 64), $at));
        self::assertSame(1, self::rowCount('SELECT COUNT(*) FROM external_refund_checks'));
        $due = $store->dueChecks($at, 10);
        self::assertCount(1, $due);
        $check = $due[0];
        self::assertSame(['4099260516', 'NGN', self::ALICE, $this->invoiceId, 0], [$check->gatewayTransactionId, $check->currency->value, $check->accountId, $check->invoiceId, $check->checksDone]);
        self::assertSame(self::column("SELECT number FROM invoices WHERE id = '{$this->invoiceId}'"), $check->invoiceNumber);

        // ER-3: recorded once; then only the status moves.
        $refund = new GatewayRefund('3018284', GatewayRefundStatus::Pending, '4099260516', Money::of(self::TOTAL - 1_000_000, 'NGN'));
        self::assertSame('new', $store->record($check, $refund, $at));
        self::assertSame('same', $store->record($check, $refund, $at));
        self::assertSame('changed', $store->record($check, new GatewayRefund('3018284', GatewayRefundStatus::Completed, '4099260516', Money::of(self::TOTAL - 1_000_000, 'NGN')), $at));
        self::assertSame(['completed', (string) (self::TOTAL - 1_000_000)], array_values(self::row('SELECT status, amount_minor FROM external_refunds')));

        // ER-5 (PT-64): it counts against what may still be refunded here.
        self::assertSame(RefundRefused::EXCEEDS_REFUNDABLE, $this->refusal(fn () => $this->request($payment, 1_000_001)));
        self::assertSame('pending_approval', $this->request($payment, 1_000_000)->state->value, 'the outside refund also counts toward the four-eyes total');

        // ER-6: shown on the order detail; the order is under "needs attention".
        $search = new MysqlAdminOrderSearch($repository);
        $detail = $search->detail($this->orderId);
        self::assertIsArray($detail);
        self::assertIsArray($detail['outside_refunds']);
        self::assertSame(
            [['payment_reference' => $payment->value, 'gateway' => 'paystack', 'gateway_refund_id' => '3018284', 'amount_minor' => self::TOTAL - 1_000_000, 'currency' => 'NGN', 'status' => 'completed', 'recorded_credit_note' => null, 'awaiting_approval' => false]],
            array_map(static fn (mixed $x): array => is_array($x) ? array_diff_key($x, ['first_seen_at' => 1]) : [], $detail['outside_refunds']),
        );
        self::assertIsArray($detail['attempts']);
        $attempt = $detail['attempts'][0] ?? null;
        self::assertIsArray($attempt);
        self::assertSame(0, $attempt['refundable_minor']);
        $attention = $search->search(\PaxofiCloud\Application\Orders\AdminOrderQuery::from(['attention' => '1']), 10);
        self::assertSame([$this->orderId], array_column($attention, 'id'));

        // Rescheduling and the once-a-day alert.
        $store->reschedule($check->attemptId, 1, null, 'found', null, $at);
        self::assertSame([], $store->dueChecks($at->modify('+1 year'), 10));
        self::assertTrue($store->claimUnverifiedAlert($check->attemptId, $at));
        self::assertFalse($store->claimUnverifiedAlert($check->attemptId, $at->modify('+23 hours')));
        self::assertTrue($store->claimUnverifiedAlert($check->attemptId, $at->modify('+25 hours')));
        try {
            self::pdo()->exec("UPDATE external_refunds SET status = 'refunded'");
            self::fail('the status is checked');
        } catch (PDOException $e) {
            self::assertSame(3819, $e->errorInfo[1] ?? null);
        }
    }

    /** An outside refund as the check would have found it. */
    private function outsideRefund(PaymentReference $payment, string $id, int $amount, GatewayRefundStatus $status): void
    {
        $container = AppFactory::create(self::basePath())->container();
        $connection = Resolve::get($container, Connection::class);
        $repository = Resolve::get($container, Repository::class);
        $events = new MysqlGatewayEventStore($connection, Resolve::get($container, TransactionManager::class), $repository);
        $store = new MysqlExternalRefundStore($connection, $repository);
        $events->recordRefund(new RefundHint(Gateway::Paystack, 'refund.processed', $payment, null), hash('sha256', $id), $this->now);
        $check = $store->dueChecks($this->now->modify('+5 minutes'), 10)[0] ?? self::fail('no check due');
        $store->record($check, new GatewayRefund($id, $status, '4099260516', Money::of($amount, 'NGN')), $this->now);
    }

    private function askToRecord(string $id): \PaxofiCloud\Application\Payments\RefundOutcome
    {
        return $this->refunds->recordExternal(bin2hex(random_bytes(16)), Gateway::Paystack, $id, RefundReason::CustomerRequest, 'made in the dashboard', self::BOLA, $this->now);
    }

    /** ER-11: asked by one member, approved by another. */
    private function recordOutside(string $id): \PaxofiCloud\Application\Payments\RefundOutcome
    {
        return $this->refunds->approve($this->askToRecord($id)->refundId, self::CHIKA, $this->now);
    }

    public function testARecordedOutsideRefundIsBookedOnceAndNeverPaidOutAgain(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $this->outsideRefund($payment, '3018284', self::TOTAL, GatewayRefundStatus::Completed);

        // ER-11: the request changes no books, needs a second person whatever the amount, and the requester cannot approve it.
        $asked = $this->askToRecord('3018284');
        self::assertSame(RefundState::PendingApproval, $asked->state);
        self::assertTrue($asked->needsApproval);
        self::assertSame(0, self::rowCount('SELECT COUNT(*) FROM credit_notes'));
        self::assertSame(['succeeded', null], array_values(self::row('SELECT a.state, x.recorded_at FROM payment_attempts a JOIN external_refunds x ON x.attempt_id = a.id')));
        self::assertSame(RefundRefused::OWN_REFUND, $this->refusal(fn () => $this->refunds->approve($asked->refundId, self::BOLA, $this->now)));
        self::assertSame(RefundRefused::NOT_RECORDABLE, $this->refusal(fn () => $this->askToRecord('3018284')), 'PT-78: claimed once');
        $search = new MysqlAdminOrderSearch(Resolve::get(AppFactory::create(self::basePath())->container(), Repository::class));
        $waiting = $search->detail($this->orderId);
        self::assertIsArray($waiting);
        self::assertIsArray($waiting['outside_refunds']);
        self::assertIsArray($waiting['outside_refunds'][0] ?? null);
        self::assertTrue($waiting['outside_refunds'][0]['awaiting_approval']);
        $listed = $this->refunds->list(RefundState::PendingApproval, 10)[0] ?? null;
        self::assertIsArray($listed);
        self::assertTrue($listed['outside'], 'the Refunds page says what the approver is booking');

        $outcome = $this->refunds->approve($asked->refundId, self::CHIKA, $this->now);

        // ER-12: completed by the approval, with the gateway's ID, a credit note and the order cancelled.
        self::assertSame(RefundState::Completed, $outcome->state);
        self::assertSame(self::TOTAL, $outcome->amount->minorUnits);
        self::assertNotNull($outcome->creditNoteNumber);
        self::assertTrue($outcome->orderCancelled);
        self::assertSame(['completed', '3018284', '0'], array_values(self::row("SELECT state, gateway_refund_id, payout_tries FROM refunds WHERE id = '{$outcome->refundId}'")));
        self::assertSame('refunded', self::column('SELECT state FROM payment_attempts'));
        self::assertSame('refunded', self::column("SELECT status FROM invoices WHERE id = '{$this->invoiceId}'"));
        self::assertSame('cancelled', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));
        self::assertSame(0, $this->ledger->balance(LedgerAccount::CustomerCredit, Currency::NGN, self::ALICE), 'the money went back through the gateway, not to credit');
        self::assertSame([], $this->ledger->verify()->problems);

        // PT-77: nothing for the payout worker.
        self::assertSame([], $this->refunds->dueForSubmission(5));
        self::assertNull($this->refunds->claim($outcome->refundId, $this->now, $this->now->modify('+120 seconds')));

        // ER-13, PT-78: linked once; a second try is refused and books nothing.
        self::assertSame($outcome->refundId, self::column('SELECT refund_id FROM external_refunds'));
        self::assertSame(RefundRefused::NOT_RECORDABLE, $this->refusal(fn () => $this->recordOutside('3018284')));
        self::assertSame(1, self::rowCount('SELECT COUNT(*) FROM refunds'));
        self::assertSame(1, self::rowCount('SELECT COUNT(*) FROM credit_notes'));

        // ER-10: the list marker and "needs attention" are for unrecorded ones only; the detail names the credit note.
        $row = $search->search(\PaxofiCloud\Application\Orders\AdminOrderQuery::from([]), 10)[0] ?? null;
        self::assertIsArray($row);
        self::assertFalse($row['outside_refund']);
        self::assertSame([], $search->search(\PaxofiCloud\Application\Orders\AdminOrderQuery::from(['attention' => '1']), 10));
        $detail = $search->detail($this->orderId);
        self::assertIsArray($detail);
        self::assertIsArray($detail['outside_refunds']);
        $outside = $detail['outside_refunds'][0] ?? null;
        self::assertIsArray($outside);
        self::assertSame($outcome->creditNoteNumber, $outside['recorded_credit_note']);
        self::assertFalse($outside['awaiting_approval']);
    }

    public function testARejectedRecordingFreesTheOutsideRefundAndItStillCounts(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $this->outsideRefund($payment, '3018284', 1_000_000, GatewayRefundStatus::Completed);

        $asked = $this->askToRecord('3018284');
        // While it waits, the pending refund counts in its place: still 1,000,000 used, not 2,000,000.
        self::assertSame(RefundRefused::EXCEEDS_REFUNDABLE, $this->refusal(fn () => $this->request($payment, self::TOTAL - 1_000_000 + 1)));
        $this->refunds->reject($asked->refundId, self::CHIKA, $this->now);

        self::assertNull(self::column('SELECT refund_id FROM external_refunds'));
        self::assertSame(RefundRefused::EXCEEDS_REFUNDABLE, $this->refusal(fn () => $this->request($payment, self::TOTAL - 1_000_000 + 1)), 'ER-5: the outside refund counts again');
        self::assertSame(RefundState::PendingApproval, $this->askToRecord('3018284')->state, 'and can be asked for again');
        self::assertSame(0, self::rowCount('SELECT COUNT(*) FROM credit_notes'));
    }

    public function testAPartOutsideRefundIsCountedOnceAfterItIsRecorded(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $this->outsideRefund($payment, '3018284', 1_000_000, GatewayRefundStatus::Completed);
        $search = new MysqlAdminOrderSearch(Resolve::get(AppFactory::create(self::basePath())->container(), Repository::class));
        $row = $search->search(\PaxofiCloud\Application\Orders\AdminOrderQuery::from([]), 10)[0] ?? null;
        self::assertIsArray($row);
        self::assertTrue($row['outside_refund'], 'ER-10: marked on the list until recorded');

        $outcome = $this->recordOutside('3018284');

        self::assertFalse($outcome->orderCancelled);
        self::assertSame('partially_refunded', self::column('SELECT state FROM payment_attempts'));
        // PT-78: the recorded row is not counted a second time.
        self::assertSame(RefundRefused::EXCEEDS_REFUNDABLE, $this->refusal(fn () => $this->request($payment, self::TOTAL - 1_000_000 + 1)));
        self::assertSame('pending_approval', $this->request($payment, self::TOTAL - 1_000_000)->state->value);
        self::assertSame([], $this->ledger->verify()->problems);
    }

    public function testOnlyACompletedOutsideRefundCanBeRecorded(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $this->outsideRefund($payment, '3018284', 1_000_000, GatewayRefundStatus::Pending);

        self::assertSame(RefundRefused::NOT_RECORDABLE, $this->refusal(fn () => $this->askToRecord('3018284')), 'PT-80');
        self::assertSame(RefundRefused::NOT_FOUND, $this->refusal(fn () => $this->askToRecord('9999999')));
        self::assertSame(0, self::rowCount('SELECT COUNT(*) FROM refunds'));
        try {
            self::pdo()->exec('UPDATE external_refunds SET recorded_at = NOW(6)');
            self::fail('only a completed outside refund can be linked');
        } catch (PDOException $e) {
            self::assertSame(3819, $e->errorInfo[1] ?? null);
        }
    }

    public function testACheckCanBeAskedForAndItsOutcomeIsKept(): void
    {
        $payment = $this->paid('pay-key-00000000002', '4099260517');
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $store = new MysqlExternalRefundStore(Resolve::get($container, Connection::class), $repository);
        $at = $this->now->modify('+5 minutes');

        // ER-7: only a known, settled payment with a gateway transaction qualifies; a request inserts one due row.
        self::assertSame('not_found', $store->requestCheck('PXC-01JF0000000000000000000000', $at)['outcome']);
        $queued = $store->requestCheck($payment->value, $at);
        self::assertSame(['queued', self::ALICE], [$queued['outcome'], $queued['account_id']]);
        $store->requestCheck($payment->value, $at);
        self::assertSame(1, self::rowCount('SELECT COUNT(*) FROM external_refund_checks'));
        $due = $store->dueChecks($at, 10);
        self::assertCount(1, $due);
        self::assertSame(0, $due[0]->checksDone);

        // ER-8: the worker keeps the outcome; a bad reason code is not stored.
        $store->reschedule($due[0]->attemptId, 1, null, 'failed', 'Not A Code!', $at);
        self::assertSame(['failed', null, '0'], array_values(self::row('SELECT last_result, last_error, due_at IS NOT NULL FROM external_refund_checks')));
        $store->reschedule($due[0]->attemptId, 1, null, 'failed', 'transport', $at);
        self::assertSame('transport', self::column('SELECT last_error FROM external_refund_checks'));

        // A request made while a check ran keeps the row due.
        $store->requestCheck($payment->value, $at->modify('+2 minutes'));
        $store->reschedule($due[0]->attemptId, 2, null, 'none', null, $at->modify('+1 minute'));
        self::assertCount(1, $store->dueChecks($at->modify('+3 minutes'), 10));

        // The order detail shows it.
        $detail = (new MysqlAdminOrderSearch($repository))->detail($this->orderId);
        self::assertIsArray($detail);
        self::assertIsArray($detail['attempts']);
        $attempt = $detail['attempts'][0] ?? null;
        self::assertIsArray($attempt);
        self::assertIsArray($attempt['refund_check']);
        self::assertSame([true, 'none', null], [$attempt['refund_check']['queued'], $attempt['refund_check']['last_result'], $attempt['refund_check']['last_error']]);

        try {
            self::pdo()->exec("UPDATE external_refund_checks SET last_result = 'maybe'");
            self::fail('the result is checked');
        } catch (PDOException $e) {
            self::assertSame(3819, $e->errorInfo[1] ?? null);
        }
    }

    public function testWebhooksReceivedAreKeptPerGateway(): void
    {
        $container = AppFactory::create(self::basePath())->container();
        $status = new MysqlWebhookStatusStore(Resolve::get($container, Connection::class), Resolve::get($container, Repository::class));
        $at = $this->now;

        self::assertSame([null, null], [$status->all()[0]['last_genuine_at'], $status->all()[0]['last_rejected_at']]);
        $status->genuine(Gateway::Paystack, 'refund.processed', $at);
        $status->genuine(Gateway::Paystack, null, $at->modify('+1 minute'));
        $status->rejected(Gateway::Paystack, 'signature_invalid', $at->modify('+2 minutes'));
        $status->rejected(Gateway::Flutterwave, '<script>', $at);

        $all = $status->all();
        self::assertSame(['paystack', 'flutterwave'], array_column($all, 'gateway'));
        self::assertSame([null, 'signature_invalid'], [$all[0]['last_genuine_event'], $all[0]['last_rejected_reason']]);
        self::assertSame($at->modify('+1 minute')->format('Y-m-d H:i'), $all[0]['last_genuine_at']?->format('Y-m-d H:i'));
        self::assertSame('other', $all[1]['last_rejected_reason'], 'PT-72: only our own codes are stored');
        self::assertSame(2, self::rowCount('SELECT COUNT(*) FROM gateway_webhook_status'));
    }

    public function testTheTableRefusesAnUnscheduledSubmissionOrAFourthTry(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $refund = $this->request($payment, 10_750_000);
        self::assertNotNull($this->refunds->claim($refund->refundId, $this->now, $this->now));

        foreach (['UPDATE refunds SET next_check_at = NULL', 'UPDATE refunds SET payout_tries = 4', 'UPDATE refunds SET checks = 31', 'UPDATE refunds SET settle_answer = \'paid\''] as $sql) {
            try {
                self::pdo()->exec($sql);
                self::fail("Expected the table to refuse: {$sql}");
            } catch (PDOException $e) {
                self::assertSame(3819, $e->errorInfo[1] ?? null, $sql);
            }
        }
    }

    public function testTheOrderDetailShowsRefundsAndWhatIsLeftToRefund(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $small = $this->request($payment, 10_750_000);
        $failed = $this->request($payment, 1_000_000);
        self::assertNotNull($this->refunds->claim($failed->refundId, $this->now, $this->now));
        self::assertNotNull($this->refunds->fail($failed->refundId, 'gateway_refused', $this->now));
        $cancelled = $this->request($payment, self::TOTAL - 11_750_000);
        $this->refunds->cancel($cancelled->refundId, self::BOLA, false, $this->now);
        $search = new MysqlAdminOrderSearch(Resolve::get(AppFactory::create(self::basePath())->container(), Repository::class));

        $detail = $search->detail($this->orderId);

        self::assertIsArray($detail);
        self::assertIsArray($detail['attempts']);
        $attempt = $detail['attempts'][0] ?? null;
        self::assertIsArray($attempt);
        self::assertSame(self::TOTAL - 11_750_000, $attempt['refundable_minor'], 'failed counts, cancelled does not');
        self::assertIsArray($detail['refunds']);
        self::assertCount(3, $detail['refunds']);
        $byId = [];
        foreach ($detail['refunds'] as $row) {
            self::assertIsArray($row);
            self::assertIsString($row['id']);
            $byId[$row['id']] = $row;
        }
        self::assertSame(['approved', 'CN-2026-000001'], [$byId[$small->refundId]['state'], $byId[$small->refundId]['credit_note_number']]);
        self::assertSame(['failed', 'gateway_refused'], [$byId[$failed->refundId]['state'], $byId[$failed->refundId]['failure_reason']]);
        self::assertSame('cancelled', $byId[$cancelled->refundId]['state']);
        self::assertSame(
            ['id', 'payment_reference', 'state', 'destination', 'reason', 'amount_minor', 'currency', 'credit_note_id', 'credit_note_number', 'failure_reason', 'requested_at', 'completed_at', 'automatic'],
            array_keys($byId[$small->refundId]),
            'an allow-list: never the internal note',
        );

        // G3 demo 2: the list flags the failed payout, and the order needs attention.
        $row = $search->search(\PaxofiCloud\Application\Orders\AdminOrderQuery::from([]), 10)[0] ?? null;
        self::assertIsArray($row);
        self::assertTrue($row['refund_failed']);
        self::assertCount(1, $search->search(\PaxofiCloud\Application\Orders\AdminOrderQuery::from(['attention' => '1']), 10));
    }

    /** INV-005 (PD-2, PD-5, PT-57): the PDF's data comes from the stored invoice, payment and credit notes, scoped by account. */
    public function testTheInvoiceDocumentIsTheStoredInvoiceWithItsPaymentAndCreditNotes(): void
    {
        $documents = new MysqlInvoiceDocumentStore(Resolve::get(AppFactory::create(self::basePath())->container(), Repository::class));
        $unpaid = $documents->invoiceForOrder($this->orderId, self::ALICE);
        self::assertNotNull($unpaid);
        self::assertSame(['unpaid', null, []], [$unpaid->status, $unpaid->payment, $unpaid->creditNoteNumbers]);

        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $small = $this->request($payment, 10_750_000);

        $invoice = $documents->invoiceForOrder($this->orderId, self::ALICE);
        self::assertNotNull($invoice);
        self::assertSame($this->invoiceId, $invoice->id);
        self::assertSame([self::TOTAL, 100_000_000, 7_500_000, 'VAT', 750, 'NG'], [$invoice->totalMinor, $invoice->subtotalMinor, $invoice->taxMinor, $invoice->taxName, $invoice->taxRateBp, $invoice->taxCountry]);
        self::assertSame(self::TOTAL, array_sum(array_map(static fn ($l): int => $l->totalMinor, $invoice->lines)));
        self::assertSame(['Alice Test', '1 Test Street', 'Ikeja', 'NG'], [$invoice->billTo->name, $invoice->billTo->line1, $invoice->billTo->city, $invoice->billTo->country]);
        self::assertNotNull($invoice->payment);
        self::assertSame(['paystack', $payment->value], [$invoice->payment->gateway, $invoice->payment->reference]);
        self::assertSame(['CN-2026-000001'], $invoice->creditNoteNumbers);
        self::assertEquals($invoice, $documents->invoiceForOrder($this->orderId, null), 'staff see the same document');

        $creditNoteId = self::column("SELECT id FROM credit_notes WHERE refund_id = '{$small->refundId}'");
        self::assertIsString($creditNoteId);
        $note = $documents->creditNote($creditNoteId, self::ALICE);
        self::assertNotNull($note);
        self::assertSame(['CN-2026-000001', $invoice->number, 10_000_000, 750_000, 0, 10_750_000, 'Customer request', 'gateway'], [$note->number, $note->invoiceNumber, $note->netMinor, $note->taxMinor, $note->surchargeMinor, $note->totalMinor, $note->reasonLabel, $note->destination]);
        self::assertSame('Alice Test', $note->billTo->name);

        // The customer's invoice JSON lists the credit note for download.
        $container = AppFactory::create(self::basePath())->container();
        $store = new MysqlOrderStore(Resolve::get($container, Connection::class), Resolve::get($container, Repository::class), Resolve::get($container, TransactionManager::class), $this->ledger);
        $json = $store->invoiceForOrder(self::ALICE, $this->orderId);
        self::assertNotNull($json);
        self::assertSame([['id' => $creditNoteId, 'number' => 'CN-2026-000001', 'total' => 10_750_000]], array_map(static fn (array $c): array => ['id' => $c['id'], 'number' => $c['number'], 'total' => $c['total']], $json['credit_notes']));
    }

    public function testAnotherAccountOrADraftHasNoDocument(): void
    {
        $documents = new MysqlInvoiceDocumentStore(Resolve::get(AppFactory::create(self::basePath())->container(), Repository::class));
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $small = $this->request($payment, 10_750_000);
        $creditNoteId = self::column("SELECT id FROM credit_notes WHERE refund_id = '{$small->refundId}'");
        self::assertIsString($creditNoteId);
        $other = 'd1000000000000000000000000000009';

        self::assertNull($documents->invoiceForOrder($this->orderId, $other));
        self::assertNull($documents->creditNote($creditNoteId, $other));
        self::assertNull($documents->invoiceForOrder(str_repeat('0', 32), null));
        self::assertNull($documents->creditNote(str_repeat('0', 32), null));

        self::pdo()->exec("SET FOREIGN_KEY_CHECKS = 0");
        self::pdo()->exec("UPDATE invoices SET status = 'draft' WHERE id = '{$this->invoiceId}'");
        self::pdo()->exec("SET FOREIGN_KEY_CHECKS = 1");
        self::assertNull($documents->invoiceForOrder($this->orderId, self::ALICE), 'a draft is never a document (PD-9)');
    }

    public function testAnUnpaidPaymentHasNothingToRefund(): void
    {
        $search = new MysqlAdminOrderSearch(Resolve::get(AppFactory::create(self::basePath())->container(), Repository::class));
        $detail = $search->detail($this->orderId);

        self::assertIsArray($detail);
        self::assertSame([], $detail['refunds']);
        self::assertSame([], $detail['attempts']);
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

    /** @return array<string, mixed> */
    private static function row(string $sql): array
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return array_map(static fn (mixed $v): mixed => is_int($v) ? (string) $v : $v, $row);
    }

    /** @return list<mixed> */
    private static function columnList(string $sql): array
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return array_values($statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * PT-97: a refund store on its own connection, with another writer that
     * commits just before the first query containing `$before`.
     *
     * @param \Closure(): void $other
     */
    private function racingStore(string $before, \Closure $other): MysqlRefundStore
    {
        $container = AppFactory::create(self::basePath())->container();
        $connection = Resolve::get($container, Connection::class);
        $repository = Resolve::get($container, Repository::class);
        $transactions = Resolve::get($container, TransactionManager::class);

        return new MysqlRefundStore($connection, new InterleavingRepository($repository, $before, $other), $transactions, new MysqlLedger($connection, $repository, $transactions));
    }

    public function testCreditSpentWhileARefundWaitsForTheCreditLockIsNotRefundedToo(): void
    {
        $this->paid('pay-key-00000000001', '4099260516');
        $second = $this->paid('pay-key-00000000002', '4099260517');
        $renewal = $this->placeAnother('order-key-000000002');
        $racing = $this->racingStore('FROM accounts WHERE id = :id FOR UPDATE', function () use ($renewal): void {
            self::assertNotNull($this->accountCredit()->payOrder(self::ALICE, $renewal, $this->now));
        });

        self::assertSame(RefundRefused::EXCEEDS_CREDIT, $this->refusal(fn () => $racing->request(
            new NewRefund(bin2hex(random_bytes(16)), $second, 1_000, RefundDestination::Gateway, RefundReason::CustomerRequest, null, self::BOLA, $this->now),
        )));
        self::assertSame(0, self::rowCount('SELECT COUNT(*) FROM refunds'));
    }

    public function testCreditSpentWhileARetryIsLookedUpIsNotPaidOutToo(): void
    {
        $this->paid('pay-key-00000000001', '4099260516');
        $second = $this->paid('pay-key-00000000002', '4099260517');
        $refund = $this->request($second, 1_000);
        self::assertNotNull($this->refunds->claim($refund->refundId, $this->now, $this->now->modify('+120 seconds')));
        self::assertNotNull($this->refunds->fail($refund->refundId, 'gateway_refused', $this->now));
        $renewal = $this->placeAnother('order-key-000000002');
        $racing = $this->racingStore('FROM payment_attempts WHERE id = :id FOR UPDATE', function () use ($renewal): void {
            self::assertNotNull($this->accountCredit()->payOrder(self::ALICE, $renewal, $this->now));
        });

        self::assertSame(RefundRefused::EXCEEDS_CREDIT, $this->refusal(fn () => $racing->retry($refund->refundId, $this->now)));
        self::assertSame('failed', self::column("SELECT state FROM refunds WHERE id = '{$refund->refundId}'"));
    }

    public function testTwoApprovalsAtOnceStillFinishTheInvoice(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $first = $this->request($payment, 53_750_000);
        $second = $this->request($payment, 53_750_000);
        $racing = $this->racingStore('FROM payment_attempts WHERE id = :id FOR UPDATE', function () use ($first): void {
            $this->refunds->approve($first->refundId, self::CHIKA, $this->now);
        });

        $racing->approve($second->refundId, self::CHIKA, $this->now);

        self::assertSame('refunded', self::column("SELECT status FROM invoices WHERE id = '{$this->invoiceId}'"));
        self::assertSame((string) self::TOTAL, (string) self::rowCount('SELECT SUM(total_minor) FROM credit_notes'));
        self::assertSame('7500000', (string) self::rowCount('SELECT SUM(tax_minor) FROM credit_notes'), 'the tax adds up to the invoice');
    }

    public function testARefundMadeWhileAnOutsideOneIsBeingRecordedIsCounted(): void
    {
        $payment = $this->paid('pay-key-00000000001', '4099260516');
        $this->outsideRefund($payment, '3018284', 50_000_000, GatewayRefundStatus::Completed);
        // Another worker finds a second dashboard refund while the first is being recorded: together they are more than was paid.
        $racing = $this->racingStore('FROM payment_attempts WHERE id = :id FOR UPDATE', function (): void {
            self::pdo()->exec("INSERT INTO external_refunds (id, gateway, gateway_refund_id, attempt_id, account_id, invoice_id, amount_minor, currency, status, first_seen_at, last_seen_at)
                SELECT REPEAT('9', 32), gateway, '3018285', attempt_id, account_id, invoice_id, 57500001, currency, 'completed', first_seen_at, last_seen_at FROM external_refunds");
        });

        self::assertSame(RefundRefused::EXCEEDS_REFUNDABLE, $this->refusal(fn () => $racing->recordExternal(
            bin2hex(random_bytes(16)), Gateway::Paystack, '3018284', RefundReason::CustomerRequest, null, self::BOLA, $this->now,
        )));
    }
}
