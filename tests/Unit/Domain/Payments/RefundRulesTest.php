<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Payments;

use PaxofiCloud\Domain\Ledger\EntryKind;
use PaxofiCloud\Domain\Ledger\LedgerAccount;
use PaxofiCloud\Domain\Ledger\LedgerRuleBroken;
use PaxofiCloud\Domain\Ledger\Postings;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Orders\CreditNoteSplit;
use PaxofiCloud\Domain\Orders\DocumentNumber;
use PaxofiCloud\Domain\Orders\InvalidTransition;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\RefundPolicy;
use PaxofiCloud\Domain\Payments\RefundState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Refund money rules (THREAT-MODEL-PAYMENTS.md PY-22 to PY-25, PT-39, PT-40, PT-45). */
final class RefundRulesTest extends TestCase
{
    private const string CUSTOMER = 'a0000000000000000000000000000000';

    public function testFourEyesThresholdIsInclusiveOfTheLimit(): void
    {
        // ₦500,000 exactly needs one person; one kobo more needs two.
        self::assertFalse(RefundPolicy::needsApproval(Currency::NGN, 0, 50_000_000));
        self::assertTrue(RefundPolicy::needsApproval(Currency::NGN, 0, 50_000_001));
        self::assertFalse(RefundPolicy::needsApproval(Currency::USD, 0, 50_000));
        self::assertTrue(RefundPolicy::needsApproval(Currency::USD, 0, 50_001));
    }

    public function testSplittingARefundDoesNotAvoidTheSecondApprover(): void
    {
        // PT-39: three ₦200,000 refunds on one payment: the third takes the total past ₦500,000.
        self::assertFalse(RefundPolicy::needsApproval(Currency::NGN, 0, 20_000_000));
        self::assertFalse(RefundPolicy::needsApproval(Currency::NGN, 20_000_000, 20_000_000));
        self::assertTrue(RefundPolicy::needsApproval(Currency::NGN, 40_000_000, 20_000_000));
    }

    public function testRefundableIsWhatWasPaidLessLiveRefundsAndNeverNegative(): void
    {
        self::assertSame(1_000, RefundPolicy::refundable(1_000, 0));
        self::assertSame(250, RefundPolicy::refundable(1_000, 750));
        self::assertSame(0, RefundPolicy::refundable(1_000, 1_000));
        self::assertSame(0, RefundPolicy::refundable(1_000, 1_200));
    }

    public function testPolicyRefusesNonPositiveRequests(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RefundPolicy::needsApproval(Currency::NGN, 0, 0);
    }

    public function testFullCreditOfAnInvoiceTakesAllItsTax(): void
    {
        // ₦10,000 + 7.5% VAT = ₦10,750.
        $split = CreditNoteSplit::of(1_075_000, 75_000, 0, 0, 0, 0, 1_075_000);
        self::assertSame([1_000_000, 75_000, 0], [$split->netMinor, $split->taxMinor, $split->surchargeMinor]);
        self::assertTrue($split->finishesInvoice(1_075_000, 0, 0));
    }

    public function testPartialCreditsRoundTaxDownAndTheLastTakesTheRemainder(): void
    {
        // PT-45: three uneven partial notes on ₦10,750 (₦750 VAT) add up to exactly the invoice.
        $total = 1_075_000;
        $tax = 75_000;
        $creditedTotal = 0;
        $creditedTax = 0;
        $notes = [];
        foreach ([333_333, 333_333, 408_334] as $amount) {
            $split = CreditNoteSplit::of($total, $tax, 0, $creditedTotal, $creditedTax, 0, $amount);
            self::assertSame($amount, $split->totalMinor());
            $notes[] = $split;
            $creditedTotal += $split->totalMinor();
            $creditedTax += $split->taxMinor;
        }
        self::assertSame(23_255, $notes[0]->taxMinor); // floor(333,333 × 75,000 / 1,075,000)
        self::assertFalse($notes[1]->finishesInvoice($total, 333_333, 0));
        self::assertTrue($notes[2]->finishesInvoice($total, 666_666, 0));
        self::assertSame($tax, $creditedTax);
        self::assertSame($total, $creditedTotal);
    }

    public function testProcessingFeeIsCreditedOnlyAfterTheWholeInvoice(): void
    {
        // Invoice ₦10,750 paid with a ₦161.25 processing fee: ₦10,911.25 collected.
        $first = CreditNoteSplit::of(1_075_000, 75_000, 16_125, 0, 0, 0, 1_080_000);
        self::assertSame([1_000_000, 75_000, 5_000], [$first->netMinor, $first->taxMinor, $first->surchargeMinor]);
        $second = CreditNoteSplit::of(1_075_000, 75_000, 16_125, 1_080_000, 75_000, 5_000, 11_125);
        self::assertSame([0, 0, 11_125], [$second->netMinor, $second->taxMinor, $second->surchargeMinor]);
        self::assertFalse($second->finishesInvoice(1_075_000, 1_080_000, 5_000));
    }

    public function testLargeAmountsDoNotOverflow(): void
    {
        // Near the ₦100bn amount bound: amount × tax passes PHP_INT_MAX, bcmath keeps it exact.
        $split = CreditNoteSplit::of(10_000_000_000_000, 697_674_418_605, 0, 0, 0, 0, 5_000_000_000_000);
        self::assertSame(348_837_209_302, $split->taxMinor);
        self::assertSame(5_000_000_000_000, $split->totalMinor());
    }

    /** @return iterable<string, array{list<int>}> */
    public static function badSplits(): iterable
    {
        yield 'zero amount' => [[1_000, 75, 0, 0, 0, 0, 0]];
        yield 'more than is left' => [[1_000, 75, 0, 900, 60, 0, 101]];
        yield 'more than invoice and fee' => [[1_000, 75, 10, 0, 0, 0, 1_011]];
        yield 'credited more tax than the invoice' => [[1_000, 75, 0, 500, 80, 0, 10]];
        yield 'tax not below total' => [[1_000, 1_000, 0, 0, 0, 0, 10]];
    }

    /** @param list<int> $arguments */
    #[DataProvider('badSplits')]
    public function testInconsistentSplitsAreRefused(array $arguments): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CreditNoteSplit::of(...$arguments);
    }

    public function testCreditNotePostingIsBalancedAndCreditsTheCustomer(): void
    {
        $entry = Postings::creditNote(str_repeat('e', 32), str_repeat('c', 32), self::CUSTOMER, Currency::NGN, 1_000_000, 75_000, 5_000, new \DateTimeImmutable('2026-12-08T12:00:00Z'));
        self::assertSame(EntryKind::CreditNote, $entry->kind);
        self::assertSame('credit_note:' . str_repeat('c', 32), $entry->sourceKey);
        $debits = 0;
        $credits = 0;
        foreach ($entry->lines as $line) {
            $debits += $line->debitMinor;
            $credits += $line->creditMinor;
        }
        self::assertSame(1_080_000, $debits);
        self::assertSame($debits, $credits);
        $last = $entry->lines[count($entry->lines) - 1];
        self::assertSame(LedgerAccount::CustomerCredit, $last->account);
        self::assertSame(self::CUSTOMER, $last->customerAccountId);
    }

    public function testCreditNoteWithNothingInItIsRefused(): void
    {
        $this->expectException(LedgerRuleBroken::class);
        Postings::creditNote(str_repeat('e', 32), str_repeat('c', 32), self::CUSTOMER, Currency::NGN, 0, 0, 0, new \DateTimeImmutable());
    }

    public function testRefundPaidMovesCreditToTheGatewayClearingAccount(): void
    {
        $entry = Postings::refundPaid(str_repeat('e', 32), str_repeat('r', 32), self::CUSTOMER, Gateway::Paystack, new Money(5_000, Currency::NGN), new \DateTimeImmutable());
        self::assertSame('refund:' . str_repeat('r', 32), $entry->sourceKey);
        self::assertSame(LedgerAccount::CustomerCredit, $entry->lines[0]->account);
        self::assertSame(5_000, $entry->lines[0]->debitMinor);
        self::assertSame(LedgerAccount::ClearingPaystack, $entry->lines[1]->account);
        self::assertSame(5_000, $entry->lines[1]->creditMinor);
    }

    public function testCreditNoteNumbers(): void
    {
        self::assertSame('CN-2026-000042', DocumentNumber::creditNote(2026, 42));
    }

    public function testRefundStateMachine(): void
    {
        self::assertSame(RefundState::Approved, RefundState::PendingApproval->to(RefundState::Approved));
        self::assertSame(RefundState::Completed, RefundState::Submitted->to(RefundState::Completed));
        self::assertTrue(RefundState::Approved->isLive());
        self::assertFalse(RefundState::Rejected->isLive());
        self::assertTrue(RefundState::Failed->isLive(), 'PY-29: a failed payout is already the customer\'s credit');
        self::assertSame(RefundState::Approved, RefundState::Failed->to(RefundState::Approved), 'PY-31: retry');
        $this->expectException(InvalidTransition::class);
        RefundState::Completed->to(RefundState::Cancelled);
    }
}
