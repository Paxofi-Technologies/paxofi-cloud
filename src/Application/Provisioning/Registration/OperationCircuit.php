<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

use PaxofiCloud\Application\Contracts\CircuitState;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * One kind of call behind its own breaker as well as the registrar's shared
 * one (THREAT-MODEL-PROVISIONING.md PV-374). Its results go to both; other
 * calls reach only the shared one, so their good answers never clear this
 * operation's failures.
 */
final readonly class OperationCircuit implements ProviderCircuit
{
    public const string REGISTER = 'register';
    public const string CHECK = 'check';

    public function __construct(private ProviderCircuit $circuit, private string $operation)
    {
    }

    public function wait(string $provider): int
    {
        $own = $this->circuit->wait($this->key($provider));

        return $own > 0 ? $own : $this->circuit->wait($provider);
    }

    public function state(string $provider): CircuitState
    {
        return $this->circuit->state($this->key($provider))->worse($this->circuit->state($provider));
    }

    public function record(string $provider, ?JobOutcome $outcome): void
    {
        $this->circuit->record($this->key($provider), $outcome);
        $this->circuit->record($provider, $outcome);
    }

    private function key(string $provider): string
    {
        return $provider . '-' . $this->operation;
    }
}
