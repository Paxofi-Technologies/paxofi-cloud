<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\DomainPriceFeed;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Domain\Registrar\TldCostList;
use PaxofiCloud\Domain\Registrar\TldName;

/** Returns or throws scripted results in order; any call beyond the script fails the test. */
final class ScriptedPriceFeed implements DomainPriceFeed
{
    /** @var list<TldCostList|RegistrarUnavailable> */
    private array $script = [];
    public int $calls = 0;

    public function provider(): string
    {
        return 'domainnameapi';
    }

    public function then(TldCostList|RegistrarUnavailable $result): self
    {
        $this->script[] = $result;

        return $this;
    }

    public function fetchAll(): TldCostList
    {
        $this->calls++;
        $next = array_shift($this->script) ?? throw new \LogicException('Unexpected price feed call.');
        if ($next instanceof RegistrarUnavailable) {
            throw $next;
        }

        return $next;
    }

    /** @param array<string, int> $registerMinorByTld renew = register + 100 */
    public static function list(array $registerMinorByTld, string $environment = 'live', CostCurrency $currency = CostCurrency::USD): TldCostList
    {
        $items = [];
        foreach ($registerMinorByTld as $tld => $minor) {
            $items[] = new TldCost(new TldName($tld), CostAmount::ofMinor($currency, $minor), CostAmount::ofMinor($currency, $minor + 100), null, null, 1, 10, 'active');
        }

        return new TldCostList($items, [], $environment);
    }

    /**
     * GO-13: Nigerian extensions are sold through go54 only. Saves the USD
     * costs for every other extension as DomainNameAPI's list and the `.ng`
     * ones as go54's list in NGN at 1,500 per USD (the rate the tests accept),
     * so the derived selling prices are the same as for the USD cost.
     *
     * @param array<string, int> $usdRegisterCentsByTld renew = register + 100 cents
     */
    public static function saveSplit(InMemoryDomainCostStore $store, array $usdRegisterCentsByTld, \DateTimeImmutable $at): void
    {
        $usd = [];
        $ngn = [];
        foreach ($usdRegisterCentsByTld as $tld => $cents) {
            $tld = (string) $tld;
            if ($tld === 'ng' || str_ends_with($tld, '.ng')) {
                $ngn[] = new TldCost(new TldName($tld), CostAmount::ofMinor(CostCurrency::NGN, $cents * 1500), CostAmount::ofMinor(CostCurrency::NGN, ($cents + 100) * 1500), null, null, 1, 10, 'active');
            } else {
                $usd[$tld] = $cents;
            }
        }
        $store->saveSnapshot('domainnameapi', self::list($usd), null, $at);
        if ($ngn !== []) {
            $store->saveSnapshot('go54', new TldCostList($ngn, [], 'live'), null, $at);
        }
    }
}
