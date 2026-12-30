<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Operations\Switches;

/** Why a switch action was refused (OS-6, OS-7). Reasons are stable codes. */
final class SwitchRefused extends \RuntimeException
{
    public const string INVALID = 'validation_failed';
    public const string STEP_UP = 'step_up_required';
    public const string THROTTLED = 'too_many_requests';
    public const string UNAVAILABLE = 'switch_unavailable';
    public const string ALREADY_ON = 'already_on';
    public const string ALREADY_OFF = 'already_off';
    public const string ALREADY_SET = 'already_set';
    public const string PENDING = 'request_pending';
    public const string NOT_FOUND = 'request_not_found';
    public const string EXPIRED = 'request_expired';
    public const string SELF_APPROVAL = 'second_person_required';
    /** Something it depends on is not set up yet, e.g. the shared emails for automatic linking (ED-9). */
    public const string NOT_READY = 'switch_not_ready';
    /** THREAT-MODEL-HOSTING.md HO-94: the test customers of "Hosting sales". */
    public const string CUSTOMER_NOT_FOUND = 'customer_not_found';
    public const string ALREADY_LISTED = 'already_listed';
    public const string LIST_FULL = 'list_full';
    public const string NOT_REQUESTER = 'not_requester';

    /** @param array<string, string> $errors */
    public function __construct(public readonly string $reason, public readonly array $errors = [], public readonly int $retryAfterSeconds = 0)
    {
        parent::__construct($reason);
    }
}
