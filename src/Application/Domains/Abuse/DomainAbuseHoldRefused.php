<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Abuse;

/** Why a staff abuse-hold action was refused (THREAT-MODEL-PROVISIONING.md PV-336 to PV-338). A fixed code. */
final class DomainAbuseHoldRefused extends \RuntimeException
{
    public const string INVALID = 'validation_failed';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'throttled';
    public const string NOT_FOUND = AbuseHoldResult::NOT_FOUND;
    public const string ALREADY_HELD = AbuseHoldResult::ALREADY_HELD;
    public const string NOT_HELD = AbuseHoldResult::NOT_HELD;
    public const string SAME_STAFF = AbuseHoldResult::SAME_STAFF;
    public const string ALREADY_RECORDED = AbuseHoldResult::ALREADY_RECORDED;

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Abuse hold action refused: ' . $reason);
    }
}
