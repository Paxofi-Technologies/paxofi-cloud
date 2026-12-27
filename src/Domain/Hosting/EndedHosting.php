<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** The days after a hosting service ended (THREAT-MODEL-HOSTING.md HO-82, HO-85). */
final class EndedHosting
{
    /** The files stay at least this long. */
    public const int KEEP_DAYS = 14;
    /** The last warning goes out this long before, and never later. */
    public const int NOTICE_DAYS = 3;
    /** The invoice that brings the hosting back can be paid for this long. */
    public const int PAY_DAYS = 3;

    private function __construct()
    {
    }
}
