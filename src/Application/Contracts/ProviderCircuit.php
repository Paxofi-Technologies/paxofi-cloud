<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Domain\Provisioning\JobOutcome;

/** A circuit breaker per provider (THREAT-MODEL-PROVISIONING.md PV-49 to PV-54). Never throws. */
interface ProviderCircuit
{
    /** 0 when the provider may be called now, otherwise the seconds until it may. Claims the half-open probe: ask only when about to call. */
    public function wait(string $provider): int;

    /** Where the breaker stands, claiming nothing (PV-375). */
    public function state(string $provider): CircuitState;

    /** What one call returned; null when the adapter threw. */
    public function record(string $provider, ?JobOutcome $outcome): void;
}
