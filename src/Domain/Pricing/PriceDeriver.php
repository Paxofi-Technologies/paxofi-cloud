<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Pricing;

use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Money\MoneyOutOfRange;

/**
 * selling price = round_up(convert(cost) × (1 + markup)) (commerce threat
 * model CD-14, PRC-012). The converted cost is rounded up to a whole minor
 * unit before anything else, so every later comparison errs towards cost.
 * A price below converted cost × (1 + minimum margin) is refused.
 *
 * With a profit cap (THREAT-MODEL-DOMAIN-PRICING.md DX-17) a markup price
 * that would earn more than the cap is lowered to converted cost + cap,
 * rounded DOWN to the step, so the profit never exceeds the cap. The margin
 * floor always wins: where cost + cap is below the floor, the price is the
 * floor rounded up to the step (never above the markup price).
 */
final readonly class PriceDeriver
{
    private const int SCALE = 12;

    public function __construct(public BasisPoints $minimumMargin)
    {
    }

    /** @throws BelowMarginFloor|MoneyOutOfRange|\InvalidArgumentException */
    public function derive(int $costMinor, CostCurrency $costCurrency, Currency $target, ExchangeRates $rates, Markup $markup, RoundingStep $step, ?ProfitCap $cap = null): DerivedPrice
    {
        if ($costMinor <= 0) {
            throw new \InvalidArgumentException('Cost must be positive.');
        }
        $converted = Decimal::ceilToInt($rates->convert($costMinor, $costCurrency, $target));
        $marked = Decimal::ceilToInt(self::applyPercentage((string) $converted, $markup->basisPoints));
        $price = $step->roundUp($marked);
        $floor = Decimal::ceilToInt(self::applyPercentage((string) $converted, $this->minimumMargin->value));
        if ($price < $floor) {
            throw new BelowMarginFloor('Derived price is below cost plus the minimum margin.');
        }
        if ($cap !== null) {
            $price = $this->capped($price, $converted, self::capIn($cap, $target, $rates), $step);
        }

        return new DerivedPrice(new Money($price, $target), new Money($converted, $target));
    }

    /**
     * Applies the profit cap (DX-17) to a price that is already at or above
     * the floor for $convertedCost: unchanged when it earns at most the cap,
     * otherwise cost + cap rounded down to the step, or the floor rounded up
     * to the step when that would fall below the floor. The result is never
     * above $price and never below the floor.
     */
    public function capped(int $price, int $convertedCost, int $capMinor, RoundingStep $step): int
    {
        if ($convertedCost <= 0 || $capMinor < 0) {
            throw new \InvalidArgumentException('Cost must be positive and the cap not negative.');
        }
        $ceiling = $convertedCost + $capMinor;
        if ($price <= $ceiling) {
            return $price;
        }
        $floor = Decimal::ceilToInt(self::applyPercentage((string) $convertedCost, $this->minimumMargin->value));
        $candidate = $step->roundDown($ceiling);

        return $candidate >= $floor ? $candidate : min($price, $step->roundUp($floor));
    }

    /**
     * The cap in the target currency's minor units, rounded DOWN so a
     * converted cap never allows more than the USD cap.
     */
    public static function capIn(ProfitCap $cap, Currency $target, ExchangeRates $rates): int
    {
        return Decimal::floorToInt($rates->convert($cap->usdMinor, CostCurrency::USD, $target));
    }

    /**
     * The lowest price allowed for this cost in the target currency: the
     * converted cost plus the minimum margin, rounded up (DX-6). Staff price
     * overrides below it are never charged.
     */
    public function minimumPrice(int $costMinor, CostCurrency $costCurrency, Currency $target, ExchangeRates $rates): int
    {
        if ($costMinor <= 0) {
            throw new \InvalidArgumentException('Cost must be positive.');
        }
        $converted = Decimal::ceilToInt($rates->convert($costMinor, $costCurrency, $target));

        return Decimal::ceilToInt(self::applyPercentage((string) $converted, $this->minimumMargin->value));
    }

    /**
     * $amount × (1 + basisPoints / 10000) as a decimal string.
     *
     * @param numeric-string $amount
     */
    private static function applyPercentage(string $amount, int $basisPoints): string
    {
        return bcdiv(bcmul($amount, (string) (10_000 + $basisPoints), self::SCALE), '10000', self::SCALE);
    }
}
