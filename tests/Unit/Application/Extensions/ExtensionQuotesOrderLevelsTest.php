<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Extensions;

use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Extensions\ExtensionSettings;
use PaxofiCloud\Application\Operations\Switches\OrderLevel;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Domain\Registrar\TldName;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryExtensionSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\PricingFixtures;
use PaxofiCloud\Tests\Support\ScriptedPriceFeed;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-OPERATING-SWITCHES.md OS-14, OS-15, OS-17; OS-T10. */
final class ExtensionQuotesOrderLevelsTest extends TestCase
{
    /** @param array<string, OrderLevel> $levels */
    private function chosen(string $tld, array $levels, ?string $pin = null): ?string
    {
        $at = new \DateTimeImmutable('2026-12-24T02:30:00Z');
        $costs = new InMemoryDomainCostStore();
        // Namecheap is cheapest for .com, then go54 (NGN 13,500 = USD 9.00), then DomainNameAPI.
        $costs->saveSnapshot('domainnameapi', ScriptedPriceFeed::list(['com' => 1000, 'com.ng' => 100]), null, $at);
        $costs->saveSnapshot('namecheap', ScriptedPriceFeed::list(['com' => 800, 'com.ng' => 90]), null, $at);
        $costs->saveSnapshot('go54', ScriptedPriceFeed::list(['com' => 1_350_000, 'com.ng' => 300_000], 'live', CostCurrency::NGN), null, $at);
        $settings = new InMemoryExtensionSettingsStore();
        $settings->pricing = new DomainPricingSettings(new Markup(2500), new BasisPoints(1000), new RoundingStep(1), new RoundingStep(5000));
        if ($pin !== null) {
            $settings->save(new ExtensionSettings(new TldName($tld), pinnedRegistrar: $pin), 'staff', $at);
        }
        $rates = new InMemoryFxRateStore();
        $rates->record(PricingFixtures::rates('1500'), FxRateVerdict::Accepted, $at);

        return (new ExtensionQuotes(['domainnameapi' => 'live', 'namecheap' => 'live', 'go54' => 'live'], $costs, $settings, $rates, new MutableClock(new \DateTimeImmutable('2026-12-24T12:00:00Z')), new FixedOrderLevels($levels)))
            ->checkoutQuote($tld)?->registrar;
    }

    public function testTheCheapestRegistrarThatIsOnGetsTheOrder(): void
    {
        self::assertSame('namecheap', $this->chosen('com', []));
        foreach ([OrderLevel::Backup, OrderLevel::Off, OrderLevel::Paused] as $level) {
            self::assertSame('go54', $this->chosen('com', ['namecheap' => $level]), 'go54 may win on price');
            self::assertSame('domainnameapi', $this->chosen('com', ['namecheap' => $level, 'go54' => $level]));
        }
    }

    public function testDomainNameApiAloneSellsEverythingExceptNigerianExtensionsWhichStayWithGo54(): void
    {
        $levels = ['namecheap' => OrderLevel::Off, 'go54' => OrderLevel::Off];

        self::assertSame('domainnameapi', $this->chosen('com', $levels));
        self::assertSame('go54', $this->chosen('com.ng', $levels));
    }

    public function testNoOtherRegistrarEverSellsANigerianExtension(): void
    {
        self::assertNull($this->chosen('com.ng', ['go54-ng' => OrderLevel::Off]));
        self::assertNull($this->chosen('com.ng', ['go54-ng' => OrderLevel::Paused]));
    }

    public function testAnExtensionNoActiveRegistrarSellsIsNotSold(): void
    {
        self::assertNull($this->chosen('com', ['domainnameapi' => OrderLevel::Paused, 'namecheap' => OrderLevel::Backup, 'go54' => OrderLevel::Off]));
    }

    public function testAPinToARegistrarThatIsNotOnIsNotUsed(): void
    {
        self::assertSame('domainnameapi', $this->chosen('com', [], 'domainnameapi'));
        self::assertSame('go54', $this->chosen('com', ['domainnameapi' => OrderLevel::Backup, 'namecheap' => OrderLevel::Off], 'domainnameapi'));
    }
}
