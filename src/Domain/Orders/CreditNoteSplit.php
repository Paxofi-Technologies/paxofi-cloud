<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Orders;

/**
 * How one refund of an invoice's payment divides into the credit note's
 * parts (THREAT-MODEL-PAYMENTS.md PY-24, PT-45). The invoice is credited
 * first; the processing fee (PY-20) only after the whole invoice. The tax
 * part is the invoice's tax rate applied by proportion, rounded down,
 * except that the note which finishes the invoice takes exactly the tax
 * still uncredited, so the notes for one invoice always add up to its tax.
 * Integer minor units only.
 */
final readonly class CreditNoteSplit
{
    private function __construct(
        public int $netMinor,
        public int $taxMinor,
        public int $surchargeMinor,
    ) {
    }

    public function totalMinor(): int
    {
        return $this->netMinor + $this->taxMinor + $this->surchargeMinor;
    }

    /** Whether this note credits the last of the invoice total (a later note for the processing fee alone does not). */
    public function finishesInvoice(int $invoiceTotalMinor, int $creditedTotalBeforeMinor, int $creditedSurchargeBeforeMinor): bool
    {
        $invoiceCreditedBefore = $creditedTotalBeforeMinor - $creditedSurchargeBeforeMinor;

        return $this->netMinor + $this->taxMinor > 0 && $invoiceCreditedBefore + $this->netMinor + $this->taxMinor === $invoiceTotalMinor;
    }

    /**
     * @param int $invoiceTotalMinor the invoice total, tax included
     * @param int $invoiceTaxMinor the invoice tax
     * @param int $surchargeMinor the processing fee the payment carried on top of the invoice
     * @param int $creditedTotalMinor the total of credit notes already issued for the invoice
     * @param int $creditedTaxMinor their tax parts
     * @param int $creditedSurchargeMinor their processing-fee parts
     * @param int $amountMinor the refund
     * @throws \InvalidArgumentException when the amount is not positive or more than is left to credit
     */
    public static function of(
        int $invoiceTotalMinor,
        int $invoiceTaxMinor,
        int $surchargeMinor,
        int $creditedTotalMinor,
        int $creditedTaxMinor,
        int $creditedSurchargeMinor,
        int $amountMinor,
    ): self {
        $creditedInvoice = $creditedTotalMinor - $creditedSurchargeMinor;
        if ($invoiceTotalMinor <= 0 || $invoiceTaxMinor < 0 || $invoiceTaxMinor >= $invoiceTotalMinor || $surchargeMinor < 0
            || $creditedTaxMinor < 0 || $creditedSurchargeMinor < 0 || $creditedInvoice < $creditedTaxMinor
            || $creditedInvoice > $invoiceTotalMinor || $creditedTaxMinor > $invoiceTaxMinor || $creditedSurchargeMinor > $surchargeMinor) {
            throw new \InvalidArgumentException('Invoice and credited amounts are inconsistent.');
        }
        $invoiceLeft = $invoiceTotalMinor - $creditedInvoice;
        $surchargeLeft = $surchargeMinor - $creditedSurchargeMinor;
        if ($amountMinor <= 0 || $amountMinor > $invoiceLeft + $surchargeLeft) {
            throw new \InvalidArgumentException('More than is left to credit.');
        }

        $invoicePart = min($amountMinor, $invoiceLeft);
        $taxLeft = $invoiceTaxMinor - $creditedTaxMinor;
        if ($invoicePart === $invoiceLeft) {
            $tax = $taxLeft;
        } else {
            // Rounded down; bcmath because the product of two amounts can pass PHP_INT_MAX. Never more than the tax left.
            $tax = min($taxLeft, (int) bcdiv(bcmul((string) $invoicePart, (string) $invoiceTaxMinor, 0), (string) $invoiceTotalMinor, 0));
        }

        return new self($invoicePart - $tax, $tax, $amountMinor - $invoicePart);
    }
}
