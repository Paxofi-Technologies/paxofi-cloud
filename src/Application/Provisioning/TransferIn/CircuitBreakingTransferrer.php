<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\TransferIn;

use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Provisioning\Registration\CircuitBreakingRegistrar;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/**
 * Puts a transferrer behind its registrar's circuit breaker, the same one
 * registration uses (PV-49 to PV-53, PV-268): while it is open nothing is sent
 * and the status is not read; the job is deferred with `circuit_open`.
 */
final readonly class CircuitBreakingTransferrer implements DomainTransferrer
{
    /** @param \Closure(int, int): int|null $random inclusive random integer, for tests */
    public function __construct(
        private DomainTransferrer $inner,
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

    public function transfer(TransferInRequest $request): JobOutcome
    {
        $deferred = $this->deferred();
        if ($deferred !== null) {
            return $deferred;
        }
        try {
            $outcome = $this->inner->transfer($request);
        } catch (\Throwable $e) {
            $this->circuit->record($this->inner->provider(), null);

            throw $e;
        }
        $this->circuit->record($this->inner->provider(), $outcome);

        return $outcome;
    }

    public function transferStatus(string $domain): TransferInStatus
    {
        $deferred = $this->deferred();
        if ($deferred !== null) {
            return TransferInStatus::problem($deferred);
        }
        try {
            $status = $this->inner->transferStatus($domain);
        } catch (\Throwable $e) {
            $this->circuit->record($this->inner->provider(), null);

            throw $e;
        }
        // Only a status that could not be read counts against the registrar.
        $this->circuit->record($this->inner->provider(), $status->problem ?? JobOutcome::succeeded());

        return $status;
    }

    /** PV-301: a registrar write, behind the same breaker. */
    public function applyPrivacy(string $domain, WhoisPrivacy $privacy): ?JobOutcome
    {
        $deferred = $this->deferred();
        if ($deferred !== null) {
            return $deferred;
        }
        try {
            $outcome = $this->inner->applyPrivacy($domain, $privacy);
        } catch (\Throwable $e) {
            $this->circuit->record($this->inner->provider(), null);
            throw $e;
        }
        if ($outcome !== null) {
            $this->circuit->record($this->inner->provider(), $outcome);
        }

        return $outcome;
    }

    private function deferred(): ?JobOutcome
    {
        $wait = $this->circuit->wait($this->inner->provider());
        if ($wait <= 0) {
            return null;
        }
        $spread = ($this->random ?? static fn (int $min, int $max): int => random_int($min, $max))(0, CircuitBreakingRegistrar::MAX_SPREAD_SECONDS);

        return JobOutcome::deferred(CircuitBreakingRegistrar::CODE, $wait + $spread);
    }
}
