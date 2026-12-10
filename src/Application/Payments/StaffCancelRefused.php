<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

/** Why a staff cancel was refused (THREAT-MODEL-PAYMENTS.md SC-1, SC-2). The reason is a fixed code. */
final class StaffCancelRefused extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'throttled';
    public const string NOT_FOUND = 'order_not_found';
    public const string NOT_CANCELLABLE = 'order_not_cancellable';
    public const string PAYMENT_IN_PROGRESS = 'payment_in_progress';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Staff cancel refused: ' . $reason);
    }
}
