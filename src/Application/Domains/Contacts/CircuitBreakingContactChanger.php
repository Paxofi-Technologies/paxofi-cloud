<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Provisioning\Registration\CircuitBreakingRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Puts a contact changer behind its registrar's circuit breaker (PV-49,
 * PV-325): while it is open nothing is sent and the change is deferred with
 * `circuit_open`. Only calls that could not be answered count against it.
 */
final readonly class CircuitBreakingContactChanger implements DomainContactChanger
{
    public function __construct(private DomainContactChanger $inner, private ProviderCircuit $circuit)
    {
    }

    public function provider(): string
    {
        return $this->inner->provider();
    }

    public function simulated(): bool
    {
        return $this->inner->simulated();
    }

    public function changeContacts(string $domain, Registrant $registrant): JobOutcome
    {
        $wait = $this->circuit->wait($this->inner->provider());
        if ($wait > 0) {
            return JobOutcome::deferred(CircuitBreakingRegistrar::CODE, $wait + random_int(0, CircuitBreakingRegistrar::MAX_SPREAD_SECONDS));
        }
        try {
            $outcome = $this->inner->changeContacts($domain, $registrant);
        } catch (\Throwable $e) {
            $this->circuit->record($this->inner->provider(), null);

            throw $e;
        }
        $this->circuit->record($this->inner->provider(), $outcome);

        return $outcome;
    }
}
