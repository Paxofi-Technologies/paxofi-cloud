<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

/** Why a hold on a customer's credit could not be placed or lifted (THREAT-MODEL-PAYMENTS.md TF-11); the reason is a fixed code. */
final class CreditHoldRefused extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'throttled';
    public const string NOT_FOUND = 'not_found';
    public const string ALREADY_HELD = 'already_held';
    public const string NOT_HELD = 'not_held';
    /** The member who placed the hold may not lift it. */
    public const string OWN_HOLD = 'own_hold';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Credit hold refused: ' . $reason);
    }
}
