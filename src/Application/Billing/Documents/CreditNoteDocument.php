<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

/** Everything printed on a credit note (payments threat model PD-6): never the internal note or who approved it. */
final readonly class CreditNoteDocument
{
    public function __construct(
        public string $id,
        public string $number,
        public string $currency,
        public int $netMinor,
        public int $taxMinor,
        public int $surchargeMinor,
        public int $totalMinor,
        public \DateTimeImmutable $issuedAt,
        public string $invoiceNumber,
        public \DateTimeImmutable $invoiceIssuedAt,
        public string $taxName,
        public int $taxRateBp,
        public string $taxCountry,
        public BillTo $billTo,
        public string $reasonLabel,
        public string $destination,
    ) {
    }
}
