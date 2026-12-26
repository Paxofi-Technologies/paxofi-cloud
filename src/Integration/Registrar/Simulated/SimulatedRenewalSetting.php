<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Simulated;

use PaxofiCloud\Application\Domains\Existing\RegistrarRenewalSetting;

/** Says yes for the made-up domains; the next simulated list has them on again, as in E-13. */
final readonly class SimulatedRenewalSetting implements RegistrarRenewalSetting
{
    public function __construct(private string $provider, string $appEnv)
    {
        if ($appEnv === 'production') {
            throw new \LogicException('The simulated renewal setting is never used in production.');
        }
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function simulated(): bool
    {
        return true;
    }

    public function turnOff(string $domain): bool
    {
        return true;
    }
}
