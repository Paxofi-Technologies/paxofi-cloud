<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

use PaxofiCloud\Domain\Provisioning\StaffJobAction;

/** Why a staff action on a job was refused (THREAT-MODEL-PROVISIONING.md PV-25 to PV-30). The reason is a fixed code. */
final class StaffJobActionRefused extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'throttled';
    public const string JOB_NOT_FOUND = StaffActionResult::JOB_NOT_FOUND;
    public const string JOB_NOT_WAITING = StaffActionResult::JOB_NOT_WAITING;
    public const string NOT_ALLOWED = StaffJobAction::NOT_ALLOWED;
    public const string CONFIRM_REQUIRED = StaffJobAction::CONFIRM_REQUIRED;
    public const string ALREADY_PRIVATE = StaffActionResult::ALREADY_PRIVATE;
    public const string PRIVACY_NOT_OFFERED = StaffActionResult::PRIVACY_NOT_OFFERED;

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Staff job action refused: ' . $reason);
    }
}
