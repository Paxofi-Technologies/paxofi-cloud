<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

use PaxofiCloud\Application\Contracts\CircuitState;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DomainCostReport;
use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PaxofiCloud\Application\Operations\Switches\OrderLevels;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Pricing\Decimal;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Domain\Registrar\CostAmount;

/**
 * Whether a registration could move to a registrar without a loss
 * (THREAT-MODEL-PROVISIONING.md PV-313 to PV-317, OS-17). Used by failover
 * for paid orders and by checkout before an order is taken
 * (THREAT-MODEL-COMMERCE.md CD-31), so the two always agree. Breakers are
 * only read (PV-375). The name check is the caller's to judge (PV-377).
 */
final readonly class FailoverRules
{
    /** @param array<string, string> $costEnvironments provider => cost snapshot environment */
    public function __construct(
        private ProviderCircuit $circuit,
        private DomainCostReport $costs,
        private array $costEnvironments,
        private FxRateStore $rates,
        private Clock $clock,
        private OrderLevels $levels,
    ) {
    }

    /**
     * The registrar's register cost in the order currency, rounded up, when
     * it may take the registration at this price; null when it may not.
     */
    public function costAt(string $candidate, string $tld, bool $private, Currency $currency, int $priceMinor): ?int
    {
        if (
            RegistrarChoice::onlyRegistrar($tld) !== null
            || !RegistrarChoice::canRegister($candidate)
            || !$this->levels->level($candidate, $tld)->takesFailover()
            || ($private && !in_array($candidate, WhoisPrivacy::FREE_PRIVACY, true))
            || (new OperationCircuit($this->circuit, OperationCircuit::REGISTER))->state($candidate) !== CircuitState::Closed
        ) {
            return null;
        }
        $rates = $this->rates->latestAccepted();
        $cost = $rates === null ? null : $this->cost($candidate, $tld);
        if ($rates === null || $cost === null) {
            return null;
        }
        try {
            $converted = Decimal::ceilToInt($rates->rates->convert($cost->minor, $cost->currency, $currency));
        } catch (\Throwable) {
            return null;
        }

        return $converted > $priceMinor ? null : $converted;
    }

    /** DX-2: the register cost from an accepted snapshot under 72 hours old, or null. */
    private function cost(string $registrar, string $tld): ?CostAmount
    {
        $snapshot = $this->costs->latestSnapshot($registrar, $this->costEnvironments[$registrar] ?? 'live', true);
        if ($snapshot === null || $snapshot->fetchedAt <= $this->clock->now()->modify('-' . RegistrarChoice::HEALTHY_HOURS . ' hours')) {
            return null;
        }

        return ($this->costs->items($snapshot->id)[$tld] ?? null)?->register;
    }
}
