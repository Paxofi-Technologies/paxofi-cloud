<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** A hosting plan or server change was refused; the reason is a fixed code. */
final class HostingChangeRefused extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'throttled';
    public const string NOT_FOUND = 'not_found';
    public const string TAKEN = 'taken';
    public const string CHANGED_ELSEWHERE = 'changed_elsewhere';
    public const string MOVE_NOT_ALLOWED = 'transition_not_allowed';
    public const string RETIRED = 'retired';
    public const string HOST_NOT_ALLOWED = 'host_not_allowed';
    /** HO-72: no renewal invoice that can still be paid. */
    public const string NOTHING_DUE = 'nothing_due';
    /** HO-83: whoever stopped an account may not approve its deletion. */
    public const string OWN_STOP = 'own_stop';
    public const string DAILY_LIMIT = 'daily_limit';
    public const string NO_FRESH_READING = 'no_fresh_reading';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Hosting change refused: ' . $reason);
    }
}
