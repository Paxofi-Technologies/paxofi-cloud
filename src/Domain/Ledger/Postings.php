<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Ledger;

use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;

/** The entries the business posts (PY-13). Amounts are invoice amounts in the invoice currency. */
final class Postings
{
    private function __construct()
    {
    }

    /** Invoice issued: DR receivable (customer) total / CR domain revenue subtotal / CR tax payable tax. */
    public static function invoiceIssued(
        string $entryId,
        string $invoiceId,
        string $customerAccountId,
        Currency $currency,
        int $subtotalMinor,
        int $taxMinor,
        \DateTimeImmutable $issuedAt,
    ): JournalEntry {
        if ($subtotalMinor <= 0 || $taxMinor < 0) {
            throw new LedgerRuleBroken('An invoice has a positive subtotal and no negative tax.');
        }
        $lines = [
            JournalLine::debit(LedgerAccount::Receivable, $subtotalMinor + $taxMinor, $customerAccountId),
            JournalLine::credit(LedgerAccount::RevenueDomains, $subtotalMinor),
        ];
        if ($taxMinor > 0) {
            $lines[] = JournalLine::credit(LedgerAccount::TaxPayable, $taxMinor);
        }

        return new JournalEntry($entryId, self::invoiceIssuedKey($invoiceId), EntryKind::InvoiceIssued, $currency, $issuedAt, $lines);
    }

    public static function invoiceIssuedKey(string $invoiceId): string
    {
        return EntryKind::InvoiceIssued->value . ':' . $invoiceId;
    }

    /**
     * Payment applied to an invoice (PY-9): DR the gateway's clearing account
     * / CR the customer's receivable. With a processing fee (PY-20) the fee
     * part is credited to payment surcharges, so the receivable is cleared by
     * exactly the invoice balance.
     */
    public static function payment(string $entryId, string $attemptId, string $customerAccountId, Gateway $gateway, Money $amount, \DateTimeImmutable $at, int $surchargeMinor = 0): JournalEntry
    {
        if ($surchargeMinor < 0 || $surchargeMinor >= $amount->minorUnits) {
            throw new LedgerRuleBroken('A processing fee is part of the payment.');
        }
        $lines = [
            JournalLine::debit(self::clearing($gateway), self::positive($amount)),
            JournalLine::credit(LedgerAccount::Receivable, $amount->minorUnits - $surchargeMinor, $customerAccountId),
        ];
        if ($surchargeMinor > 0) {
            $lines[] = JournalLine::credit(LedgerAccount::PaymentSurcharges, $surchargeMinor);
        }

        return new JournalEntry($entryId, EntryKind::Payment->value . ':' . $attemptId, EntryKind::Payment, $amount->currency, $at, $lines);
    }

    /** The gateway's fee from its verify answer (LED-004): DR gateway fees / CR the gateway's clearing account. */
    public static function gatewayFee(string $entryId, string $attemptId, Gateway $gateway, Money $fee, \DateTimeImmutable $at): JournalEntry
    {
        return new JournalEntry($entryId, EntryKind::GatewayFee->value . ':' . $attemptId, EntryKind::GatewayFee, $fee->currency, $at, [
            JournalLine::debit(LedgerAccount::GatewayFees, self::positive($fee)),
            JournalLine::credit(self::clearing($gateway), $fee->minorUnits),
        ]);
    }

    /**
     * Real money for an invoice that is no longer unpaid, such as a second
     * payment (PY-12, BR-18): DR clearing / CR the customer's credit.
     */
    public static function overpayment(string $entryId, string $attemptId, string $customerAccountId, Gateway $gateway, Money $amount, \DateTimeImmutable $at): JournalEntry
    {
        return new JournalEntry($entryId, EntryKind::Overpayment->value . ':' . $attemptId, EntryKind::Overpayment, $amount->currency, $at, [
            JournalLine::debit(self::clearing($gateway), self::positive($amount)),
            JournalLine::credit(LedgerAccount::CustomerCredit, $amount->minorUnits, $customerAccountId),
        ]);
    }

    /**
     * Money the customer added to their credit (TF-6): DR the gateway's
     * clearing account / CR the customer's credit, less any processing fee
     * (PY-20), which goes to payment surcharges as for an invoice.
     */
    public static function creditTopUp(string $entryId, string $attemptId, string $customerAccountId, Gateway $gateway, Money $amount, \DateTimeImmutable $at, int $surchargeMinor = 0): JournalEntry
    {
        if ($surchargeMinor < 0 || $surchargeMinor >= $amount->minorUnits) {
            throw new LedgerRuleBroken('A processing fee is part of the payment.');
        }
        $lines = [
            JournalLine::debit(self::clearing($gateway), self::positive($amount)),
            JournalLine::credit(LedgerAccount::CustomerCredit, $amount->minorUnits - $surchargeMinor, $customerAccountId),
        ];
        if ($surchargeMinor > 0) {
            $lines[] = JournalLine::credit(LedgerAccount::PaymentSurcharges, $surchargeMinor);
        }

        return new JournalEntry($entryId, EntryKind::CreditTopUp->value . ':' . $attemptId, EntryKind::CreditTopUp, $amount->currency, $at, $lines);
    }

    /**
     * Money a customer paid by hand into a Paxofi bank account, approved by a
     * second member of staff (payments MC-6): DR bank receipts / CR the
     * customer's credit. Taken back by reversing this entry (MC-7).
     */
    public static function manualCredit(string $entryId, string $manualCreditId, string $customerAccountId, Money $amount, \DateTimeImmutable $at): JournalEntry
    {
        return new JournalEntry($entryId, EntryKind::ManualCredit->value . ':' . $manualCreditId, EntryKind::ManualCredit, $amount->currency, $at, [
            JournalLine::debit(LedgerAccount::BankReceipts, self::positive($amount)),
            JournalLine::credit(LedgerAccount::CustomerCredit, $amount->minorUnits, $customerAccountId),
        ]);
    }

    /** A success whose amount or currency differs from the attempt (PY-8): DR clearing / CR unallocated receipts, invoice untouched. */
    public static function unallocated(string $entryId, string $attemptId, Gateway $gateway, Money $amount, \DateTimeImmutable $at): JournalEntry
    {
        return new JournalEntry($entryId, EntryKind::Unallocated->value . ':' . $attemptId, EntryKind::Unallocated, $amount->currency, $at, [
            JournalLine::debit(self::clearing($gateway), self::positive($amount)),
            JournalLine::credit(LedgerAccount::UnallocatedReceipts, $amount->minorUnits),
        ]);
    }

    /**
     * A credit note (PY-24, INV-004): DR domain revenue (net) / DR tax
     * payable (tax) / DR payment surcharges (processing-fee part) / CR the
     * customer's credit (total). The value is the customer's until a refund
     * pays it out (refundPaid) or it is spent.
     */
    public static function creditNote(
        string $entryId,
        string $creditNoteId,
        string $customerAccountId,
        Currency $currency,
        int $netMinor,
        int $taxMinor,
        int $surchargeMinor,
        \DateTimeImmutable $at,
    ): JournalEntry {
        if ($netMinor < 0 || $taxMinor < 0 || $surchargeMinor < 0 || $netMinor + $taxMinor + $surchargeMinor <= 0) {
            throw new LedgerRuleBroken('A credit note has no negative part and a positive total.');
        }
        $lines = [];
        if ($netMinor > 0) {
            $lines[] = JournalLine::debit(LedgerAccount::RevenueDomains, $netMinor);
        }
        if ($taxMinor > 0) {
            $lines[] = JournalLine::debit(LedgerAccount::TaxPayable, $taxMinor);
        }
        if ($surchargeMinor > 0) {
            $lines[] = JournalLine::debit(LedgerAccount::PaymentSurcharges, $surchargeMinor);
        }
        $lines[] = JournalLine::credit(LedgerAccount::CustomerCredit, $netMinor + $taxMinor + $surchargeMinor, $customerAccountId);

        return new JournalEntry($entryId, EntryKind::CreditNote->value . ':' . $creditNoteId, EntryKind::CreditNote, $currency, $at, $lines);
    }

    /** A refund the gateway reports as paid out (PY-25): DR the customer's credit / CR the gateway's clearing account. */
    public static function refundPaid(string $entryId, string $refundId, string $customerAccountId, Gateway $gateway, Money $amount, \DateTimeImmutable $at): JournalEntry
    {
        return new JournalEntry($entryId, EntryKind::Refund->value . ':' . $refundId, EntryKind::Refund, $amount->currency, $at, [
            JournalLine::debit(LedgerAccount::CustomerCredit, self::positive($amount), $customerAccountId),
            JournalLine::credit(self::clearing($gateway), $amount->minorUnits),
        ]);
    }

    /**
     * An invoice paid from the customer's credit (payments AR-1, PV-240):
     * DR the customer's credit / CR their receivable, for the invoice total.
     * The source key names the invoice, so it is paid from credit at most once.
     */
    public static function creditApplied(string $entryId, string $invoiceId, string $customerAccountId, Money $total, \DateTimeImmutable $at): JournalEntry
    {
        return new JournalEntry($entryId, EntryKind::CreditApplied->value . ':' . $invoiceId, EntryKind::CreditApplied, $total->currency, $at, [
            JournalLine::debit(LedgerAccount::CustomerCredit, self::positive($total), $customerAccountId),
            JournalLine::credit(LedgerAccount::Receivable, $total->minorUnits, $customerAccountId),
        ]);
    }

    public static function clearing(Gateway $gateway): LedgerAccount
    {
        return match ($gateway) {
            Gateway::Paystack => LedgerAccount::ClearingPaystack,
            Gateway::Flutterwave => LedgerAccount::ClearingFlutterwave,
        };
    }

    private static function positive(Money $amount): int
    {
        if ($amount->minorUnits <= 0) {
            throw new LedgerRuleBroken('A posting is for a positive amount.');
        }

        return $amount->minorUnits;
    }
}
