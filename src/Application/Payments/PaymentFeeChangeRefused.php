<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

/** A payment fee setting change was refused; the reason is a fixed code (PY-20, PT-28). */
final class PaymentFeeChangeRefused extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'throttled';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Payment fee change refused: ' . $reason);
    }
}
