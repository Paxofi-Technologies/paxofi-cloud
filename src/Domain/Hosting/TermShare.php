<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/**
 * The part of a paid term that is left, in whole days, today included
 * (THREAT-MODEL-HOSTING.md HO-40). Integers only; a share is rounded down.
 */
final readonly class TermShare
{
    private const int DAY = 86_400;

    private function __construct(public int $daysLeft, public int $days)
    {
    }

    public static function at(\DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeImmutable $now): self
    {
        $days = self::days($start, $end);
        if ($days < 1) {
            throw new \InvalidArgumentException('A term lasts at least a day.');
        }

        return new self(max(0, min($days, self::days($now, $end))), $days);
    }

    /** This share of a full-term amount, rounded towards zero. */
    public function of(int $termMinor): int
    {
        // bcmath: an amount times days can pass PHP_INT_MAX.
        return (int) bcdiv(bcmul((string) $termMinor, (string) $this->daysLeft, 0), (string) $this->days, 0);
    }

    private static function days(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) ceil(($to->getTimestamp() - $from->getTimestamp()) / self::DAY);
    }
}
