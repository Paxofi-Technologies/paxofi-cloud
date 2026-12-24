<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Monitoring\NameServerAnswer;

/** Asks our own name servers for the test zone (THREAT-MODEL-SERVICE-STATUS.md SS-14, SS-17). */
interface NameServerProbe
{
    /**
     * Asks every address at once and never throws for a server that is down.
     *
     * @param array<string, string> $addresses IP address by key
     * @return array<string, NameServerAnswer> by the same keys; a server that did not answer is left out
     */
    public function ask(array $addresses): array;
}
