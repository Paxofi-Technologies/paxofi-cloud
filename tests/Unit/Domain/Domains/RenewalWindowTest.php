<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Domains;

use PaxofiCloud\Domain\Domains\RenewalWindow;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-142, PV-146, PV-148, PV-227. */
final class RenewalWindowTest extends TestCase
{
    public function testStatesAroundExpiryAndGrace(): void
    {
        $expiry = new \DateTimeImmutable('2027-03-01T00:00:00Z');
        $at = static fn (string $t): string => RenewalWindow::state($expiry, 30, new \DateTimeImmutable($t));

        self::assertSame(RenewalWindow::ACTIVE, $at('2027-01-29T23:59:59Z'));
        self::assertSame(RenewalWindow::EXPIRING, $at('2027-01-30T00:00:00Z'));
        self::assertSame(RenewalWindow::EXPIRING, $at('2027-02-28T23:59:59Z'));
        self::assertSame(RenewalWindow::GRACE, $at('2027-03-01T00:00:00Z'));
        self::assertSame(RenewalWindow::GRACE, $at('2027-03-30T23:59:59Z'));
        self::assertSame(RenewalWindow::REDEMPTION, $at('2027-03-31T00:00:00Z'));
        self::assertSame(RenewalWindow::REDEMPTION, $at('2027-04-29T23:59:59Z'));
        self::assertSame(RenewalWindow::EXPIRED, $at('2027-04-30T00:00:00Z'));
        self::assertSame(RenewalWindow::REDEMPTION, RenewalWindow::state($expiry, 0, $expiry), 'no grace: redemption at expiry');
        self::assertSame(RenewalWindow::EXPIRED, RenewalWindow::state($expiry, 0, $expiry, 0), 'no grace, no redemption: expired at expiry');
        self::assertSame('2027-03-31', RenewalWindow::graceEnds($expiry, 30)->format('Y-m-d'));
        self::assertSame('2027-04-10', RenewalWindow::redemptionEnds($expiry, 30, 10)->format('Y-m-d'));
    }

    public function testRedemptionDaysComeFromTheExtension(): void
    {
        $expiry = new \DateTimeImmutable('2027-03-01T00:00:00Z');

        self::assertSame(RenewalWindow::REDEMPTION, RenewalWindow::state($expiry, 30, new \DateTimeImmutable('2027-04-09T23:59:59Z'), 10));
        self::assertSame(RenewalWindow::EXPIRED, RenewalWindow::state($expiry, 30, new \DateTimeImmutable('2027-04-10T00:00:00Z'), 10));
    }

    public function testRenewalAddsToTheTermAndStaysWithinTenYears(): void
    {
        $expiry = new \DateTimeImmutable('2027-03-01T00:00:00Z');
        $now = new \DateTimeImmutable('2026-12-14T00:00:00Z');

        self::assertSame('2028-03-01', RenewalWindow::renewedUntil($expiry, 1)->format('Y-m-d'));
        self::assertTrue(RenewalWindow::withinTermLimit(new \DateTimeImmutable('2036-12-14T00:00:00Z'), $now));
        self::assertFalse(RenewalWindow::withinTermLimit(new \DateTimeImmutable('2036-12-14T00:00:01Z'), $now));
    }
}
