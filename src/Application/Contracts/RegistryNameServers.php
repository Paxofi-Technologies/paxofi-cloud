<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Domains\Dns\Cleanup\RegistryDelegation;

/**
 * Which name servers the registry lists for a domain (THREAT-MODEL-PROVISIONING
 * PV-349). Read from the registry's public record (RDAP), never from our own DNS
 * servers, which would answer with our own name servers for any zone they hold.
 */
interface RegistryNameServers
{
    public function delegation(string $domain): RegistryDelegation;
}
