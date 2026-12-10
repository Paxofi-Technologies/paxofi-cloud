<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Go54;

use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Registrar\SkippedTld;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Registrar\Go54\Go54TldParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-PRICING.md GO-11, GO-8 / GO-T10: one item of `GET /tlds/pricing`. */
final class Go54TldParserTest extends TestCase
{
    /**
     * An item in the shape the API check recorded on staging (10 Dec 2026), decoded the way the feed decodes it.
     *
     * @param array<string, mixed> $overrides
     */
    private static function item(array $overrides = []): mixed
    {
        $item = $overrides + [
            'tld' => '.com.ng',
            'registrationPrice' => '4500.00',
            'renewalPrice' => '5000.00',
            'transferPrice' => '4500.00',
            'graceFee' => '0.00',
            'graceDays' => 30,
            'redemptionDays' => 30,
            'redemptionFee' => '25000.00',
            'currencyCode' => 'NGN',
            'years' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10],
        ];

        return ExactJson::decode(json_encode([array_filter($item, static fn (mixed $v): bool => $v !== '__absent')], JSON_THROW_ON_ERROR))[0];
    }

    public function testANairaItemBecomesAOneYearCostInNaira(): void
    {
        $cost = Go54TldParser::parse(self::item());

        self::assertInstanceOf(TldCost::class, $cost);
        self::assertSame('com.ng', $cost->tld->value);
        self::assertSame(CostCurrency::NGN, $cost->register->currency);
        self::assertSame([450_000, 500_000, 450_000, 2_500_000], [$cost->register->minor, $cost->renew->minor, $cost->transfer?->minor, $cost->restore?->minor]);
        self::assertSame([1, 10], [$cost->minYears, $cost->maxYears]);
        self::assertSame('promo', $cost->providerStatus, 'a first year cheaper than the renewal');
    }

    public function testThousandsSeparatorsAndANameWithoutTheDotAreAccepted(): void
    {
        $cost = Go54TldParser::parse(self::item(['tld' => 'NG', 'registrationPrice' => '12,500.00', 'renewalPrice' => '12,500.00', 'currencyCode' => ' ngn ', 'years' => [1, 2]]));

        self::assertInstanceOf(TldCost::class, $cost);
        self::assertSame(['ng', 1_250_000, 'active', 2], [$cost->tld->value, $cost->register->minor, $cost->providerStatus, $cost->maxYears]);
    }

    public function testAnotherCurrencyIsSetAsideNotConverted(): void
    {
        $skip = Go54TldParser::parse(self::item(['currencyCode' => 'USD', 'registrationPrice' => '9.99']));

        self::assertInstanceOf(SkippedTld::class, $skip);
        self::assertSame('other_currency', $skip->reason);
    }

    public function testAnUnusableOptionalPriceDropsOnlyThatPrice(): void
    {
        $cost = Go54TldParser::parse(self::item(['transferPrice' => '0.00', 'redemptionFee' => 'n/a']));

        self::assertInstanceOf(TldCost::class, $cost);
        self::assertNull($cost->transfer);
        self::assertNull($cost->restore);
    }

    /** @return iterable<string, array{array<string, mixed>, string, ?string}> */
    public static function refused(): iterable
    {
        yield 'not a name' => [['tld' => 'not a tld!'], 'bad_name', null];
        yield 'no currency' => [['currencyCode' => null], 'bad_currency', null];
        yield 'odd currency' => [['currencyCode' => 'naira'], 'bad_currency', null];
        yield 'years not a list' => [['years' => '1'], 'bad_period', null];
        yield 'years empty' => [['years' => []], 'bad_period', null];
        yield 'year out of range' => [['years' => [1, 11]], 'bad_period', null];
        yield 'fractional year' => [['years' => [1.5]], 'bad_period', null];
        yield 'no one-year term' => [['years' => [2, 3]], 'no_register_price', 'periods:2'];
        yield 'no register price' => [['registrationPrice' => null], 'no_register_price', null];
        yield 'empty renew price' => [['renewalPrice' => ''], 'no_renew_price', null];
        yield 'zero register price' => [['registrationPrice' => '0.00'], 'bad_price', 'reg:zero'];
        yield 'negative renew price' => [['renewalPrice' => '-1.00'], 'bad_price', 'renew:negative'];
        yield 'price as a list' => [['registrationPrice' => [4500]], 'bad_price', 'reg:type'];
        yield 'price with text' => [['renewalPrice' => '5000 NGN'], 'bad_price', 'renew:format'];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('refused')]
    public function testAnItemThatCannotBeReadIsSkippedWithAFixedReason(array $overrides, string $reason, ?string $detail): void
    {
        $skip = Go54TldParser::parse(self::item($overrides));

        self::assertInstanceOf(SkippedTld::class, $skip);
        self::assertSame([$reason, $detail], [$skip->reason, $skip->detail]);
    }

    public function testAListOrAScalarIsNotAnItem(): void
    {
        foreach ([['com'], 'com', null] as $raw) {
            $skip = Go54TldParser::parse($raw);
            self::assertInstanceOf(SkippedTld::class, $skip);
            self::assertSame('not_object', $skip->reason);
        }
    }
}
