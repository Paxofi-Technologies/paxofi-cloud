<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Registrar\SkippedTld;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipTldParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-PRICING.md SP-9 / SP-T6, SP-T7. */
final class SpaceshipTldParserTest extends TestCase
{
    /** @return array<string, mixed> one price entry, as Spaceship writes it */
    public static function price(string $final, string $regular, int|string $years = 1, string $unit = 'y', string $currency = 'USD'): array
    {
        return [
            'period' => ['value' => $years, 'unit' => $unit],
            'priceInDefaultCurrency' => [
                'finalPrice' => ['amount' => $final, 'currency' => $currency],
                'regularPrice' => ['amount' => $regular, 'currency' => $currency],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $prices
     * @return array<string, mixed>
     */
    public static function item(string $tld, array $prices = []): array
    {
        return ['tld' => $tld, 'prices' => $prices + [
            'register' => [self::price('10.98', '10.98'), self::price('21.96', '21.96', 2), self::price('120', '120', 12)],
            'renew' => [self::price('10.98', '10.98')],
            'transfer' => [self::price('9.98', '9.98')],
        ]];
    }

    /** Through ExactJson, as the client reads it: numbers become decimal text. */
    private static function parse(mixed $raw): TldCost|SkippedTld
    {
        return SpaceshipTldParser::parse(ExactJson::decode(json_encode(['x' => $raw], JSON_THROW_ON_ERROR))['x']);
    }

    public function testOneYearPricesYearsAndStatus(): void
    {
        $cost = self::parse(self::item('com'));

        self::assertInstanceOf(TldCost::class, $cost);
        self::assertSame('com', $cost->tld->value);
        self::assertSame(1098, $cost->register->minor);
        self::assertSame(1098, $cost->renew->minor);
        self::assertSame(998, $cost->transfer?->minor);
        self::assertNull($cost->restore, 'restore is not in this list');
        self::assertSame([1, 10], [$cost->minYears, $cost->maxYears], 'years from the register periods, capped at 10');
        self::assertSame('active', $cost->providerStatus);
    }

    public function testTheHigherOfFinalAndRegularIsTheCost(): void
    {
        // SP-T6: a limited promotion is never our cost.
        $cost = self::parse(self::item('xyz', [
            'register' => [self::price('1.98', '12.98')],
            'renew' => [self::price('12.98', '11.98')],
            'transfer' => [self::price('9.9801', '9.98')],
        ]));

        self::assertInstanceOf(TldCost::class, $cost);
        self::assertSame(1298, $cost->register->minor);
        self::assertSame(1298, $cost->renew->minor);
        self::assertSame(999, $cost->transfer?->minor, 'rounded up to the cent');
        self::assertSame('active', $cost->providerStatus);

        $promo = self::parse(self::item('site', ['register' => [self::price('1.98', '2.98')]]));
        self::assertInstanceOf(TldCost::class, $promo);
        self::assertSame('promo', $promo->providerStatus, 'a first year cheaper than the renewal');
    }

    public function testOnlyTheOneYearPriceInYearsIsUsedAndUnknownUnitsAreIgnored(): void
    {
        $cost = self::parse(self::item('io', [
            'register' => [self::price('5', '5', 6, 'm'), self::price('60', '60', 2), self::price('35', '35'), self::price('7', '7', 1, 'w')],
        ]));

        self::assertInstanceOf(TldCost::class, $cost);
        self::assertSame(3500, $cost->register->minor);
        self::assertSame([1, 2], [$cost->minYears, $cost->maxYears]);
    }

    public function testADroppedTransferPriceKeepsTheExtension(): void
    {
        $missing = self::parse(self::item('id', ['transfer' => []]));
        $zero = self::parse(self::item('id', ['transfer' => [self::price('0', '0')]]));

        self::assertInstanceOf(TldCost::class, $missing);
        self::assertInstanceOf(TldCost::class, $zero);
        self::assertNull($missing->transfer);
        self::assertNull($zero->transfer);
    }

    /** @return iterable<string, array{mixed, string, ?string}> */
    public static function skips(): iterable
    {
        yield 'not an object' => [['com'], 'not_object', null];
        yield 'bad name' => [self::item('-bad-'), 'bad_name', null];
        yield 'no prices' => [['tld' => 'com'], 'no_register_price', null];
        yield 'no register' => [self::item('com', ['register' => []]), 'no_register_price', null];
        yield 'register only for two years' => [self::item('com', ['register' => [self::price('20', '20', 2)]]), 'no_register_price', 'periods:2'];
        yield 'register only for months' => [self::item('com', ['register' => [self::price('2', '2', 6, 'm')]]), 'no_register_price', null];
        yield 'no renew' => [self::item('com', ['renew' => [self::price('20', '20', 2)]]), 'no_renew_price', null];
        yield 'zero register' => [self::item('com', ['register' => [self::price('0.00', '0')]]), 'bad_price', 'reg:zero'];
        yield 'negative renew' => [self::item('com', ['renew' => [self::price('-1', '5')]]), 'bad_price', 'renew:format'];
        yield 'regular missing' => [self::item('com', ['register' => [['period' => ['value' => 1, 'unit' => 'y'], 'priceInDefaultCurrency' => ['finalPrice' => ['amount' => '5', 'currency' => 'USD']]]]]), 'bad_price', 'reg:missing'];
        yield 'amount as a number' => [self::item('com', ['register' => [['period' => ['value' => 1, 'unit' => 'y'], 'priceInDefaultCurrency' => ['finalPrice' => ['amount' => true, 'currency' => 'USD'], 'regularPrice' => ['amount' => '5', 'currency' => 'USD']]]]]), 'bad_price', 'reg:type'];
        yield 'first year over ten' => [self::item('com', ['register' => [self::price('99', '99', 11)]]), 'bad_period', null];
    }

    #[DataProvider('skips')]
    public function testUnusableItemsAreSkippedWithAFixedReason(mixed $raw, string $reason, ?string $detail): void
    {
        $skip = self::parse($raw);

        self::assertInstanceOf(SkippedTld::class, $skip);
        self::assertSame($reason, $skip->reason);
        self::assertSame($detail, $skip->detail);
    }

    public function testAUsedPriceInAnotherCurrencyFailsTheRun(): void
    {
        // SP-T7: never stored as USD.
        foreach (['register', 'renew', 'transfer'] as $operation) {
            try {
                self::parse(self::item('com', [$operation => [self::price('10', '10', 1, 'y', 'EUR')]]));
                self::fail('a ' . $operation . ' price in EUR was accepted');
            } catch (RegistrarUnavailable $e) {
                self::assertSame('malformed', $e->reason);
            }
        }

        // A price we do not use may be in any currency.
        self::assertInstanceOf(TldCost::class, self::parse(self::item('com', ['register' => [self::price('10.98', '10.98'), self::price('20', '20', 2, 'y', 'EUR')]])));
    }
}
