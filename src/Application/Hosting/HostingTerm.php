<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Money\Currency;

/** A service that is not over, with the plan and price of its current term (THREAT-MODEL-HOSTING.md HO-40). */
final readonly class HostingTerm
{
    public function __construct(
        public HostingService $service,
        public string $planName,
        public \DateTimeImmutable $startedAt,
        public \DateTimeImmutable $paidUntil,
        public int $priceMinor,
        public Currency $currency,
        /** HO-48: this term is a renewal, so its price is a renewal price. */
        public bool $renewed = false,
    ) {
    }
}
