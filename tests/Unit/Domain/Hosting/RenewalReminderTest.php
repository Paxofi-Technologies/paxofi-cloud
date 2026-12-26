<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Hosting;

use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\RenewalReminder;
use PHPUnit\Framework\TestCase;

/** Dates of a hosting renewal (THREAT-MODEL-HOSTING.md HO-44, HO-47, HO-49). */
final class RenewalReminderTest extends TestCase
{
    public function testOnlyTheLatestStageIsDue(): void
    {
        $end = new \DateTimeImmutable('2027-12-01 09:00:00 UTC');
        $seen = [];
        foreach ([-14, -8, -7, -1, 0, 1, 2, 22, 23, 29, 30] as $days) {
            $seen[$days] = RenewalReminder::dueStage($end, $end->modify(sprintf('%+d days', $days)));
        }
        self::assertSame([-14 => 'invoice', -8 => 'invoice', -7 => 'd7', -1 => 'd1', 0 => 'due', 1 => 'due', 2 => 'late', 22 => 'late', 23 => 'last', 29 => 'last', 30 => null], $seen);
        self::assertNull(RenewalReminder::dueStage($end, $end->modify('-15 days')));
        // Two warnings are out before the hosting is suspended.
        self::assertLessThan(RenewalReminder::SUSPEND_DAYS, RenewalReminder::STAGES[RenewalReminder::LATE]);
    }

    /** HO-72: extra days move the suspension and end warnings only. */
    public function testExtraDaysMoveTheLastTwoWarningsAndTheEnd(): void
    {
        $end = new \DateTimeImmutable('2027-12-01 09:00:00 UTC');
        $seen = [];
        foreach ([-7, 0, 8, 9, 29, 30, 36, 37] as $days) {
            $seen[$days] = RenewalReminder::dueStage($end, $end->modify(sprintf('%+d days', $days)), 7);
        }
        self::assertSame([-7 => 'd7', 0 => 'due', 8 => 'due', 9 => 'late', 29 => 'late', 30 => 'last', 36 => 'last', 37 => null], $seen);
    }

    /** H-30: a year of monthly renewals from the 31st neither gains nor loses days. */
    public function testShortMonthsDoNotMoveTheDay(): void
    {
        $end = new \DateTimeImmutable('2027-01-31 10:00:00 UTC');
        $ends = [];
        for ($i = 0; $i < 12; $i++) {
            $end = BillingCycle::Monthly->endsAfter($end, 31);
            $ends[] = $end->format('m-d');
        }
        self::assertSame(['02-28', '03-31', '04-30', '05-31', '06-30', '07-31', '08-31', '09-30', '10-31', '11-30', '12-31', '01-31'], $ends);
        $plain = new \DateTimeImmutable('2027-02-28 10:00:00 UTC');
        self::assertSame('2027-03-28 10:00', BillingCycle::Monthly->endsAfter($plain, 28)->format('Y-m-d H:i'));
        self::assertSame('2029-02-28', BillingCycle::Annual->endsAfter(new \DateTimeImmutable('2028-02-29 UTC'))->format('Y-m-d'));
        self::assertSame('2027-03-28', BillingCycle::Monthly->endsAfter($plain)->format('Y-m-d'));
    }
}
