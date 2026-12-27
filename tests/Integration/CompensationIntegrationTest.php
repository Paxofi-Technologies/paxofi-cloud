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
use PaxofiCloud\Application\Payments\NewRefund;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\RefundRefused;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Billing\TaxRate;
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
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentAttemptStore;
use PaxofiCloud\Infrastructure\Payments\MysqlRefundStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningJobStore;
use PaxofiCloud\Tests\Support\InterleavingRepository;
use PDOException;

/**
 * Migration 0044 and MysqlRefundStore::compensate on MySQL 8.4
 * (THREAT-MODEL-PROVISIONING.md PV-33 to PV-40, PV-T21 to PV-T24;
 * THREAT-MODEL-PAYMENTS.md AC-1 to AC-4, PT-81, PT-82). The order has two
 * domain lines of ₦215,000 each (VAT included), paid through the real
 * payment store, so the whole order stays under the PY-23 threshold.
 */
final class CompensationIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string ALICE_ID = 'd2000000000000000000000000000001';
    private const string BOLA = 'b1000000000000000000000000000001';
    private const int LINE = 21_500_000;
    private const int TOTAL = 43_000_000;

    private MysqlProvisioningJobStore $jobs;
    private MysqlPaymentAttemptStore $attempts;
    private MysqlRefundStore $refunds;
    private Repository $repository;
    private string $orderId;
    private string $invoiceId;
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
        $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'Test')")->execute([self::ALICE]);
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'alice@example.test', ?, 'Alice', '+2348000000000', '\$argon2id\$v=19\$m=65536,t=4,p=1\$x\$y', 'active', 'v1', NOW(6), NOW(6))")
            ->execute([self::ALICE_ID, hash('sha256', 'alice@example.test')]);
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role, created_at) VALUES (?, ?, 'owner', NOW(6))")->execute([self::ALICE, self::ALICE_ID]);
        $pdo->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, 'bola@example.test', ?, 'Bola', 'active', NOW(6), ?)")
            ->execute([self::BOLA, hash('sha256', 'bola@example.test'), random_bytes(32)]);
        $details = BillingDetails::fromInput([
            'full_name' => 'Alice Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        (new MysqlBillingStore($connection, $repository))->save(self::ALICE, $details, Currency::NGN, new \DateTimeImmutable('2026-12-08 09:00:00 UTC'));
        $this->now = new \DateTimeImmutable('2026-12-08 10:00:00 UTC');
        $ledger = new MysqlLedger($connection, $repository, $transactions);
        $this->orderId = bin2hex(random_bytes(16));
        (new MysqlOrderStore($connection, $repository, $transactions, $ledger))->place(new NewOrder(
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
            [
                new NewOrderLine('paxofi-test.com', 20_000_000, 1_500_000, self::LINE, 'domainnameapi', 1000, 'USD', str_repeat('f', 32)),
                new NewOrderLine('paxofi-test.com.ng', 20_000_000, 1_500_000, self::LINE, 'go54', 300_000, 'NGN', str_repeat('f', 32)),
            ],
        ));
        $invoiceId = self::column("SELECT id FROM invoices WHERE order_id = '{$this->orderId}'");
        self::assertIsString($invoiceId);
        $this->invoiceId = $invoiceId;
        $this->attempts = new MysqlPaymentAttemptStore($connection, $repository, $transactions, $ledger);
        $this->refunds = new MysqlRefundStore($connection, $repository, $transactions, $ledger);
        $this->jobs = new MysqlProvisioningJobStore($connection, $repository, $transactions);
    }

    private function pay(): PaymentReference
    {
        $attempt = new NewPaymentAttempt(
            bin2hex(random_bytes(16)), PaymentReference::generate($this->now), self::ALICE, $this->invoiceId, self::ALICE_ID, Gateway::Paystack,
            Money::of(self::TOTAL, 'NGN'), 'pay-key-00000000001', hash('sha256', 'pay-key-00000000001'), $this->now,
        );
        self::assertTrue($this->attempts->create($attempt));
        self::assertTrue($this->attempts->markCheckoutReady($attempt->id, 'https://checkout.paystack.com/abc', $this->now, $this->now->modify('+120 seconds')));
        $this->attempts->recordSuccess($attempt->id, new GatewayVerification($attempt->reference, PaymentOutcome::Succeeded, Money::of(self::TOTAL, 'NGN'), '4099260516', $this->now, null), $this->now);

        return $attempt->reference;
    }

    /**
     * Pays, starts and finishes both jobs: the first with $first, the second with $second.
     */
    private function finish(JobState $first, JobState $second, string $code = 'registrar_refused'): void
    {
        $this->jobs->start($this->orderId, $this->now);
        $a = $this->jobs->claim([JobKind::DomainRegister], $this->now, 600);
        $b = $this->jobs->claim([JobKind::DomainRegister], $this->now, 600);
        self::assertNotNull($a);
        self::assertNotNull($b);
        foreach ([[$a, $first], [$b, $second]] as [$job, $state]) {
            self::assertTrue($this->jobs->finish($job, $state, $state === JobState::Succeeded ? null : $code, $state === JobState::Succeeded ? 'DNA-1' : null, false, null, $this->now));
        }
    }

    private function compensate(): Compensation
    {
        $result = $this->refunds->compensate($this->orderId, bin2hex(random_bytes(16)), $this->now);
        self::assertNotNull($result);

        return $result;
    }

    public function testAPartlyDeliveredOrderGetsTheFailedLineBackOnceWithItsVat(): void
    {
        // PV-33, PV-36, PV-37, PV-38; PV-T21, PV-T22.
        $this->pay();
        self::assertSame([], $this->refunds->dueForCompensation(5), 'a paid order is not due');
        $this->finish(JobState::Succeeded, JobState::Failed);
        self::assertSame('partially_fulfilled', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));
        self::assertSame([$this->orderId], $this->refunds->dueForCompensation(5));

        $result = $this->compensate();
        self::assertSame(CompensationOutcome::Requested, $result->outcome);
        self::assertTrue($result->created);
        $refund = $result->refund;
        self::assertNotNull($refund);
        self::assertSame([RefundState::Approved, false, self::LINE, RefundDestination::Gateway, RefundReason::ProvisioningFailed, null],
            [$refund->state, $refund->needsApproval, $refund->amount->minorUnits, $refund->destination, $refund->reason, $refund->requestedBy]);
        self::assertNotNull($refund->creditNoteNumber, 'approved at once with a credit note');
        self::assertSame('compensation', self::column("SELECT requested_via FROM refunds WHERE id = '{$refund->refundId}'"));
        self::assertSame('paid', self::column("SELECT status FROM invoices WHERE id = '{$this->invoiceId}'"), 'half the invoice is still owed for');
        self::assertSame('partially_fulfilled', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));
        self::assertSame([$refund->refundId], $this->refunds->dueForSubmission(50), 'the payout step sends it');

        // Once only: no longer due, and a second run writes nothing.
        self::assertSame([], $this->refunds->dueForCompensation(5));
        $again = $this->compensate();
        self::assertFalse($again->created);
        self::assertSame(1, self::rows("SELECT COUNT(*) FROM refunds WHERE invoice_id = '{$this->invoiceId}'"));

        $detail = (new MysqlAdminOrderSearch($this->repository))->detail($this->orderId);
        self::assertIsArray($detail);
        $compensation = $detail['compensation'];
        self::assertIsArray($compensation);
        self::assertSame(['requested', null, $refund->refundId, self::LINE, 'NGN'], [$compensation['outcome'], $compensation['code'], $compensation['refund_id'], $compensation['amount_minor'], $compensation['currency']]);
        self::assertIsArray($detail['refunds']);
        self::assertIsArray($detail['refunds'][0]);
        self::assertTrue($detail['refunds'][0]['automatic']);
    }

    public function testANothingDeliveredOrderGetsEverythingBackAndTheInvoiceIsRefunded(): void
    {
        $this->pay();
        $this->finish(JobState::Failed, JobState::Failed);
        self::assertSame('failed', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));

        $refund = $this->compensate()->refund;
        self::assertNotNull($refund);
        self::assertSame([RefundState::Approved, self::TOTAL], [$refund->state, $refund->amount->minorUnits]);
        self::assertTrue($refund->invoiceFullyCredited);
        self::assertSame('refunded', self::column("SELECT status FROM invoices WHERE id = '{$this->invoiceId}'"));
        self::assertSame('failed', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"), 'the order keeps its fulfilment status');
    }

    public function testAGivenUpLineAlwaysWaitsForAnApproverAndAnyApproverMayDecide(): void
    {
        // PV-37, PV-40, AC-2; PV-T23, PT-82.
        $this->pay();
        $this->jobs->start($this->orderId, $this->now);
        $a = $this->jobs->claim([JobKind::DomainRegister], $this->now, 600);
        $b = $this->jobs->claim([JobKind::DomainRegister], $this->now, 600);
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertTrue($this->jobs->finish($a, JobState::Succeeded, null, 'DNA-1', false, null, $this->now));
        self::assertTrue($this->jobs->finish($b, JobState::NeedsStaff, 'writes_disabled', null, false, null, $this->now));
        self::assertSame([], $this->refunds->dueForCompensation(5), 'an open job keeps the order unfinished');
        $this->jobs->staffAction($b->id, StaffJobAction::GiveUp, false, $this->now);

        $refund = $this->compensate()->refund;
        self::assertNotNull($refund);
        self::assertSame([RefundState::PendingApproval, true, self::LINE], [$refund->state, $refund->needsApproval, $refund->amount->minorUnits], 'below the threshold, still four-eyes');
        self::assertSame([], $this->refunds->dueForSubmission(50));

        $listed = array_values(array_filter($this->refunds->list(null, 50), static fn (array $r): bool => $r['id'] === $refund->refundId))[0];
        self::assertSame([null, MysqlRefundStore::AUTOMATIC_REQUESTER, true], [$listed['requested_by'], $listed['requested_by_name'], $listed['automatic']]);

        self::assertSame(RefundRefused::NOT_YOURS, self::refusal(fn () => $this->refunds->cancel($refund->refundId, self::BOLA, false, $this->now)), 'only an approver may cancel it');
        $approved = $this->refunds->approve($refund->refundId, self::BOLA, $this->now);
        self::assertSame(RefundState::Approved, $approved->state);
        self::assertSame(self::BOLA, self::column("SELECT approved_by FROM refunds WHERE id = '{$refund->refundId}'"));
    }

    public function testAnExistingRefundSendsTheOrderToStaffAndAFullRefundLeavesNothing(): void
    {
        // PV-35; PV-T21, PT-81.
        $payment = $this->pay();
        $this->finish(JobState::Succeeded, JobState::Failed);
        // Staff refunded something before the worker got to the order.
        $this->refunds->request(new NewRefund(bin2hex(random_bytes(16)), $payment, 1_000_000, RefundDestination::Gateway, RefundReason::Goodwill, null, self::BOLA, $this->now));

        $result = $this->compensate();
        self::assertSame([CompensationOutcome::NeedsStaff, Compensation::REFUND_EXISTS, null], [$result->outcome, $result->code, $result->refund]);
        self::assertSame(1, self::rows("SELECT COUNT(*) FROM refunds WHERE invoice_id = '{$this->invoiceId}'"), 'no refund was added');
        self::assertSame([], $this->refunds->dueForCompensation(5));
    }

    public function testARefundMadeWhileTheWorkerWaitsForTheLockIsCounted(): void
    {
        // PT-97: the staff refund commits just before the worker gets the payment's lock.
        $payment = $this->pay();
        $this->finish(JobState::Succeeded, JobState::Failed);
        $racing = $this->racingStore(function () use ($payment): void {
            $this->refunds->request(new NewRefund(bin2hex(random_bytes(16)), $payment, 1_000_000, RefundDestination::Gateway, RefundReason::Goodwill, null, self::BOLA, $this->now));
        });

        $result = $racing->compensate($this->orderId, bin2hex(random_bytes(16)), $this->now);

        self::assertNotNull($result);
        self::assertSame([CompensationOutcome::NeedsStaff, Compensation::REFUND_EXISTS, null], [$result->outcome, $result->code, $result->refund]);
        self::assertSame(1, self::rows("SELECT COUNT(*) FROM refunds WHERE invoice_id = '{$this->invoiceId}'"), 'no second refund');
    }

    public function testARefundMadeWhileAPlanChangeCreditWaitsForTheLockIsCounted(): void
    {
        $payment = $this->pay();
        $racing = $this->racingStore(function () use ($payment): void {
            $this->refunds->request(new NewRefund(bin2hex(random_bytes(16)), $payment, 1_000_000, RefundDestination::Gateway, RefundReason::Goodwill, null, self::BOLA, $this->now));
        });

        self::assertSame(RefundRefused::EXCEEDS_REFUNDABLE, self::refusal(
            fn () => $racing->creditPlanChange(bin2hex(random_bytes(16)), $this->invoiceId, self::TOTAL - 999_999, $this->now),
        ));
    }

    /** @param \Closure(): void $other another writer that commits just before the payment is locked */
    private function racingStore(\Closure $other): MysqlRefundStore
    {
        $container = AppFactory::create(self::basePath())->container();
        $connection = Resolve::get($container, Connection::class);
        $repository = Resolve::get($container, Repository::class);
        $transactions = Resolve::get($container, TransactionManager::class);

        return new MysqlRefundStore(
            $connection,
            new InterleavingRepository($repository, 'FROM payment_attempts WHERE id = :id FOR UPDATE', $other),
            $transactions,
            new MysqlLedger($connection, $repository, $transactions),
        );
    }

    public function testAPaymentRefundedInFullLeavesNothingToCompensate(): void
    {
        $payment = $this->pay();
        $this->finish(JobState::Failed, JobState::Failed);
        // Staff refunded it in full before the worker got to the order (above the threshold, so a second member approved).
        self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, 'chika@example.test', ?, 'Chika', 'active', NOW(6), ?)")
            ->execute([str_repeat('c', 32), hash('sha256', 'chika@example.test'), random_bytes(32)]);
        $full = $this->refunds->request(new NewRefund(bin2hex(random_bytes(16)), $payment, self::TOTAL, RefundDestination::Gateway, RefundReason::CustomerRequest, null, self::BOLA, $this->now));
        if ($full->state === RefundState::PendingApproval) {
            $this->refunds->approve($full->refundId, str_repeat('c', 32), $this->now);
        }

        $result = $this->compensate();
        self::assertSame([CompensationOutcome::NothingLeft, null], [$result->outcome, $result->refund]);
        self::assertSame('nothing_left', self::column("SELECT outcome FROM order_compensations WHERE order_id = '{$this->orderId}'"));
    }

    public function testAnOrderNotYetFinishedIsNotCompensated(): void
    {
        $this->pay();
        $this->jobs->start($this->orderId, $this->now);

        self::assertNull($this->refunds->compensate($this->orderId, bin2hex(random_bytes(16)), $this->now));
        self::assertSame(0, self::rows('SELECT COUNT(*) FROM order_compensations'));
    }

    public function testTheTableTiesTheRequesterToHowTheRefundWasAsked(): void
    {
        // AC-1: a staff refund names its requester; an automatic one names nobody.
        $payment = $this->pay();
        $refund = $this->refunds->request(new NewRefund(bin2hex(random_bytes(16)), $payment, 1_000_000, RefundDestination::Gateway, RefundReason::Goodwill, null, self::BOLA, $this->now));
        $this->expectException(PDOException::class);
        self::pdo()->exec("UPDATE refunds SET requested_via = 'compensation' WHERE id = '{$refund->refundId}'");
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
