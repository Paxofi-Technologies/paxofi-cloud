<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Simulated;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;

/**
 * The check before registration on staging (THREAT-MODEL-PROVISIONING.md
 * PV-76). Names starting `simulate-premium-` are answered as premium and
 * names starting `simulate-taken-` as taken, without asking anyone. Other
 * names go to the real check when one is connected; without one they are
 * answered as available, so staging can be tested end to end. It cannot be
 * built in production.
 */
final readonly class SimulatedAvailability implements AvailabilityChecker
{
    public const string PREMIUM = 'simulate-premium-';

    public function __construct(private ?AvailabilityChecker $real, string $appEnv)
    {
        if ($appEnv === 'production') {
            throw new \LogicException('The simulated availability check is never used in production.');
        }
    }

    public function checkAvailability(array $domains): array
    {
        $answers = [];
        $ask = [];
        foreach ($domains as $domain) {
            if (str_starts_with($domain, self::PREMIUM)) {
                $answers[$domain] = new AvailabilityAnswer('available', true);
            } elseif (str_starts_with($domain, SimulatedRegistrar::TAKEN)) {
                $answers[$domain] = new AvailabilityAnswer('taken');
            } else {
                $ask[] = $domain;
            }
        }
        if ($ask === []) {
            return $answers;
        }
        if ($this->real === null) {
            foreach ($ask as $domain) {
                $answers[$domain] = new AvailabilityAnswer('available');
            }

            return $answers;
        }

        return $answers + $this->real->checkAvailability($ask);
    }
}
