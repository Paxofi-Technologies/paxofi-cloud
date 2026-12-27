<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Payments\CreditHoldRefused;
use PaxofiCloud\Application\Payments\GatewayRefund;
use PaxofiCloud\Application\Payments\GatewayRefundStatus;
use PaxofiCloud\Application\Payments\NewCreditTopUp;
use PaxofiCloud\Application\Payments\NewRefund;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Application\Payments\RefundOutcome;
use PaxofiCloud\Application\Payments\RefundRefused;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Ledger\LedgerAccount;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\RefundDestination;
use PaxofiCloud\Domain\Payments\RefundReason;
use PaxofiCloud\Domain\Payments\RefundState;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use PaxofiCloud\Infrastructure\Payments\MysqlCustomerCreditStore;
use PaxofiCloud\Infrastructure\Payments\MysqlExternalRefundStore;

/** Migration 0089 on MySQL 8.4: refunds of an unspent top-up and holds on credit (THREAT-MODEL-PAYMENTS.md TF-10, TF-11; PT-93, PT-95). */
final class CreditHoldIntegrationTest extends CreditIntegrationTestCase
{
    private const string BOLA = 'e1000000000000000000000000000001';
    private const string CHIKA = 'e1000000000000000000000000000002';

    private MysqlCustomerCreditStore $desk;
    private MysqlExternalRefundStore $outside;
    private MysqlOrderStore $orders;

    protected function setUp(): void
    {
        parent::setUp();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        $transactions = Resolve::get($container, TransactionManager::class);
        foreach ([[self::BOLA, 'bola@example.test', 'Bola'], [self::CHIKA, 'chika@example.test', 'Chika']] as [$id, $email, $name]) {
            self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, ?, ?, ?, 'active', NOW(6), ?)")
                ->execute([$id, $email, hash('sha256', $email), $name, random_bytes(32)]);
        }
        self::pdo()->prepare("INSERT INTO account_members (account_id, identity_id, role, created_at) VALUES (?, ?, 'owner', NOW(6))")->execute([self::ALICE, self::ALICE_ID]);
        $this->desk = new MysqlCustomerCreditStore($connection, $repository, $transactions);
        $this->outside = new MysqlExternalRefundStore($connection, $repository);
        $this->orders = new MysqlOrderStore($connection, $repository, $transactions, $this->ledger);
    }

    private function paidTopUp(int $amount = 1_000_000, int $fee = 0, string $tx = '9001'): NewCreditTopUp
    {
        $topUp = $this->pending($this->topUp($amount, $fee));
        self::assertSame('topped_up', $this->attempts->recordSuccess($topUp->attemptId, self::verified($topUp, $amount + $fee, tx: $tx), $this->now));

        return $topUp;
    }

    private function refund(NewCreditTopUp $topUp, int $amount, RefundDestination $destination = RefundDestination::Gateway): RefundOutcome
    {
        return $this->refunds->request(new NewRefund(bin2hex(random_bytes(16)), $topUp->reference, $amount, $destination, RefundReason::CustomerRequest, null, self::BOLA, $this->now));
    }

    private function refundRefusal(\Closure $action): string
    {
        try {
            $action();
        } catch (RefundRefused $e) {
            return $e->reason;
        }
        self::fail('Expected the refund to be refused.');
    }

    private function holdRefusal(\Closure $action): string
    {
        try {
            $action();
        } catch (CreditHoldRefused $e) {
            return $e->reason;
        }
        self::fail('Expected the hold to be refused.');
    }

    private function hold(string $by = self::BOLA): void
    {
        $this->desk->hold(bin2hex(random_bytes(16)), self::ALICE, $by, 'The bank took the payment back.', $this->now);
    }

    /** @return string an unpaid order for 5,000 naira */
    private function order(): string
    {
        $orderId = bin2hex(random_bytes(16));
        $this->orders->place(new NewOrder(
            $orderId, bin2hex(random_bytes(16)), self::ALICE, self::ALICE_ID, Currency::NGN, new TaxRate('NG', 'VAT', new BasisPoints(0)),
            BillingDetails::fromInput([
                'full_name' => 'Alice Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
            ]),
            'NG', false, '2026-10-01', 'order-key-' . $orderId, hash('sha256', $orderId), $this->now, $this->now->modify('+72 hours'),
            [new NewOrderLine('paxofi-test.com', 500_000, 0, 500_000, 'domainnameapi', 1000, 'USD', str_repeat('f', 32))],
        ));

        return $orderId;
    }

    public function testAnUnspentTopUpGoesBackToItsPaymentWithoutTheFee(): void
    {
        $topUp = $this->paidTopUp(1_000_000, 25_381);

        self::assertSame(RefundRefused::CREDIT_NOT_ALLOWED, $this->refundRefusal(fn () => $this->refund($topUp, 1_000_000, RefundDestination::Credit)), 'it is credit already');
        self::assertSame(RefundRefused::EXCEEDS_REFUNDABLE, $this->refundRefusal(fn () => $this->refund($topUp, 1_000_001)), 'the fee never became credit');
        $refund = $this->refund($topUp, 1_000_000);

        self::assertSame([RefundState::Approved, null, false], [$refund->state, $refund->creditNoteNumber, $refund->orderCancelled]);
        self::assertSame(0, $this->credited(), 'held back at once, so it cannot also be spent');
        self::assertSame(['PXT-2026-000001', null], [$this->refunds->noticeDetails($refund->refundId)['invoice_number'] ?? null, $this->refunds->noticeDetails($refund->refundId)['order_number'] ?? null]);
        $row = $this->refunds->list(null, 10)[0];
        self::assertSame(['PXT-2026-000001', null, null, null, false], [$row['topup_number'], $row['invoice_number'], $row['order_id'], $row['order_number'], $row['credit_on_hold']]);

        self::assertSame([$refund->refundId], $this->refunds->dueForSubmission(10));
        $payout = $this->refunds->claim($refund->refundId, $this->now, $this->now->modify('+1 minute'));
        self::assertNotNull($payout);
        self::assertSame([$topUp->reference->value, '9001', 1_000_000], [$payout->reference->value, $payout->gatewayTransactionId, $payout->amount->minorUnits]);
        self::assertNotNull($this->refunds->complete($refund->refundId, $this->now));

        self::assertSame(0, $this->ledger->balance(LedgerAccount::CustomerCredit, Currency::NGN, self::ALICE));
        self::assertSame('refunded', $this->attempts->find(self::ALICE, $topUp->attemptId)['state'] ?? null);
        self::assertSame(0, self::column('SELECT COUNT(*) FROM credit_notes'));
        self::assertSame([['added', 1_000_000]], array_map(static fn (array $r): array => [$r['state'], $r['refunded']], $this->topUps->recent(self::ALICE, 10)));
        self::assertSame(RefundRefused::NOT_REFUNDABLE, $this->refundRefusal(fn () => $this->refund($topUp, 1)));
    }

    public function testOnlyWhatIsUnspentCanGoBack(): void
    {
        $topUp = $this->paidTopUp();
        self::assertNotNull($this->credit->payOrder(self::ALICE, $this->order(), $this->now));

        self::assertSame(500_000, $this->desk->find('alice@example.test', 5, 10)[0]['top_ups'][0]['refundable']);
        self::assertSame(RefundRefused::EXCEEDS_CREDIT, $this->refundRefusal(fn () => $this->refund($topUp, 500_001)), 'PT-95');
        self::assertSame(RefundState::Approved, $this->refund($topUp, 500_000)->state);
        self::assertSame(0, $this->desk->find('alice@example.test', 5, 10)[0]['top_ups'][0]['refundable']);
    }

    public function testCreditOnHoldCannotBeSpentToppedUpOrRefunded(): void
    {
        $topUp = $this->paidTopUp(2_000_000);
        $waiting = $this->refund($topUp, 100_000);
        $order = $this->order();
        $open = $this->pending($this->topUp(300_000));
        $this->hold();

        self::assertSame(0, $this->credited());
        self::assertEquals([1_900_000, true], [$this->credit->standing(self::ALICE, Currency::NGN)->balance, $this->credit->standing(self::ALICE, Currency::NGN)->onHold], 'the customer still sees it');
        self::assertNull($this->credit->payOrder(self::ALICE, $order, $this->now), 'PT-93');
        self::assertSame(RefundRefused::CREDIT_ON_HOLD, $this->refundRefusal(fn () => $this->refund($topUp, 100_000)));
        self::assertSame(PaymentRefused::CREDIT_ON_HOLD, $this->refusal($this->topUp()));
        self::assertEquals([0, true], [$this->topUps->standing(self::ALICE, Currency::NGN, $this->now)->room, $this->topUps->standing(self::ALICE, Currency::NGN, $this->now)->onHold]);

        // A refund approved before the hold waits; a payment already started is still credited.
        self::assertSame([], $this->refunds->dueForSubmission(10));
        self::assertNull($this->refunds->claim($waiting->refundId, $this->now, $this->now->modify('+1 minute')));
        self::assertTrue($this->refunds->list(null, 10)[0]['credit_on_hold']);
        self::assertSame('topped_up', $this->attempts->recordSuccess($open->attemptId, self::verified($open, 300_000, tx: '9002'), $this->now));

        $this->desk->lift(self::ALICE, self::CHIKA, 'The bank decided for us.', $this->now->modify('+1 day'));

        self::assertSame(2_200_000, $this->credited());
        self::assertSame([$waiting->refundId], $this->refunds->dueForSubmission(10));
        self::assertNotNull($this->refunds->claim($waiting->refundId, $this->now, $this->now->modify('+1 minute')));
        self::assertNotNull($this->credit->payOrder(self::ALICE, $order, $this->now));
    }

    public function testAHoldIsLiftedByAnotherPersonAndKept(): void
    {
        self::assertSame(CreditHoldRefused::NOT_FOUND, $this->holdRefusal(fn () => $this->desk->hold(str_repeat('a', 32), str_repeat('0', 32), self::BOLA, 'x', $this->now)));
        self::assertSame(CreditHoldRefused::NOT_HELD, $this->holdRefusal(fn () => $this->desk->lift(self::ALICE, self::BOLA, 'x', $this->now)));
        $this->hold();
        self::assertSame(CreditHoldRefused::ALREADY_HELD, $this->holdRefusal(fn () => $this->hold(self::CHIKA)));
        self::assertSame(CreditHoldRefused::OWN_HOLD, $this->holdRefusal(fn () => $this->desk->lift(self::ALICE, self::BOLA, 'x', $this->now)));
        self::assertSame(['Bola', 'The bank took the payment back.'], [$this->desk->find(self::ALICE, 5, 10)[0]['hold']['held_by_name'] ?? null, $this->desk->find(self::ALICE, 5, 10)[0]['hold']['note'] ?? null]);

        $this->desk->lift(self::ALICE, self::CHIKA, 'Settled.', $this->now);
        $this->hold(self::CHIKA);

        self::assertSame(2, self::column('SELECT COUNT(*) FROM credit_holds'), 'a lifted hold stays on record');
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('chk_credit_holds_second_person');
        self::pdo()->exec("UPDATE credit_holds SET lifted_at = NOW(6), lifted_by = held_by, lift_note = 'x' WHERE lifted_at IS NULL");
    }

    /** ER-5, TF-10: money already returned from the gateway's dashboard is not credit any more, even before it is recorded. */
    public function testADashboardRefundTakesTheCreditAtOnceAndIsBookedOnce(): void
    {
        $topUp = $this->paidTopUp(1_000_000, 25_381);
        self::assertSame('queued', $this->outside->requestCheck($topUp->reference->value, $this->now)['outcome']);
        $check = $this->outside->dueChecks($this->now, 10)[0];
        self::assertSame([null, 'PXT-2026-000001'], [$check->invoiceId, $check->invoiceNumber]);
        self::assertSame('new', $this->outside->record($check, new GatewayRefund('3018284', GatewayRefundStatus::Completed, '9001', Money::of(1_025_381, 'NGN')), $this->now));

        self::assertSame(0, $this->credited());
        $shown = $this->desk->find($topUp->reference->value, 5, 10)[0]['top_ups'][0];
        self::assertSame([0, 0, ['3018284', false]], [$shown['refunded'], $shown['refundable'], [$shown['outside'][0]['gateway_refund_id'] ?? null, $shown['outside'][0]['awaiting_approval'] ?? null]]);
        $this->hold();
        $asked = $this->refunds->recordExternal(bin2hex(random_bytes(16)), Gateway::Paystack, '3018284', RefundReason::Other, null, self::BOLA, $this->now);
        self::assertSame(RefundState::PendingApproval, $asked->state);
        self::assertTrue($this->desk->find('pxt-2026-000001', 5, 10)[0]['top_ups'][0]['outside'][0]['awaiting_approval'] ?? null);

        $booked = $this->refunds->approve($asked->refundId, self::CHIKA, $this->now);

        self::assertSame([RefundState::Completed, null], [$booked->state, $booked->creditNoteNumber], 'the fee went back too, and a hold does not stop the books');
        self::assertSame([1_025_381, []], [$this->topUps->recent(self::ALICE, 10)[0]['refunded'], $this->desk->find(self::ALICE, 5, 10)[0]['top_ups'][0]['outside']]);
        self::assertSame('refunded', $this->attempts->find(self::ALICE, $topUp->attemptId)['state'] ?? null);
    }

    public function testStaffFindACustomerOnlyByAnExactMatch(): void
    {
        $topUp = $this->paidTopUp();

        foreach ([' ALICE@example.test', self::ALICE, 'pxt-2026-000001', $topUp->reference->value] as $text) {
            $found = $this->desk->find(trim($text), 5, 10);
            self::assertSame([[self::ALICE, 'Alice', 'alice@example.test', 'NGN', 1_000_000]], array_map(static fn (array $c): array => [$c['account_id'], $c['owner_name'], $c['owner_email'], $c['currency'], $c['credit']], $found), $text);
        }
        foreach (['alice', 'Test', 'alice@example', 'PXT-2026-00000', '%'] as $text) {
            self::assertSame([], $this->desk->find($text, 5, 10), $text);
        }
    }

    public function testOnlyAGatewayRefundMayHaveNoInvoice(): void
    {
        $refund = $this->refund($this->paidTopUp(), 100_000);

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('chk_refunds_subject');
        self::pdo()->prepare("UPDATE refunds SET destination = 'credit' WHERE id = ?")->execute([$refund->refundId]);
    }
}
