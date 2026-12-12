<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

/** Why a fraud-review release was refused (THREAT-MODEL-PROVISIONING.md PV-60, PV-61). The reason is a fixed code. */
final class FraudReleaseRefused extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'throttled';
    public const string NOT_FOUND = FraudReleaseResult::NOT_FOUND;
    public const string NOT_HELD = FraudReleaseResult::NOT_HELD;
    public const string NOT_PAID = FraudReleaseResult::NOT_PAID;
    public const string REFUND_OPEN = FraudReleaseResult::REFUND_OPEN;

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Fraud-review release refused: ' . $reason);
    }
}
