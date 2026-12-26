<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Hosting;

use PaxofiCloud\Application\Hosting\PaidHostingLine;
use PaxofiCloud\Domain\Hosting\HostingUsage;
use PaxofiCloud\Domain\Hosting\PackageLimits;
use PaxofiCloud\Domain\Hosting\TermShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The sums behind a change of plan (THREAT-MODEL-HOSTING.md HO-40 to HO-42; H-23, H-24). */
final class PlanChangeRulesTest extends TestCase
{
    /** @return iterable<string, array{string, int, int}> now, days left, share of 100,000 */
    public static function moments(): iterable
    {
        yield 'just started' => ['2026-12-26T12:00:00Z', 365, 100_000];
        yield 'before it started' => ['2026-12-25T12:00:00Z', 365, 100_000];
        yield 'part of a day counts as a day left' => ['2027-12-19T12:00:01Z', 7, 1_917];
        yield 'over' => ['2027-12-26T12:00:00Z', 0, 0];
        yield 'long over' => ['2028-12-26T12:00:00Z', 0, 0];
    }

    #[DataProvider('moments')]
    public function testTheShareIsWholeDaysLeftRoundedDown(string $now, int $days, int $share): void
    {
        $term = TermShare::at(new \DateTimeImmutable('2026-12-26T12:00:00Z'), new \DateTimeImmutable('2027-12-26T12:00:00Z'), new \DateTimeImmutable($now));
        self::assertSame([$days, 365, $share, -$share], [$term->daysLeft, $term->days, $term->of(100_000), $term->of(-100_000)]);
    }

    public function testATermHasAnEndAndHugeAmountsStayExact(): void
    {
        $now = new \DateTimeImmutable('2026-12-26T12:00:00Z');
        self::assertSame(9_000_000_000_000_000_000, TermShare::at($now, $now->modify('+3 years'), $now)->of(9_000_000_000_000_000_000));
        $this->expectException(\InvalidArgumentException::class);
        TermShare::at($now, $now, $now);
    }

    public function testALimitIsReachedOnlyAboveIt(): void
    {
        $usage = new HostingUsage(100, null, 200, null, 3, 2, '203.0.113.10', 1);
        $answers = [];
        foreach ([[100, 200, 3, 2, 1], [99, 200, 3, 2, 1], [100, 199, 3, 2, 1], [100, 200, 2, 2, 1], [100, 200, 3, 1, 1], [100, 200, 3, 2, 0], [null, null, null, null, null], [0, 0, 0, 0, 0]] as $limits) {
            $answers[] = (new PackageLimits(...$limits))->exceededBy($usage);
        }
        self::assertSame([null, 'over_disk', 'over_traffic', 'over_mailboxes', 'over_databases', 'over_websites', null, 'over_disk'], $answers);
        $uncounted = new HostingUsage(100, null, 200, null, 3, 2, '203.0.113.10');
        self::assertSame(['over_websites', null], [(new PackageLimits(null, null, null, null, 24))->exceededBy($uncounted), (new PackageLimits(null, null, null, null, null))->exceededBy($uncounted)], 'not counted is not the same as none');
    }

    /** HO-42: newest payment first, each with its own VAT, never above what it has left. */
    public function testACreditIsSharedOverThePaymentsItCameFrom(): void
    {
        $new = new PaidHostingLine('new', 1_000, 75, 1_075);
        $old = new PaidHostingLine('old', 2_000, 0, 2_000);
        self::assertSame(
            [['new' => 537], ['new' => 1_075, 'old' => 500], [], null, ['old' => 100], null],
            [
                PaidHostingLine::share(500, [$new, $old]),
                PaidHostingLine::share(1_500, [$new, $old]),
                PaidHostingLine::share(0, [$new]),
                PaidHostingLine::share(3_001, [$new, $old]),
                PaidHostingLine::share(100, [new PaidHostingLine('new', 1_000, 75, 0), $old]),
                PaidHostingLine::share(1, []),
            ],
        );
    }
}
