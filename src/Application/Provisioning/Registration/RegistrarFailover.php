<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\CircuitState;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DomainCostReport;
use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PaxofiCloud\Application\Operations\Switches\OrderLevels;
use PaxofiCloud\Domain\Pricing\Decimal;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Domain\Registrar\CostAmount;

/**
 * Moves a paid registration away from a registrar that is down
 * (THREAT-MODEL-PROVISIONING.md section 4.37, PV-312 to PV-321).
 *
 * Asked only for a job that is not uncertain (PV-314), and only when the
 * line's registrar's breaker is open or no registrar can check the name for
 * it (PV-376). Breakers are only read here, never claimed (PV-375). The next registrar is the
 * first in the CEO order (RegistrarChoice::RANKING) that the line has not
 * been at, that we register with, that is On or Backup only for new orders (OS-17), that is of the same kind (real or
 * simulated, PV-321), whose breaker is closed and name check usable (PV-377), that offers free privacy when
 * the line is private, and whose healthy register cost, in the order
 * currency and rounded up, is not above the price paid (PV-315, PV-316).
 * Nigerian extensions never move (PV-317). The move is recorded before the
 * new registrar is called (PV-318), then audited and staff are told (PV-319).
 */
final readonly class RegistrarFailover
{
    /**
     * @param array<string, string> $costEnvironments provider => cost snapshot environment
     * @param (\Closure(string, string): void)|null $moved told of each move, from and to registrar (the staff alert, PV-319)
     */
    public function __construct(
        private RegistrationStore $store,
        private ProviderCircuit $circuit,
        private DomainCostReport $costs,
        private array $costEnvironments,
        private FxRateStore $rates,
        private AuditTrail $audit,
        private Clock $clock,
        private OrderLevels $levels,
        private ?\Closure $moved = null,
    ) {
    }

    /**
     * The line, moved to the next registrar, or null when it stays where it is.
     *
     * @param array<string, DomainRegistrar> $registrars provider => adapter
     * @param (\Closure(string): ?CircuitState)|null $nameCheck the best breaker state of the checks that could answer this
     *                                                          name for a registrar; null when none is connected
     */
    public function moveIfDown(RegistrationLine $line, array $registrars, ?\Closure $nameCheck = null): ?RegistrationLine
    {
        $current = $registrars[$line->registrar] ?? null;
        if ($current === null) {
            return null;
        }
        $circuit = new OperationCircuit($this->circuit, OperationCircuit::REGISTER);
        $nameCheck ??= static fn (string $registrar): CircuitState => CircuitState::Closed;
        if ($circuit->state($line->registrar) !== CircuitState::Open && $nameCheck($line->registrar) !== CircuitState::Open) {
            return null;
        }
        $tld = DomainNames::extension($line->domain);
        if (RegistrarChoice::onlyRegistrar($tld) !== null) {
            return null;
        }
        $rates = $this->rates->latestAccepted();
        if ($rates === null) {
            return null;
        }
        $now = $this->clock->now();
        $left = [...$this->store->failedOverFrom($line->orderId, $line->lineNo), $line->registrar];
        foreach (RegistrarChoice::RANKING as $candidate) {
            $adapter = $registrars[$candidate] ?? null;
            if (
                $adapter === null
                || in_array($candidate, $left, true)
                || !RegistrarChoice::canRegister($candidate)
                || !$this->levels->level($candidate, $tld)->takesFailover()
                || $adapter->simulated() !== $current->simulated()
                || ($line->privacy === WhoisPrivacy::Private && !in_array($candidate, WhoisPrivacy::FREE_PRIVACY, true))
                || $circuit->state($candidate) !== CircuitState::Closed
                || $nameCheck($candidate) !== CircuitState::Closed
            ) {
                continue;
            }
            $cost = $this->cost($candidate, $tld, $now);
            if ($cost === null) {
                continue;
            }
            try {
                $converted = Decimal::ceilToInt($rates->rates->convert($cost->minor, $cost->currency, $line->currency));
            } catch (\Throwable) {
                continue;
            }
            if ($converted > $line->priceMinor) {
                continue;
            }
            if (!$this->store->recordFailover($line->orderId, $line->lineNo, $line->registrar, $candidate, $converted, $now)) {
                return null;
            }
            $this->audit->record(AuditEventType::PROVISIONING_REGISTRAR_FAILOVER, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $line->accountId, details: [
                'order_id' => $line->orderId,
                'line_no' => $line->lineNo,
                'from' => $line->registrar,
                'to' => $candidate,
                'extension' => $tld,
                'currency' => strtolower($line->currency->value),
                'cost_minor' => $converted,
                'price_minor' => $line->priceMinor,
            ]);
            if ($this->moved !== null) {
                ($this->moved)($line->registrar, $candidate);
            }

            return $line->withRegistrar($candidate);
        }

        return null;
    }

    /** DX-2: the register cost from an accepted snapshot under 72 hours old, or null. */
    private function cost(string $registrar, string $tld, \DateTimeImmutable $now): ?CostAmount
    {
        $snapshot = $this->costs->latestSnapshot($registrar, $this->costEnvironments[$registrar] ?? 'live', true);
        if ($snapshot === null || $snapshot->fetchedAt <= $now->modify('-' . RegistrarChoice::HEALTHY_HOURS . ' hours')) {
            return null;
        }

        return ($this->costs->items($snapshot->id)[$tld] ?? null)?->register;
    }
}
