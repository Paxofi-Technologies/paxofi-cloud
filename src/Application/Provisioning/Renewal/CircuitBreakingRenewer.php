<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Renewal;

use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Provisioning\Registration\CircuitBreakingRegistrar;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Puts a renewer behind its registrar's circuit breaker, the same one
 * registration uses (PV-49 to PV-53): while it is open nothing is sent and the
 * job is deferred with `circuit_open`, keeping its attempt.
 */
final readonly class CircuitBreakingRenewer implements DomainRenewer
{
    /** @param \Closure(int, int): int|null $random inclusive random integer, for tests */
    public function __construct(
        private DomainRenewer $inner,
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

    public function renew(RenewalRequest $request): JobOutcome
    {
        return $this->call(fn (): JobOutcome => $this->inner->renew($request));
    }

    public function confirm(RenewalRequest $request): JobOutcome
    {
        return $this->call(fn (): JobOutcome => $this->inner->confirm($request));
    }

    /** @param \Closure(): JobOutcome $call */
    private function call(\Closure $call): JobOutcome
    {
        $provider = $this->inner->provider();
        $wait = $this->circuit->wait($provider);
        if ($wait > 0) {
            $spread = ($this->random ?? static fn (int $min, int $max): int => random_int($min, $max))(0, CircuitBreakingRegistrar::MAX_SPREAD_SECONDS);

            return JobOutcome::deferred(CircuitBreakingRegistrar::CODE, $wait + $spread);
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
