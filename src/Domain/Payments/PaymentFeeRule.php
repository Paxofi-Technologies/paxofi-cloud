<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Payments;

use PaxofiCloud\Domain\Money\Money;

/**
 * How the payment processing fee is worked out for one gateway and currency
 * (THREAT-MODEL-PAYMENTS.md PY-20, PT-28, PT-31). The fee is grossed up so
 * that, after the gateway takes its percentage and flat part from the total,
 * we still receive the whole invoice balance. Integers only, rounded up to the
 * minor unit; the bounds keep every product inside 64 bits.
 */
final readonly class PaymentFeeRule
{
    public const int MAX_PERCENT_BP = 500;
    public const int MAX_FLAT_MINOR = 50_000;
    public const int MAX_WAIVED_BELOW_MINOR = 10_000_000;
    public const int MAX_CAP_MINOR = 1_000_000;
    /** Invoice totals are at most 10^13 minor units (chk_invoices_amounts). */
    private const int MAX_BASE_MINOR = 10_000_000_000_000;

    public function __construct(
        public bool $enabled,
        public int $percentBp,
        public int $flatMinor,
        public ?int $flatWaivedBelowMinor,
        public ?int $capMinor,
    ) {
        if ($percentBp < 0 || $percentBp > self::MAX_PERCENT_BP
            || $flatMinor < 0 || $flatMinor > self::MAX_FLAT_MINOR
            || ($flatWaivedBelowMinor !== null && ($flatWaivedBelowMinor < 0 || $flatWaivedBelowMinor > self::MAX_WAIVED_BELOW_MINOR))
            || ($capMinor !== null && ($capMinor <= 0 || $capMinor > self::MAX_CAP_MINOR))) {
            throw new \InvalidArgumentException('Payment fee setting out of bounds.');
        }
    }

    public static function off(): self
    {
        return new self(false, 0, 0, null, null);
    }

    /** The fee the customer pays on top of $base; zero when the rule is off. */
    public function feeFor(Money $base): Money
    {
        if (!$this->enabled || $base->minorUnits <= 0) {
            return Money::zero($base->currency);
        }
        if ($base->minorUnits > self::MAX_BASE_MINOR) {
            throw new \InvalidArgumentException('Amount out of range.');
        }
        $flat = $this->flatWaivedBelowMinor !== null && $base->minorUnits < $this->flatWaivedBelowMinor ? 0 : $this->flatMinor;
        $numerator = ($base->minorUnits + $flat) * 10_000;
        $denominator = 10_000 - $this->percentBp;
        $gross = intdiv($numerator + $denominator - 1, $denominator);
        $fee = $gross - $base->minorUnits;
        if ($this->capMinor !== null && $fee > $this->capMinor) {
            $fee = $this->capMinor;
        }

        return new Money($fee, $base->currency);
    }
}
