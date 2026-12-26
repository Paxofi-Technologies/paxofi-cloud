<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Hosting\StopCause;
use PaxofiCloud\Domain\Money\Currency;

/** What an email about a service being stopped, back or over says (THREAT-MODEL-HOSTING.md HO-50, HO-52, HO-55, HO-56). */
final readonly class HostingStateFacts
{
    public function __construct(
        public string $serviceId,
        public string $accountId,
        public string $domain,
        public string $planName,
        public \DateTimeImmutable $paidUntil,
        /** False when the customer turned renewal off. */
        public bool $renews,
        /** The unpaid renewal invoice. */
        public ?string $invoiceNumber,
        public ?int $totalMinor,
        public ?Currency $currency,
        public ?string $ownerEmail,
        public string $ownerName,
        public int $extraDays,
        /** Why staff stopped it; null when they have not. */
        public ?StopCause $stopCause,
    ) {
    }
}
