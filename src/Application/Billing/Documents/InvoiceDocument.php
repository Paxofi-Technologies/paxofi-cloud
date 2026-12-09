<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

/** Everything printed on an invoice (payments threat model PD-2, PD-5), read from the stored rows. */
final readonly class InvoiceDocument
{
    /**
     * @param list<InvoiceLine> $lines
     * @param list<string> $creditNoteNumbers
     */
    public function __construct(
        public string $id,
        public string $number,
        public string $status,
        public string $currency,
        public int $subtotalMinor,
        public int $taxMinor,
        public int $totalMinor,
        public string $taxName,
        public int $taxRateBp,
        public string $taxCountry,
        public \DateTimeImmutable $issuedAt,
        public \DateTimeImmutable $dueAt,
        public string $orderNumber,
        public BillTo $billTo,
        public array $lines,
        public ?InvoicePayment $payment,
        public array $creditNoteNumbers,
    ) {
    }
}
