<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Extensions;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Extensions\ExtensionChangeRefused;
use PaxofiCloud\Application\Extensions\ExtensionSettings;
use PaxofiCloud\Application\Extensions\ExtensionsAdmin;
use PaxofiCloud\Application\Operations\Switches\OrderLevel;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\DecimalRate;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\ExchangeRates;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Domain\Registrar\TldName;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryExtensionSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedPriceFeed;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** The Domain extensions page (THREAT-MODEL-DOMAIN-PRICING.md DX-2 to DX-13, GO-12, GO-13 / DX-T8, DX-T9, DX-T10, GO-T11, GO-T12). */
final class ExtensionsAdminTest extends TestCase
{
    private const string CATALOGUE = 'c0000000000000000000000000000000';
    private const string FINANCE = 'f0000000000000000000000000000000';
    private const string SUPPORT = 'e0000000000000000000000000000000';

    private InMemoryDomainCostStore $costs;
    private InMemoryExtensionSettingsStore $settings;
    private InMemoryFxRateStore $rates;
    private InMemoryAuditLog $audit;
    private ScriptedRateLimiter $limiter;
    private ExtensionsAdmin $admin;
    private StaffAuthorizer $authorizer;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::CATALOGUE, 'active', StaffRole::Catalogue);
        $directory->add(self::FINANCE, 'active', StaffRole::Finance);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $this->costs = new InMemoryDomainCostStore();
        $this->settings = new InMemoryExtensionSettingsStore();
        $this->rates = new InMemoryFxRateStore();
        $this->audit = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
        $clock = new MutableClock(new \DateTimeImmutable('2026-10-25T12:00:00Z'));
        $trail = AuditFixtures::trail($this->audit);
        $this->authorizer = new StaffAuthorizer($directory, $trail);
        $this->admin = new ExtensionsAdmin(
            ['domainnameapi' => 'live', 'namecheap' => 'live', 'compare-only' => 'live'],
            $this->authorizer,
            $this->costs,
            $this->settings,
            $this->rates,
            $this->limiter,
            static fn (string $staffId, string $code): bool => $code === '123456',
            $clock,
            $trail,
            $this->levels = new FixedOrderLevels(),
        );
        $at = new \DateTimeImmutable('2026-10-25T02:30:00Z');
        $this->costs->saveSnapshot('domainnameapi', ScriptedPriceFeed::list(['com' => 1000, 'ng' => 900]), null, $at);
        // DX-16: a registrar outside the ranking is never chosen or compared.
        $this->costs->saveSnapshot('namecheap', ScriptedPriceFeed::list(['com' => 1100]), null, $at);
        $this->costs->saveSnapshot('compare-only', ScriptedPriceFeed::list(['com' => 900, 'xyz' => 199]), null, $at);
    }

    private FixedOrderLevels $levels;

    private function price(): void
    {
        $this->settings->pricing = new DomainPricingSettings(new Markup(2500), new BasisPoints(1000), new RoundingStep(1), new RoundingStep(5000));
        $this->rates->record(new ExchangeRates(['USD' => new DecimalRate('1'), 'NGN' => new DecimalRate('1500'), 'EUR' => new DecimalRate('0.9')], 'test', new \DateTimeImmutable('2026-10-25T00:00:00Z')), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-10-25T01:00:00Z'));
    }

    public function testListsEveryExtensionWithTheChosenRegistrarAndPrices(): void
    {
        $this->price();
        $this->settings->save(new ExtensionSettings(new TldName('ng'), featuredOrder: 1, label: 'hot'), self::CATALOGUE, new \DateTimeImmutable());

        $view = $this->admin->overview(self::CATALOGUE, AuditFixtures::client());

        self::assertTrue($view['can_manage']);
        self::assertSame(3, $view['total']);
        self::assertSame(['ng', 'com', 'xyz'], array_column($view['rows'], 'tld'), 'featured first, then alphabetical');
        $com = $view['rows'][1];
        self::assertSame('domainnameapi', $com['chosen_registrar'], 'DX-16: the cheapest healthy offer we can register with; the unknown registrar is cheaper but ignored');
        self::assertSame(['domainnameapi', 'namecheap'], array_column($com['offers'], 'registrar'), 'every healthy offer from a ranked registrar is shown');
        self::assertNull($view['rows'][2]['chosen_registrar'], 'only an unknown registrar prices .xyz, so it is not sold');
        self::assertNull($view['rows'][2]['usd']);
        self::assertSame([], array_column($view['rows'][2]['offers'], 'registrar'));
        self::assertSame(['domainnameapi', 'namecheap'], $view['registrars'], 'only a registrar we can register with may be pinned');
        self::assertSame(1250, $com['usd']['register'] ?? null);
        self::assertSame(1_875_000, $com['ngn']['register'] ?? null);
        self::assertSame(30, $com['grace_days']);
        self::assertSame('hot', $view['rows'][0]['label']);
        self::assertSame([], $this->audit->types(), 'reading is not audited');
    }

    public function testNothingIsPricedUntilSettingsAndARateExist(): void
    {
        $view = $this->admin->overview(self::CATALOGUE, AuditFixtures::client(), 'com');

        self::assertNull($view['pricing']);
        self::assertNull($view['fx']);
        self::assertSame(['com'], array_column($view['rows'], 'tld'));
        self::assertNull($view['rows'][0]['usd']);
        self::assertSame('domainnameapi', $view['rows'][0]['chosen_registrar']);
        // Staff still see the chosen registrar's cost before any pricing exists.
        $cost = $view['rows'][0]['cost'] ?? [];
        self::assertIsInt($cost['register'] ?? null);
        self::assertSame(['register', 'renew', 'transfer', 'restore'], array_keys($cost));
    }

    public function testANigerianExtensionUsesGo54OnlyAndShowsItsCostInUsd(): void
    {
        // GO-12 / GO-T11: NGN 1,200.00 = USD 0.80 at 1,500 per USD, cheaper than DomainNameAPI's USD 9.00 for .ng.
        $admin = new ExtensionsAdmin(
            ['domainnameapi' => 'live', 'namecheap' => 'live', 'dynadot' => 'live', 'go54' => 'live'],
            $this->authorizer,
            $this->costs,
            $this->settings,
            $this->rates,
            $this->limiter,
            static fn (string $staffId, string $code): bool => false,
            new MutableClock(new \DateTimeImmutable('2026-10-25T12:00:00Z')),
            AuditFixtures::trail($this->audit),
            new FixedOrderLevels(),
        );
        $this->costs->saveSnapshot('go54', ScriptedPriceFeed::list(['ng' => 120_000], 'live', CostCurrency::NGN), null, new \DateTimeImmutable('2026-10-25T02:30:00Z'));

        $unpriced = $admin->overview(self::CATALOGUE, AuditFixtures::client(), 'ng');
        self::assertNull($unpriced['rows'][0]['chosen_registrar'], 'GO-13: no accepted rate, so go54 cannot be priced and DomainNameAPI is never used for .ng');
        self::assertSame([], $unpriced['rows'][0]['offers']);
        self::assertSame('go54', $unpriced['rows'][0]['only_registrar']);
        self::assertContains('go54', $unpriced['registrars'], 'go54 can be pinned');

        $this->price();
        $row = $admin->overview(self::CATALOGUE, AuditFixtures::client(), 'ng')['rows'][0];
        self::assertSame('go54', $row['chosen_registrar']);
        self::assertSame([['registrar' => 'go54', 'register' => 120_000, 'renew' => 120_100, 'currency' => 'NGN', 'new_orders' => 'on']], $row['offers'], 'DomainNameAPI is not offered for .ng');
        self::assertSame(80, $row['cost']['register'] ?? null, 'the grey cost hint is in USD cents, rounded up');
        self::assertSame(81, $row['cost']['renew'] ?? null, 'NGN 1,201.00 is 80.07 cents, rounded up');
        self::assertSame(100, $row['usd']['register'] ?? null, '25% markup on 80 cents');
    }

    public function testFinanceReadsSupportIsDeniedAndOnlyCatalogueChanges(): void
    {
        self::assertFalse($this->admin->overview(self::FINANCE, AuditFixtures::client())['can_manage']);
        foreach ([
            fn () => $this->admin->overview(self::SUPPORT, AuditFixtures::client()),
            fn () => $this->admin->saveExtension(self::FINANCE, AuditFixtures::client(), ['tld' => 'com', 'label' => 'sale']),
            fn () => $this->admin->savePricing(self::FINANCE, AuditFixtures::client(), ['code' => '123456']),
        ] as $call) {
            try {
                $call();
                self::fail('expected StaffPermissionDenied');
            } catch (StaffPermissionDenied) {
            }
        }
        self::assertSame([], $this->settings->extensions);
    }

    public function testAPinWinsAndIsAuditedWithTheNewState(): void
    {
        // go54 costs more than DomainNameAPI for .com; the pin still wins.
        $admin = new ExtensionsAdmin(
            ['domainnameapi' => 'live', 'namecheap' => 'live', 'dynadot' => 'live', 'go54' => 'live'],
            $this->authorizer,
            $this->costs,
            $this->settings,
            $this->rates,
            $this->limiter,
            static fn (string $staffId, string $code): bool => false,
            new MutableClock(new \DateTimeImmutable('2026-10-25T12:00:00Z')),
            AuditFixtures::trail($this->audit),
            new FixedOrderLevels(),
        );
        $this->costs->saveSnapshot('go54', ScriptedPriceFeed::list(['com' => 1200]), null, new \DateTimeImmutable('2026-10-25T02:30:00Z'));
        $admin->saveExtension(self::CATALOGUE, AuditFixtures::client(), ['tld' => 'com', 'pinned_registrar' => 'go54', 'featured_order' => 3, 'label' => 'sale', 'grace_days' => 40, 'grace_fee' => 0, 'redemption_days' => 30, 'redemption_fee' => 8000]);

        $view = $admin->overview(self::CATALOGUE, AuditFixtures::client(), 'com');
        $row = $view['rows'][0];
        self::assertSame(['domainnameapi', 'namecheap', 'dynadot', 'go54'], $view['registrars']);
        self::assertSame('go54', $row['chosen_registrar']);
        self::assertFalse($row['pin_unavailable']);
        self::assertSame(40, $row['grace_days']);
        self::assertSame(8000, $row['redemption_fee']);
        self::assertSame([AuditEventType::DOMAIN_EXTENSION_CHANGED], $this->audit->types());
    }

    public function testPrivacyCanBeSwitchedOffPerExtensionAndIsShownAndAudited(): void
    {
        $this->price();
        $before = $this->admin->overview(self::CATALOGUE, AuditFixtures::client(), 'com')['rows'][0];
        self::assertTrue($before['privacy_offered'], 'PV-102: on unless staff switch it off');
        self::assertTrue($before['privacy_available'], 'DomainNameAPI offers free privacy');

        // PV-108 (1)
        $this->admin->saveExtension(self::CATALOGUE, AuditFixtures::client(), ['tld' => 'com', 'privacy_offered' => false]);

        $after = $this->admin->overview(self::CATALOGUE, AuditFixtures::client(), 'com')['rows'][0];
        self::assertFalse($after['privacy_offered']);
        self::assertFalse($after['privacy_available']);
        self::assertSame('off', $this->audit->events[0]->details['privacy'] ?? null);
    }

    public function testANigerianExtensionIsPrivateByTheRegistry(): void
    {
        $this->price();
        $ng = $this->admin->overview(self::CATALOGUE, AuditFixtures::client(), 'ng')['rows'][0];
        self::assertTrue($ng['privacy_offered']);
        self::assertTrue($ng['privacy_available'], 'PV-112: private by the .ng registry, although go54 has no free privacy');
        self::assertTrue($ng['privacy_by_registry']);
        self::assertFalse($this->admin->overview(self::CATALOGUE, AuditFixtures::client(), 'com')['rows'][0]['privacy_by_registry']);
    }

    public function testAPinToARegistrarWeCannotRegisterWithIsRefusedAndAnOldOneIsIgnored(): void
    {
        // DX-16, DX-T14: every ranked registrar can register now, so an unknown one stands in; it is refused as invalid.
        foreach (['compare-only'] as $pin) {
            try {
                $this->admin->saveExtension(self::CATALOGUE, AuditFixtures::client(), ['tld' => 'com', 'pinned_registrar' => $pin]);
                self::fail('a pin to ' . $pin . ' was saved');
            } catch (ExtensionChangeRefused $e) {
                self::assertSame(ExtensionChangeRefused::INVALID, $e->reason);
            }
        }
        self::assertSame([], $this->settings->extensions);
        self::assertSame([], $this->audit->types());

        // An old pin to a registrar we cannot register with is ignored and flagged: RegistrarChoiceTest, now that every ranked registrar can register.
    }

    public function testAPinToAnotherRegistrarIsRefusedForANigerianExtension(): void
    {
        foreach (['domainnameapi', 'namecheap'] as $pin) {
            try {
                $this->admin->saveExtension(self::CATALOGUE, AuditFixtures::client(), ['tld' => 'com.ng', 'pinned_registrar' => $pin]);
                self::fail('a non-go54 pin was saved for .com.ng');
            } catch (ExtensionChangeRefused $e) {
                self::assertSame(ExtensionChangeRefused::REGISTRAR_NOT_ALLOWED, $e->reason);
            }
        }
        self::assertNull($this->settings->all()['com.ng'] ?? null, 'nothing was written');
        self::assertSame([], $this->audit->types());

        $this->admin->saveExtension(self::CATALOGUE, AuditFixtures::client(), ['tld' => 'com.ng', 'pinned_registrar' => 'go54']);
        $this->admin->saveExtension(self::CATALOGUE, AuditFixtures::client(), ['tld' => 'ng', 'pinned_registrar' => null]);
        self::assertSame('go54', $this->settings->all()['com.ng']->pinnedRegistrar ?? null);
        self::assertSame([AuditEventType::DOMAIN_EXTENSION_CHANGED, AuditEventType::DOMAIN_EXTENSION_CHANGED], $this->audit->types());
    }

    public function testStaffPricesAndCategoryAreSavedAuditedAndShown(): void
    {
        $this->price();
        // Cost USD 10.00 (DomainNameAPI), floor +10%: USD 11.00 / NGN 16,500.
        $this->admin->saveExtension(self::CATALOGUE, AuditFixtures::client(), [
            'tld' => 'com', 'category' => 'business',
            'prices' => ['usd' => ['register' => 1199, 'renew' => null], 'ngn' => ['register' => 1_700_000]],
        ]);

        $row = $this->admin->overview(self::CATALOGUE, AuditFixtures::client(), 'com')['rows'][0];
        self::assertSame(1199, $row['usd']['register'] ?? null, 'staff USD price');
        self::assertSame(1_700_000, $row['ngn']['register'] ?? null, 'staff NGN price');
        self::assertSame(1375, $row['usd']['renew'] ?? null, 'no override: markup price');
        self::assertSame('business', $row['category']);
        self::assertSame(['register' => 1199, 'renew' => null, 'transfer' => null], $row['overrides']['usd']);
        self::assertSame([], $row['overrides_ignored']);
        self::assertSame([AuditEventType::DOMAIN_EXTENSION_CHANGED], $this->audit->types());
    }

    public function testAStaffPriceBelowCostPlusMinimumMarginIsRefused(): void
    {
        $this->price();
        foreach ([['usd' => ['register' => 1099]], ['ngn' => ['register' => 1_649_999]], ['usd' => ['transfer' => 5000]]] as $prices) {
            try {
                $this->admin->saveExtension(self::CATALOGUE, AuditFixtures::client(), ['tld' => 'com', 'prices' => $prices]);
                self::fail('expected below_floor');
            } catch (ExtensionChangeRefused $e) {
                self::assertSame(ExtensionChangeRefused::BELOW_FLOOR, $e->reason);
            }
        }
        self::assertSame([], $this->settings->extensions);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badExtensionInput(): iterable
    {
        yield 'unknown registrar' => [['tld' => 'com', 'pinned_registrar' => 'evil']];
        yield 'unknown label' => [['tld' => 'com', 'label' => '<b>']];
        yield 'too many days' => [['tld' => 'com', 'grace_days' => 91]];
        yield 'negative fee' => [['tld' => 'com', 'redemption_fee' => -1]];
        yield 'text number' => [['tld' => 'com', 'grace_days' => '30']];
        yield 'bad extension' => [['tld' => '../com']];
        yield 'extra field' => [['tld' => 'com', 'cost' => 1]];
        yield 'unknown category' => [['tld' => 'com', 'category' => 'popular']];
        yield 'zero price' => [['tld' => 'com', 'prices' => ['usd' => ['register' => 0]]]];
        yield 'restore price' => [['tld' => 'com', 'prices' => ['usd' => ['restore' => 9000]]]];
        yield 'other currency' => [['tld' => 'com', 'prices' => ['eur' => ['register' => 9000]]]];
        yield 'text privacy' => [['tld' => 'com', 'privacy_offered' => 'no']];
        yield 'float price' => [['tld' => 'com', 'prices' => ['usd' => ['register' => 12.5]]]];
    }

    /** @param array<string, mixed> $input */
    #[\PHPUnit\Framework\Attributes\DataProvider('badExtensionInput')]
    public function testBadExtensionInputIsRefused(array $input): void
    {
        try {
            $this->admin->saveExtension(self::CATALOGUE, AuditFixtures::client(), $input);
            self::fail('expected ExtensionChangeRefused');
        } catch (ExtensionChangeRefused $e) {
            self::assertSame(ExtensionChangeRefused::INVALID, $e->reason);
        }
        self::assertSame([], $this->settings->extensions);
    }

    public function testPricingNeedsAFreshCodeIsThrottledAndAudited(): void
    {
        $input = ['markup_bp' => 2500, 'min_margin_bp' => 1000, 'usd_step' => 1, 'ngn_step' => 5000];
        try {
            $this->admin->savePricing(self::CATALOGUE, AuditFixtures::client(), $input + ['code' => '000000']);
            self::fail('expected ExtensionChangeRefused');
        } catch (ExtensionChangeRefused $e) {
            self::assertSame(ExtensionChangeRefused::STEP_UP, $e->reason);
        }
        self::assertNull($this->settings->pricing);

        try {
            $this->admin->savePricing(self::CATALOGUE, AuditFixtures::client(), ['markup_bp' => 500, 'min_margin_bp' => 1000, 'usd_step' => 1, 'ngn_step' => 1, 'code' => '123456']);
            self::fail('expected ExtensionChangeRefused');
        } catch (ExtensionChangeRefused $e) {
            self::assertSame(ExtensionChangeRefused::INVALID, $e->reason, 'floor above markup');
        }

        $this->admin->savePricing(self::CATALOGUE, AuditFixtures::client(), $input + ['code' => '123456']);
        self::assertSame(2500, $this->settings->pricing?->markup->basisPoints);
        self::assertSame([AuditEventType::DOMAIN_PRICING_CHANGE_REFUSED, AuditEventType::DOMAIN_PRICING_CHANGED], $this->audit->types());

        for ($i = 0; $i < 2; $i++) { // five attempts in all, then the sixth is refused
            $this->admin->savePricing(self::CATALOGUE, AuditFixtures::client(), $input + ['code' => '123456']);
        }
        $this->expectExceptionObject(new ExtensionChangeRefused(ExtensionChangeRefused::THROTTLED, 900));
        $this->admin->savePricing(self::CATALOGUE, AuditFixtures::client(), $input + ['code' => '123456']);
    }

    /** DX-17: the profit cap is optional, bounded, shown to staff and audited (0 = no cap). */
    public function testTheProfitCapIsOptionalBoundedShownAndAudited(): void
    {
        $input = ['markup_bp' => 1200, 'min_margin_bp' => 700, 'usd_step' => 1, 'ngn_step' => 5000, 'code' => '123456'];

        $this->admin->savePricing(self::CATALOGUE, AuditFixtures::client(), $input);
        self::assertNull($this->settings->pricing?->profitCap, 'no cap unless staff set one');
        self::assertSame(0, $this->audit->events[0]->details['max_profit_usd'] ?? null);

        $this->admin->savePricing(self::CATALOGUE, AuditFixtures::client(), $input + ['max_profit_usd' => 150]);
        self::assertSame(150, $this->settings->pricing?->profitCap?->usdMinor);
        self::assertSame(150, $this->audit->events[1]->details['max_profit_usd'] ?? null);
        self::assertSame(150, $this->admin->overview(self::CATALOGUE, AuditFixtures::client())['pricing']['max_profit_usd'] ?? null);

        foreach ([0, 100_001, '150'] as $bad) { // five saves in all, the step-up limit
            try {
                $this->admin->savePricing(self::CATALOGUE, AuditFixtures::client(), $input + ['max_profit_usd' => $bad]);
                self::fail('expected ExtensionChangeRefused');
            } catch (ExtensionChangeRefused $e) {
                self::assertSame(ExtensionChangeRefused::INVALID, $e->reason);
            }
        }
        self::assertSame(150, $this->settings->pricing?->profitCap?->usdMinor, 'a refused save changes nothing');
    }

    /** Operating switches OS-17: chosen among the registrars that are On; every offer still shown with its setting. */
    public function testARegistrarThatIsNotOnForNewOrdersIsShownButNotChosen(): void
    {
        $this->price();
        $this->levels->levels = ['domainnameapi' => OrderLevel::Backup];
        $com = $this->admin->overview(self::CATALOGUE, AuditFixtures::client(), 'com')['rows'][0];
        self::assertSame('namecheap', $com['chosen_registrar']);
        self::assertSame(['backup', 'on'], array_column($com['offers'], 'new_orders'));

        $this->levels->levels['namecheap'] = OrderLevel::Paused;
        $com = $this->admin->overview(self::CATALOGUE, AuditFixtures::client(), 'com')['rows'][0];
        self::assertNull($com['chosen_registrar']);
        self::assertNull($com['usd']);
        self::assertCount(2, $com['offers']);
    }
}
