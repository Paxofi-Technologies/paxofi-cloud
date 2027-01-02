<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Abuse;

/** How a report ended (THREAT-MODEL-ABUSE-REPORTS.md AB-12). */
enum AbuseResult: string
{
    case Acted = 'acted';
    case NotOurs = 'not_ours';
    case NoAbuse = 'no_abuse';
}
