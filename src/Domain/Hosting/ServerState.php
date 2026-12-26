<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** What staff allow a hosting server to do (THREAT-MODEL-HOSTING.md HO-2). */
enum ServerState: string
{
    case Open = 'open';
    case Full = 'full';
    case Draining = 'draining';
    case Off = 'off';

    /** Off servers are never called; the rest are read so staff see their load. */
    public function isRead(): bool
    {
        return $this !== self::Off;
    }
}
