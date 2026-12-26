<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Money\Currency;

/** An unpaid renewal invoice with a reminder to send (THREAT-MODEL-HOSTING.md HO-49). */
final readonly class UnpaidHostingRenewal
{
    public function __construct(
        public string $renewalId,
        public string $domain,
        public string $planName,
        public string $invoiceNumber,
        public int $totalMinor,
        public int $priceMinor,
        /** What the current period cost, before tax. */
        public int $lastPriceMinor,
        public Currency $currency,
        public \DateTimeImmutable $paidUntil,
        public ?string $ownerEmail,
        public string $ownerName,
        public int $extraDays,
        /** HO-46: the invoice will be paid from account credit when that covers it. */
        public bool $fromCredit,
    ) {
    }
}
