<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff\SignIn;

/** Why a new set of staff recovery codes was refused (§6.28, T-62). Fixed codes only. */
final class StaffRecoveryCodesRefused extends \RuntimeException
{
    public const string THROTTLED = 'too_many_attempts';
    public const string NOT_SET_UP = 'authenticator_not_set_up';
    public const string STEP_UP = 'step_up_failed';
    public const string UNAVAILABLE = 'unavailable';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Staff recovery codes refused: ' . $reason);
    }
}
