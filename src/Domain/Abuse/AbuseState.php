<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Abuse;

/** How far a report is (THREAT-MODEL-ABUSE-REPORTS.md AB-12). */
enum AbuseState: string
{
    case Open = 'open';
    case Taken = 'taken';
    case Closed = 'closed';
}
