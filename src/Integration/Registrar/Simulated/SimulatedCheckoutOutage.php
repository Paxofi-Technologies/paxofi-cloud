<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Simulated;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;

/**
 * The default check at checkout on staging (THREAT-MODEL-COMMERCE.md CD-31
 * (7)): the real one, except that it fails, as in an outage, when a name
 * starts `simulate-check-down-`. It cannot be built in production.
 */
final readonly class SimulatedCheckoutOutage implements AvailabilityChecker
{
    public function __construct(private ?AvailabilityChecker $real, string $appEnv)
    {
        if ($appEnv === 'production') {
            throw new \LogicException('The simulated outage is never used in production.');
        }
    }

    public function checkAvailability(array $domains): array
    {
        foreach ($domains as $domain) {
            if (str_starts_with($domain, SimulatedAvailability::CHECK_DOWN)) {
                throw new RegistrarUnavailable('transport');
            }
        }

        return $this->real?->checkAvailability($domains) ?? throw new RegistrarUnavailable('credential_missing');
    }
}
