<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

/** Why a staff DNS request was refused (PV-360, PV-363, PV-364). A fixed code. */
final class StaffDnsRefused extends \RuntimeException
{
    public const string INVALID = 'validation_failed';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'throttled';
    /** The same answer for a name nobody holds and one held elsewhere. */
    public const string NOT_HELD = 'domain_not_held';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Staff DNS request refused: ' . $reason);
    }
}
