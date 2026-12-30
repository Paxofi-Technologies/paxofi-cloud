<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Reconciliation;

/** THREAT-MODEL-RECONCILIATION.md RC-9. */
enum DifferenceState: string
{
    case Open = 'open';
    case Seen = 'seen';
    case Solved = 'solved';
}
