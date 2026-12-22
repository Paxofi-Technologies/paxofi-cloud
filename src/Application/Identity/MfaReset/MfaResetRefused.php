<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity\MfaReset;

/** Why a support-led two-step recovery step was refused (THREAT-MODEL-IDENTITY §6.35). */
final class MfaResetRefused extends \RuntimeException
{
    public const string INVALID = 'validation_failed';
    public const string THROTTLED = 'too_many_attempts';
    public const string STEP_UP = 'step_up_required';
    public const string NOT_FOUND = 'customer_not_found';
    public const string PENDING = 'mfa_reset_pending';
    public const string NO_OPEN_RESET = 'mfa_reset_not_found';
    public const string LINK_INVALID = 'mfa_reset_link_invalid';
    /** T-81: the member who asked for a reset cannot also approve it. */
    public const string SAME_PERSON = 'second_person_required';

    /** @param array<string, string> $errors */
    public function __construct(public readonly string $reason, public readonly array $errors = [], public readonly int $retryAfterSeconds = 0)
    {
        parent::__construct($reason);
    }
}
