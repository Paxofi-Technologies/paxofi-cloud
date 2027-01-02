<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Pricing;

use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\PriceDeriver;
use PaxofiCloud\Domain\Pricing\ProfitCap;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Tests\Support\PricingFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The profit cap (THREAT-MODEL-DOMAIN-PRICING.md DX-17, DX-T15): 12% markup,
 * 7% minimum margin and a USD 1.50 cap, at the illustrative ₦1500 per dollar
 * of PricingFixtures. Not real prices.
 */
final class ProfitCapTest extends TestCase
{
    private PriceDeriver $deriver;

    protected function setUp(): void
    {
        $this->deriver = new PriceDeriver(new BasisPoints(700));
    }

    /** @return iterable<string, array{int, int, int}> cost cents, USD step cents, expected price cents */
    public static function usdPrices(): iterable
    {
        // Under the cap the markup price is unchanged.
        yield '$8.00: 12% is $0.96' => [800, 1, 896];
        yield '$12.50: 12% is exactly $1.50' => [1_250, 1, 1_400];
        // .com at the registry fee: 12% is $1.35 at a 1-cent step, under the cap.
        yield '$11.17 at 1 cent' => [1_117, 1, 1_252];
        // The same cost at a 50-cent step rounds up to $13.00 ($1.83); the cap brings it to $12.50 ($1.33).
        yield '$11.17 at 50 cents' => [1_117, 50, 1_250];
        // Over the cap: cost + $1.50.
        yield '$15.00: 12% would be $1.80' => [1_500, 1, 1_650];
        yield '$20.00: 12% would be $2.40' => [2_000, 1, 2_150];
        // Rounded down to the step, so never over the cap.
        yield '$15.00 at 50 cents' => [1_500, 50, 1_650];
        yield '$15.20 at 50 cents' => [1_520, 50, 1_650];
        // Above $21.43 the 7% floor is more than $1.50 and wins.
        yield '$30.00: floor $32.10 beats cap $31.50' => [3_000, 1, 3_210];
        yield '$30.00 at 50 cents: floor rounded up' => [3_000, 50, 3_250];
    }

    #[DataProvider('usdPrices')]
    public function testTheCapLowersOnlyPricesThatEarnMoreThanIt(int $cost, int $step, int $expected): void
    {
        $price = $this->deriver->derive($cost, CostCurrency::USD, Currency::USD, PricingFixtures::rates(), new Markup(1_200), new RoundingStep($step), new ProfitCap(150));

        self::assertSame($expected, $price->price->minorUnits);
    }

    public function testWithoutACapNothingChanges(): void
    {
        $with = $this->deriver->derive(2_000, CostCurrency::USD, Currency::USD, PricingFixtures::rates(), new Markup(1_200), new RoundingStep(1));

        self::assertSame(2_240, $with->price->minorUnits);
    }

    public function testTheCappedPriceIsNeverBelowTheFloorNorAboveTheMarkupPrice(): void
    {
        $rates = PricingFixtures::rates();
        foreach ([100, 499, 1_117, 1_250, 1_251, 2_143, 2_144, 5_000, 9_999] as $cost) {
            foreach ([1, 10, 50, 100] as $step) {
                $plain = $this->deriver->derive($cost, CostCurrency::USD, Currency::USD, $rates, new Markup(1_200), new RoundingStep($step))->price->minorUnits;
                $capped = $this->deriver->derive($cost, CostCurrency::USD, Currency::USD, $rates, new Markup(1_200), new RoundingStep($step), new ProfitCap(150))->price->minorUnits;
                $floor = $this->deriver->minimumPrice($cost, CostCurrency::USD, Currency::USD, $rates);

                self::assertLessThanOrEqual($plain, $capped, "cost {$cost}, step {$step}");
                self::assertGreaterThanOrEqual($floor, $capped, "cost {$cost}, step {$step}");
                if ($cost + 150 >= $floor + $step) {
                    self::assertLessThanOrEqual($cost + 150, $capped, "cost {$cost}, step {$step}");
                }
            }
        }
    }

    public function testANairaCapIsTheDollarCapConvertedAndRoundedDown(): void
    {
        // $1.50 at ₦1500 = ₦2,250.
        self::assertSame(225_000, PriceDeriver::capIn(new ProfitCap(150), Currency::NGN, PricingFixtures::rates()));
        self::assertSame(150, PriceDeriver::capIn(new ProfitCap(150), Currency::USD, PricingFixtures::rates()));
    }

    public function testANairaMarkupPriceIsCappedInNaira(): void
    {
        // $15.00 → ₦22,500; +12% = ₦25,200; cap = ₦22,500 + ₦2,250 = ₦24,750, on the ₦50 step.
        $price = $this->deriver->derive(1_500, CostCurrency::USD, Currency::NGN, PricingFixtures::rates(), new Markup(1_200), new RoundingStep(5_000), new ProfitCap(150));

        self::assertSame(2_475_000, $price->price->minorUnits);
    }

    public function testTheCapIsBounded(): void
    {
        self::assertSame(1, (new ProfitCap(1))->usdMinor);
        self::assertSame(ProfitCap::MAX, (new ProfitCap(ProfitCap::MAX))->usdMinor);
        foreach ([0, -1, ProfitCap::MAX + 1] as $bad) {
            try {
                new ProfitCap($bad);
                self::fail("accepted {$bad}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRoundingDownKeepsWholeSteps(): void
    {
        self::assertSame(1_650, (new RoundingStep(50))->roundDown(1_670));
        self::assertSame(1_650, (new RoundingStep(50))->roundDown(1_650));
        self::assertSame(1_670, (new RoundingStep(1))->roundDown(1_670));
    }
}
