<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Domains;

use PaxofiCloud\Domain\Domains\ExpiryReminder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-219, PV-226. */
final class ExpiryReminderTest extends TestCase
{
    private const string EXPIRES = '2027-03-01T12:00:00Z';

    /** @return iterable<string, array{string, ?string}> */
    public static function moments(): iterable
    {
        yield 'more than 60 days out' => ['2026-12-31T11:59:59Z', null];
        yield 'exactly 60 days out' => ['2026-12-31T12:00:00Z', ExpiryReminder::D60];
        yield 'between 60 and 30' => ['2027-01-15T00:00:00Z', ExpiryReminder::D60];
        yield '30 days out' => ['2027-01-30T12:00:00Z', ExpiryReminder::D30];
        yield 'between 30 and 7 (a late registration skips d60)' => ['2027-02-10T00:00:00Z', ExpiryReminder::D30];
        yield '7 days out' => ['2027-02-22T12:00:00Z', ExpiryReminder::D7];
        yield 'one day out' => ['2027-02-28T12:00:00Z', ExpiryReminder::D1];
        yield 'one second before expiry' => ['2027-03-01T11:59:59Z', ExpiryReminder::D1];
        yield 'at expiry' => ['2027-03-01T12:00:00Z', ExpiryReminder::EXPIRED];
        yield 'in grace' => ['2027-03-20T00:00:00Z', ExpiryReminder::EXPIRED];
        yield 'grace has ended' => ['2027-03-31T12:00:00Z', null];
    }

    #[DataProvider('moments')]
    public function testOnlyTheLatestStageWhoseTimeHasPassedIsDue(string $now, ?string $expected): void
    {
        self::assertSame($expected, ExpiryReminder::dueStage(new \DateTimeImmutable(self::EXPIRES), 30, new \DateTimeImmutable($now)));
    }

    public function testNoGraceMeansNothingAfterExpiry(): void
    {
        self::assertNull(ExpiryReminder::dueStage(new \DateTimeImmutable(self::EXPIRES), 0, new \DateTimeImmutable(self::EXPIRES)));
    }

    public function testOnlyKnownStagesAreStages(): void
    {
        foreach (array_keys(ExpiryReminder::STAGES) as $stage) {
            self::assertTrue(ExpiryReminder::isStage($stage));
        }
        foreach (['', 'd2', 'D60', 'expired '] as $bad) {
            self::assertFalse(ExpiryReminder::isStage($bad));
        }
    }
}
