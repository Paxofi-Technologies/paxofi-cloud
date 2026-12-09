<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Payments;

use PaxofiCloud\Domain\Money\Currency;

/**
 * The four-eyes rule for refunds (PAY-009, BR-17; THREAT-MODEL-PAYMENTS.md
 * PY-23, PT-39). The threshold is compared with the total of every live
 * refund on one payment, the new one included, so splitting a large refund
 * into small ones does not avoid a second approver.
 */
final class RefundPolicy
{
    /** ₦500,000 and US$500, in minor units. */
    public const array THRESHOLD_MINOR = ['NGN' => 50_000_000, 'USD' => 50_000];

    private function __construct()
    {
    }

    public static function threshold(Currency $currency): int
    {
        return self::THRESHOLD_MINOR[$currency->value];
    }

    /**
     * @param int $liveRefundsMinor every refund already on the payment that is not rejected or cancelled (failed ones still count, PY-31)
     * @param int $requestedMinor the new refund
     */
    public static function needsApproval(Currency $currency, int $liveRefundsMinor, int $requestedMinor): bool
    {
        if ($liveRefundsMinor < 0 || $requestedMinor <= 0) {
            throw new \InvalidArgumentException('Refund amounts are positive.');
        }

        return $liveRefundsMinor + $requestedMinor > self::threshold($currency);
    }

    /**
     * What may still be refunded on a payment (PY-22, PT-40): what the
     * gateway collected less every live refund. Never negative.
     */
    public static function refundable(int $paidMinor, int $liveRefundsMinor): int
    {
        if ($paidMinor < 0 || $liveRefundsMinor < 0) {
            throw new \InvalidArgumentException('Amounts are not negative.');
        }

        return max(0, $paidMinor - $liveRefundsMinor);
    }
}
