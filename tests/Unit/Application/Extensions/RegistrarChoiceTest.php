<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Extensions;

use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PaxofiCloud\Application\Extensions\RegistrarOffer;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\DecimalRate;
use PaxofiCloud\Domain\Pricing\ExchangeRates;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Domain\Registrar\TldName;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-PRICING.md DX-2, DX-3, DX-16, GO-12, GO-13 / DX-T12, DX-T14, GO-T11, GO-T12. */
final class RegistrarChoiceTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-10-25T12:00:00Z');
    }

    private function offer(string $registrar, int $register, string $age = '-1 hour', CostCurrency $currency = CostCurrency::USD, string $tld = 'com'): RegistrarOffer
    {
        return new RegistrarOffer(
            $registrar,
            new TldCost(new TldName($tld), CostAmount::ofMinor($currency, $register), CostAmount::ofMinor($currency, $register + 100), null, null, 1, 10, 'active'),
            $this->now->modify($age),
        );
    }

    public function testTheCheapestHealthyOfferWinsAndTiesGoToTheRanking(): void
    {
        $choice = RegistrarChoice::choose([$this->offer('dynadot', 1000), $this->offer('namecheap', 900), $this->offer('domainnameapi', 900)], null, $this->now);

        self::assertSame('domainnameapi', $choice->chosen?->registrar, 'tie at 900: DomainNameAPI ranks first');
        self::assertSame(['domainnameapi', 'namecheap', 'dynadot'], array_map(static fn (RegistrarOffer $o): string => $o->registrar, $choice->healthy));
        self::assertFalse($choice->pinUnavailable);
    }

    public function testStaleNonUsdAndUnknownOffersAreNotHealthy(): void
    {
        $choice = RegistrarChoice::choose([
            $this->offer('namecheap', 500, '-73 hours'),
            $this->offer('dynadot', 400, '-1 hour', CostCurrency::EUR),
            $this->offer('somebody', 300),
            $this->offer('domainnameapi', 1200, '-71 hours'),
        ], null, $this->now);

        self::assertSame('domainnameapi', $choice->chosen?->registrar);
        self::assertCount(1, $choice->healthy);
        self::assertNull(RegistrarChoice::choose([$this->offer('namecheap', 500, '-80 hours')], null, $this->now)->chosen);
    }

    public function testAHealthyPinWinsAndAnUnhealthyPinFallsBackToTheCheapest(): void
    {
        $offers = [$this->offer('domainnameapi', 900), $this->offer('go54', 1100), $this->offer('namecheap', 800, '-100 hours')];

        $pinned = RegistrarChoice::choose($offers, 'go54', $this->now);
        self::assertSame('go54', $pinned->chosen?->registrar);
        self::assertFalse($pinned->pinUnavailable);

        $stale = [$this->offer('domainnameapi', 900, '-100 hours'), $this->offer('go54', 1100)];
        $fallback = RegistrarChoice::choose($stale, 'domainnameapi', $this->now);
        self::assertSame('go54', $fallback->chosen?->registrar);
        self::assertTrue($fallback->pinUnavailable);
    }

    public function testOnlyARegistrarWeCanRegisterWithIsChosen(): void
    {
        // DX-16, DX-T14: every ranked registrar can register now; one outside the ranking is never chosen or compared.
        $offers = [$this->offer('compare-only', 650), $this->offer('domainnameapi', 1000)];

        $choice = RegistrarChoice::choose($offers, null, $this->now);
        self::assertSame('domainnameapi', $choice->chosen?->registrar);
        self::assertSame(['domainnameapi'], array_map(static fn (RegistrarOffer $o): string => $o->registrar, $choice->healthy), 'an unknown registrar is ignored');

        $pinned = RegistrarChoice::choose($offers, 'compare-only', $this->now);
        self::assertSame(['domainnameapi', true], [$pinned->chosen?->registrar, $pinned->pinUnavailable], 'an old pin to a registrar we cannot register with is ignored');

        $none = RegistrarChoice::choose([$this->offer('compare-only', 800)], null, $this->now);
        self::assertSame('namecheap', RegistrarChoice::choose([$this->offer('namecheap', 700), $this->offer('domainnameapi', 1000)], null, $this->now)->chosen?->registrar, 'PV-84: Namecheap can register');
        self::assertSame('dynadot', RegistrarChoice::choose([$this->offer('dynadot', 700), $this->offer('domainnameapi', 1000)], null, $this->now)->chosen?->registrar, 'PV-92: Dynadot can register');
        self::assertSame('spaceship', RegistrarChoice::choose([$this->offer('spaceship', 700), $this->offer('domainnameapi', 1000)], null, $this->now)->chosen?->registrar, 'PV-101: Spaceship can register');
        self::assertNull($none->chosen, 'not sold when nobody we can register with prices it');
        self::assertCount(0, $none->healthy);

        self::assertSame(['domainnameapi', 'go54', 'namecheap', 'dynadot', 'spaceship'], RegistrarChoice::REGISTERS);
        foreach (RegistrarChoice::REGISTERS as $registrar) {
            self::assertContains($registrar, RegistrarChoice::RANKING);
        }
    }

    private static function rates(string $ngn = '1500'): ExchangeRates
    {
        return new ExchangeRates(['USD' => new DecimalRate('1'), 'NGN' => new DecimalRate($ngn), 'EUR' => new DecimalRate('0.9')], 'test', new \DateTimeImmutable('2026-10-25T00:00:00Z'));
    }

    public function testANairaCostCompetesInUsdOnlyWithAnAcceptedRateSet(): void
    {
        // go54 .com.ng at NGN 4,500.00 = USD 3.00 at 1,500 per USD; DomainNameAPI at USD 3.50.
        $offers = [$this->offer('domainnameapi', 350), $this->offer('go54', 450_000, '-1 hour', CostCurrency::NGN)];

        self::assertSame('go54', RegistrarChoice::choose($offers, null, $this->now, self::rates())->chosen?->registrar);
        self::assertSame('domainnameapi', RegistrarChoice::choose($offers, null, $this->now)->chosen?->registrar, 'no rate set: only USD offers compare');
        self::assertCount(1, RegistrarChoice::choose($offers, null, $this->now)->healthy);
    }

    public function testAConvertedCostIsRoundedUpSoATieGoesToTheRanking(): void
    {
        // NGN 4,500.01 at 1,500 is 300.0067 cents, rounded up to 301: dearer than DomainNameAPI's 300.
        $offers = [$this->offer('go54', 450_001, '-1 hour', CostCurrency::NGN), $this->offer('domainnameapi', 301)];
        $choice = RegistrarChoice::choose($offers, null, $this->now, self::rates());

        self::assertSame('domainnameapi', $choice->chosen?->registrar, 'tie at 301 cents: DomainNameAPI ranks before go54');
        self::assertSame(['domainnameapi', 'go54'], array_map(static fn (RegistrarOffer $o): string => $o->registrar, $choice->healthy));
    }

    public function testGo54CanBePinnedAndFallsBackWhenItsCostsAreStale(): void
    {
        $fresh = [$this->offer('domainnameapi', 200), $this->offer('go54', 450_000, '-1 hour', CostCurrency::NGN)];
        $pinned = RegistrarChoice::choose($fresh, 'go54', $this->now, self::rates());
        self::assertSame('go54', $pinned->chosen?->registrar, 'GO-4: the pin wins over a cheaper USD offer');
        self::assertFalse($pinned->pinUnavailable);

        $stale = [$this->offer('domainnameapi', 200), $this->offer('go54', 450_000, '-73 hours', CostCurrency::NGN)];
        $fallback = RegistrarChoice::choose($stale, 'go54', $this->now, self::rates());
        self::assertSame('domainnameapi', $fallback->chosen?->registrar, '.ng stays on sale');
        self::assertTrue($fallback->pinUnavailable);
    }

    /** @return list<string> */
    private static function names(RegistrarChoice $choice): array
    {
        return array_map(static fn (RegistrarOffer $o): string => $o->registrar, $choice->healthy);
    }

    public function testNigerianExtensionsAreSoldThroughGo54Only(): void
    {
        foreach (['ng', 'com.ng', 'name.ng', 'edu.ng'] as $tld) {
            $offers = [
                $this->offer('domainnameapi', 100, tld: $tld),
                $this->offer('namecheap', 100, tld: $tld),
                $this->offer('go54', 900_000, '-1 hour', CostCurrency::NGN, $tld),
            ];
            $choice = RegistrarChoice::choose($offers, null, $this->now, self::rates());

            self::assertSame('go54', $choice->chosen?->registrar, $tld . ': go54 even when a USD offer is cheaper');
            self::assertSame(['go54'], self::names($choice), $tld . ': other registrars are never listed');
        }
        self::assertSame('go54', RegistrarChoice::onlyRegistrar('COM.NG'));
        self::assertNull(RegistrarChoice::onlyRegistrar('com'));
        self::assertNull(RegistrarChoice::onlyRegistrar('ng.com'), 'only the last label counts');
        self::assertNull(RegistrarChoice::onlyRegistrar('africa'));
    }

    public function testANigerianExtensionWithoutAHealthyGo54OfferIsNotSold(): void
    {
        $usdOnly = [$this->offer('domainnameapi', 100, tld: 'com.ng')];
        self::assertNull(RegistrarChoice::choose($usdOnly, null, $this->now, self::rates())->chosen, 'no fallback to another registrar');

        $stale = [$this->offer('domainnameapi', 100, tld: 'ng'), $this->offer('go54', 450_000, '-73 hours', CostCurrency::NGN, 'ng')];
        self::assertNull(RegistrarChoice::choose($stale, null, $this->now, self::rates())->chosen, 'stale go54 list');

        $fresh = [$this->offer('domainnameapi', 100, tld: 'ng'), $this->offer('go54', 450_000, '-1 hour', CostCurrency::NGN, 'ng')];
        self::assertNull(RegistrarChoice::choose($fresh, null, $this->now)->chosen, 'no accepted rate set to convert the NGN cost');
    }

    public function testAnOldPinToAnotherRegistrarIsIgnoredForNigerianExtensions(): void
    {
        $offers = [$this->offer('domainnameapi', 100, tld: 'com.ng'), $this->offer('go54', 450_000, '-1 hour', CostCurrency::NGN, 'com.ng')];
        $choice = RegistrarChoice::choose($offers, 'domainnameapi', $this->now, self::rates());

        self::assertSame('go54', $choice->chosen?->registrar);
        self::assertTrue($choice->pinUnavailable, 'the stale pin is flagged for staff');
    }
}
