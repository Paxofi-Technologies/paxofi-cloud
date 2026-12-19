<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Provisioning\Registration\CircuitBreakingRegistrar;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Puts a locker behind its registrar's circuit breaker (PV-49, PV-284): while
 * it is open nothing is sent and nothing is read; requests are deferred with
 * `circuit_open`. Only calls that could not be answered count against it.
 */
final readonly class CircuitBreakingLocker implements DomainLocker
{
    public function __construct(private DomainLocker $inner, private ProviderCircuit $circuit)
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

    public function setLock(string $domain, bool $locked): JobOutcome
    {
        $deferred = $this->deferred();
        if ($deferred !== null) {
            return $deferred;
        }

        return $this->recorded(fn (): JobOutcome => $this->inner->setLock($domain, $locked), static fn (JobOutcome $o): JobOutcome => $o);
    }

    public function authCode(string $domain): TransferCodeRead
    {
        $deferred = $this->deferred();
        if ($deferred !== null) {
            return TransferCodeRead::problem($deferred);
        }

        return $this->recorded(fn (): TransferCodeRead => $this->inner->authCode($domain), static fn (TransferCodeRead $r): JobOutcome => $r->problem ?? JobOutcome::succeeded());
    }

    public function transferOutStatus(string $domain): TransferOutStatus
    {
        $deferred = $this->deferred();
        if ($deferred !== null) {
            return TransferOutStatus::problem($deferred);
        }

        return $this->recorded(fn (): TransferOutStatus => $this->inner->transferOutStatus($domain), static fn (TransferOutStatus $s): JobOutcome => $s->problem ?? JobOutcome::succeeded());
    }

    /**
     * @template T
     * @param \Closure(): T $call
     * @param \Closure(T): JobOutcome $outcome
     * @return T
     */
    private function recorded(\Closure $call, \Closure $outcome): mixed
    {
        try {
            $result = $call();
        } catch (\Throwable $e) {
            $this->circuit->record($this->inner->provider(), null);

            throw $e;
        }
        $this->circuit->record($this->inner->provider(), $outcome($result));

        return $result;
    }

    private function deferred(): ?JobOutcome
    {
        $wait = $this->circuit->wait($this->inner->provider());

        return $wait > 0 ? JobOutcome::deferred(CircuitBreakingRegistrar::CODE, $wait + random_int(0, CircuitBreakingRegistrar::MAX_SPREAD_SECONDS)) : null;
    }
}
