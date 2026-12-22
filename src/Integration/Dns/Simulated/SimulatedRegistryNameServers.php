<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Dns\Simulated;

use PaxofiCloud\Application\Contracts\RegistryNameServers;
use PaxofiCloud\Application\Domains\Dns\Cleanup\RegistryDelegation;
use PaxofiCloud\Application\Domains\Dns\OurNameServers;

/**
 * The registry answer for simulated domains on staging (PV-353): they exist at no
 * registry, so RDAP is never asked. A name starting `simulate-delegated-` still
 * uses our name servers, `simulate-rdap-unknown-` gets no answer, and any other
 * name is no longer registered, so staging can show every case.
 */
final readonly class SimulatedRegistryNameServers implements RegistryNameServers
{
    public function delegation(string $domain): RegistryDelegation
    {
        return match (true) {
            str_starts_with($domain, 'simulate-delegated-') => RegistryDelegation::delegated(OurNameServers::HOSTS),
            str_starts_with($domain, 'simulate-rdap-unknown-') => RegistryDelegation::unknown(),
            default => RegistryDelegation::notRegistered(),
        };
    }
}
