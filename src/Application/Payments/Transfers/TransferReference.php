<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\Transfers;

/**
 * Paystack's own reference for a payment we did not start (THREAT-MODEL-PAYMENTS.md
 * BT-5). Paystack allows letters, digits, `-`, `.` and `=`; we also take `_`.
 * Our own `PXC-` references are never transfers.
 */
final class TransferReference
{
    public const string PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._=-]{0,99}$/D';

    public static function valid(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1 && !str_starts_with($value, 'PXC-') ? $value : null;
    }
}
