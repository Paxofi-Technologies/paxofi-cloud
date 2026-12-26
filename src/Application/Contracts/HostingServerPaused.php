<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/** The server's breaker is open (THREAT-MODEL-HOSTING.md HO-11): nothing was sent. */
final class HostingServerPaused extends \RuntimeException
{
    public function __construct(public readonly int $seconds)
    {
        parent::__construct('Hosting server calls are paused.');
    }
}
