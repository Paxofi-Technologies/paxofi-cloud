<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;

/** Asks a hosting server how full it is and which packages it offers (THREAT-MODEL-HOSTING.md HO-2). Called by the provider worker only. */
interface HostingServerReader
{
    /** @throws HostingServerUnreadable */
    public function read(HostingServer $server): ServerReading;
}
