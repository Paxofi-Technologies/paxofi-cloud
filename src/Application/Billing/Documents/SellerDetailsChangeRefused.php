<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

/** A seller details change was refused; the reason is a fixed code (PD-10, PT-68). */
final class SellerDetailsChangeRefused extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'throttled';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Seller details change refused: ' . $reason);
    }
}
