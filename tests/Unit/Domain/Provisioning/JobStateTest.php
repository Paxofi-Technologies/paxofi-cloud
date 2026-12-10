<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Provisioning;

use PaxofiCloud\Domain\Orders\InvalidTransition;
use PaxofiCloud\Domain\Provisioning\Backoff;
use PaxofiCloud\Domain\Provisioning\JobState;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-5, PV-9. */
final class JobStateTest extends TestCase
{
    public function testFinalStatesHaveNoWayOut(): void
    {
        foreach ([JobState::Succeeded, JobState::Failed] as $final) {
            self::assertSame([], $final->next());
            self::assertFalse($final->isOpen());
        }
        self::assertTrue(JobState::NeedsStaff->isOpen());
        $this->expectException(InvalidTransition::class);
        JobState::Queued->to(JobState::Succeeded);
    }

    public function testBackoffIsBoundedWithAtMostTwentyPercentJitter(): void
    {
        self::assertSame(72, Backoff::after(1, static fn (int $min, int $max): int => $max));
        self::assertSame(14400, Backoff::after(5, static fn (int $min, int $max): int => $min));
        self::assertNull(Backoff::after(6));
        for ($i = 0; $i < 50; $i++) {
            $wait = Backoff::after(2);
            self::assertGreaterThanOrEqual(300, $wait);
            self::assertLessThanOrEqual(360, $wait);
        }
    }
}
