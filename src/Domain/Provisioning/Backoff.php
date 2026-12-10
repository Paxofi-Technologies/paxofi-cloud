<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Provisioning;

/**
 * Retry timing (THREAT-MODEL-PROVISIONING.md PV-9): at most 6 attempts;
 * waits of 1, 5, 15, 60 and 240 minutes after attempts 1 to 5, each with up
 * to 20% added at random so failed jobs do not retry in step.
 */
final readonly class Backoff
{
    public const int MAX_ATTEMPTS = 6;
    private const array WAIT_SECONDS = [1 => 60, 2 => 300, 3 => 900, 4 => 3600, 5 => 14400];

    /**
     * Seconds to wait after the given attempt, or null when no attempt is left.
     *
     * @param \Closure(int, int): int|null $random inclusive random integer, for tests
     */
    public static function after(int $attempt, ?\Closure $random = null): ?int
    {
        $base = self::WAIT_SECONDS[$attempt] ?? null;
        if ($base === null || $attempt >= self::MAX_ATTEMPTS) {
            return null;
        }
        $jitter = ($random ?? static fn (int $min, int $max): int => random_int($min, $max))(0, intdiv($base, 5));

        return $base + $jitter;
    }
}
