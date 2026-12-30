<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Dns\Simulated;

use PaxofiCloud\Application\Contracts\PublicNameServers;

/** Staging only: a domain starting with simulate-verified uses our name servers, and simulate-verified-away does not. Other names are really read. */
final readonly class SimulatedPublicNameServers implements PublicNameServers
{
    public function __construct(string $appEnv, private PublicNameServers $real)
    {
        if ($appEnv === 'production') {
            throw new \LogicException('Simulated name servers are never used in production.');
        }
    }

    public function usesOurs(string $domain): ?bool
    {
        return match (true) {
            str_starts_with($domain, 'simulate-verified-away') => false,
            str_starts_with($domain, 'simulate-verified') => true,
            default => $this->real->usesOurs($domain),
        };
    }
}
