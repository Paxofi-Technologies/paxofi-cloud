<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Payments;

use PaxofiCloud\Domain\Money\Currency;

/**
 * How much credit a customer may add (THREAT-MODEL-PAYMENTS.md TF-3), in
 * minor units, as the CEO decided on 26 Dec 2026. Refunds to credit are not
 * top-ups and are never held back by these.
 */
final readonly class TopUpLimits
{
    public const int STARTS_PER_HOUR = 5;

    private function __construct(
        /** Smallest and largest single top-up. */
        public int $minimum,
        public int $maximum,
        /** Most credit an account may hold after a top-up, open top-ups counted. */
        public int $held,
        /** Most an account may add in 24 hours. */
        public int $perDay,
    ) {
    }

    public static function for(Currency $currency): self
    {
        return match ($currency) {
            Currency::NGN => new self(100_000, 50_000_000, 100_000_000, 100_000_000),
            Currency::USD => new self(500, 50_000, 100_000, 100_000),
        };
    }

    /**
     * The most that may be added now; 0 when even the smallest top-up is too much.
     *
     * @param int $credit credit in the ledger
     * @param int $open   top-ups started and not yet settled
     * @param int $day    top-ups open or paid in the last 24 hours
     */
    public function room(int $credit, int $open, int $day): int
    {
        $room = min($this->maximum, $this->held - $credit - $open, $this->perDay - $day);

        return $room < $this->minimum ? 0 : $room;
    }
}
