<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Puts a registrar behind its circuit breaker (THREAT-MODEL-PROVISIONING.md
 * PV-49 to PV-53). While the breaker is open nothing is sent: the job is
 * deferred with `circuit_open` and keeps its attempt (PV-52). Every real
 * call's result is recorded, and an adapter exception counts as a failure
 * and is rethrown unchanged, so the worker still marks the job uncertain.
 */
final readonly class CircuitBreakingRegistrar implements DomainRegistrar
{
    public const string CODE = 'circuit_open';
    public const int MAX_SPREAD_SECONDS = 60;

    /** @param \Closure(int, int): int|null $random inclusive random integer, for tests */
    public function __construct(
        private DomainRegistrar $inner,
        private ProviderCircuit $circuit,
        private ?\Closure $random = null,
    ) {
    }

    public function provider(): string
    {
        return $this->inner->provider();
    }

    public function simulated(): bool
    {
        return $this->inner->simulated();
    }

    public function register(RegistrationRequest $request): JobOutcome
    {
        return $this->call(fn (): JobOutcome => $this->inner->register($request));
    }

    public function find(string $domain): JobOutcome
    {
        return $this->call(fn (): JobOutcome => $this->inner->find($domain));
    }

    /** @param \Closure(): JobOutcome $call */
    private function call(\Closure $call): JobOutcome
    {
        $provider = $this->inner->provider();
        $wait = $this->circuit->wait($provider);
        if ($wait > 0) {
            // PV-52: spread the deferred jobs so they do not all return in the same second.
            $spread = ($this->random ?? static fn (int $min, int $max): int => random_int($min, $max))(0, self::MAX_SPREAD_SECONDS);

            return JobOutcome::deferred(self::CODE, $wait + $spread);
        }
        try {
            $outcome = $call();
        } catch (\Throwable $e) {
            $this->circuit->record($provider, null);

            throw $e;
        }
        $this->circuit->record($provider, $outcome);

        return $outcome;
    }
}
