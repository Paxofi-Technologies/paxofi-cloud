<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Payments;

use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\PaymentFeeRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PAYMENTS.md PY-20, PT-28, PT-31. */
final class PaymentFeeRuleTest extends TestCase
{
    private static function ngn(int $minor): Money
    {
        return Money::of($minor, 'NGN');
    }

    public function testOffChargesNothing(): void
    {
        self::assertSame(0, PaymentFeeRule::off()->feeFor(self::ngn(1_234_500))->minorUnits);
        self::assertSame(0, (new PaymentFeeRule(false, 150, 10_000, null, 200_000))->feeFor(self::ngn(1_234_500))->minorUnits);
    }

    public function testTheFeeIsGrossedUpSoTheWholeBalanceArrives(): void
    {
        $fee = (new PaymentFeeRule(true, 150, 10_000, null, null))->feeFor(self::ngn(1_234_500));

        self::assertSame(28_952, $fee->minorUnits);
        self::assertSame('NGN', $fee->currency->value);
    }

    public function testThePercentOnlyRuleRoundsUp(): void
    {
        // 1_234_500 / 0.99 = 1_246_969.69…, so the total is 1_246_970.
        self::assertSame(12_470, (new PaymentFeeRule(true, 100, 0, null, null))->feeFor(self::ngn(1_234_500))->minorUnits);
    }

    public function testTheFlatPartIsWaivedBelowTheThreshold(): void
    {
        $rule = new PaymentFeeRule(true, 150, 10_000, 250_000, null);

        self::assertSame(3_046, $rule->feeFor(self::ngn(200_000))->minorUnits, 'below the threshold: percentage only');
        self::assertSame(13_960, $rule->feeFor(self::ngn(250_000))->minorUnits, 'at the threshold the flat part applies');
    }

    public function testTheCapLimitsTheFee(): void
    {
        $rule = new PaymentFeeRule(true, 150, 10_000, null, 200_000);

        self::assertSame(162_437, $rule->feeFor(self::ngn(10_000_000))->minorUnits, 'under the cap');
        self::assertSame(200_000, $rule->feeFor(self::ngn(100_000_000))->minorUnits, 'capped');
    }

    public function testNothingIsChargedOnAZeroBalance(): void
    {
        self::assertSame(0, (new PaymentFeeRule(true, 150, 10_000, null, null))->feeFor(self::ngn(0))->minorUnits);
    }

    /** @return iterable<string, array{int, int}> */
    public static function rules(): iterable
    {
        yield 'percent only' => [150, 0];
        yield 'flat only' => [0, 10_000];
        yield 'both' => [150, 10_000];
        yield 'largest' => [PaymentFeeRule::MAX_PERCENT_BP, PaymentFeeRule::MAX_FLAT_MINOR];
    }

    /** After the gateway takes its share, we keep at least the balance, and one unit less would not do. */
    #[DataProvider('rules')]
    public function testTheTotalIsTheSmallestThatCoversTheGatewayShare(int $percentBp, int $flat): void
    {
        $rule = new PaymentFeeRule(true, $percentBp, $flat, null, null);
        foreach ([1, 99, 5_000, 123_457, 1_234_500, 9_999_999, 987_654_321, 10_000_000_000_000] as $base) {
            $gross = $base + $rule->feeFor(self::ngn($base))->minorUnits;
            self::assertGreaterThanOrEqual(($base + $flat) * 10_000, $gross * (10_000 - $percentBp), "base {$base}");
            self::assertLessThan(($base + $flat) * 10_000, ($gross - 1) * (10_000 - $percentBp), "base {$base}");
        }
    }

    /** @return iterable<string, array{int, int, ?int, ?int}> */
    public static function outOfBounds(): iterable
    {
        yield 'negative percent' => [-1, 0, null, null];
        yield 'percent over 5%' => [501, 0, null, null];
        yield 'negative flat' => [0, -1, null, null];
        yield 'flat over NGN 500' => [0, 50_001, null, null];
        yield 'negative waiver' => [0, 0, -1, null];
        yield 'waiver too high' => [0, 0, 10_000_001, null];
        yield 'zero cap' => [0, 0, null, 0];
        yield 'cap too high' => [0, 0, null, 1_000_001];
    }

    #[DataProvider('outOfBounds')]
    public function testSettingsOutsideTheBoundsAreRefused(int $percentBp, int $flat, ?int $waived, ?int $cap): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PaymentFeeRule(true, $percentBp, $flat, $waived, $cap);
    }

    public function testTheBoundsThemselvesAreAllowed(): void
    {
        $rule = new PaymentFeeRule(true, PaymentFeeRule::MAX_PERCENT_BP, PaymentFeeRule::MAX_FLAT_MINOR, PaymentFeeRule::MAX_WAIVED_BELOW_MINOR, PaymentFeeRule::MAX_CAP_MINOR);

        self::assertSame(PaymentFeeRule::MAX_CAP_MINOR, $rule->feeFor(self::ngn(10_000_000_000_000))->minorUnits);
    }
}
