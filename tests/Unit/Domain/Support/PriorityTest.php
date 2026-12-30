<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Support;

use PaxofiCloud\Domain\Support\Priority;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-SUPPORT.md SU-8. Lagos is UTC+1, so working hours are 08:00 to 16:00 UTC. */
final class PriorityTest extends TestCase
{
    /** @return array<string, array{Priority, string, string}> */
    public static function targets(): array
    {
        return [
            'urgent counts at night and at the weekend' => [Priority::Urgent, '2027-01-16T23:30:00Z', '2027-01-17T00:30:00Z'],
            'high counts at night too' => [Priority::High, '2027-01-13T22:00:00Z', '2027-01-14T02:00:00Z'],
            'normal goes over to the next working day' => [Priority::Normal, '2027-01-13T09:00:00Z', '2027-01-14T13:00:00Z'],
            'normal may end when the day closes' => [Priority::Normal, '2027-01-13T12:00:00Z', '2027-01-14T16:00:00Z'],
            'before opening counts from opening' => [Priority::Normal, '2027-01-13T03:00:00Z', '2027-01-14T12:00:00Z'],
            'after closing counts from the next day' => [Priority::Normal, '2027-01-13T16:00:00Z', '2027-01-15T12:00:00Z'],
            'the weekend is skipped' => [Priority::Normal, '2027-01-15T15:00:00Z', '2027-01-19T11:00:00Z'],
            'saturday counts from monday' => [Priority::Normal, '2027-01-16T10:00:00Z', '2027-01-19T12:00:00Z'],
            'low is three working days' => [Priority::Low, '2027-01-13T08:00:00Z', '2027-01-15T16:00:00Z'],
        ];
    }

    #[DataProvider('targets')]
    public function testTheTarget(Priority $priority, string $opened, string $due): void
    {
        self::assertSame($due, $priority->dueAt(new \DateTimeImmutable($opened))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
    }
}
