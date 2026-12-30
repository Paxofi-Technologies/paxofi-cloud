<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Support;

/** How soon a ticket needs its first answer (THREAT-MODEL-SUPPORT.md SU-8). */
enum Priority: string
{
    private const string TIMEZONE = 'Africa/Lagos';
    private const int FROM_HOUR = 9;
    private const int UNTIL_HOUR = 17;

    case Urgent = 'urgent';
    case High = 'high';
    case Normal = 'normal';
    case Low = 'low';

    /** When the first answer is due for a ticket opened at `$opened`. */
    public function dueAt(\DateTimeImmutable $opened): \DateTimeImmutable
    {
        return match ($this) {
            self::Urgent => $opened->modify('+1 hour'),
            self::High => $opened->modify('+4 hours'),
            self::Normal => self::workingHoursAfter($opened, 12),
            self::Low => self::workingHoursAfter($opened, 24),
        };
    }

    /** Monday to Friday, 09:00 to 17:00 in Lagos, which has no summer time. */
    private static function workingHoursAfter(\DateTimeImmutable $from, int $hours): \DateTimeImmutable
    {
        $at = $from->setTimezone(new \DateTimeZone(self::TIMEZONE));
        $left = $hours * 3600;
        while (true) {
            $opens = $at->setTime(self::FROM_HOUR, 0);
            $closes = $at->setTime(self::UNTIL_HOUR, 0);
            if ((int) $at->format('N') <= 5 && $at < $closes) {
                $at = max($at, $opens);
                $today = $closes->getTimestamp() - $at->getTimestamp();
                if ($left <= $today) {
                    return $at->modify('+' . $left . ' seconds')->setTimezone($from->getTimezone());
                }
                $left -= $today;
            }
            $at = $opens->modify('+1 day');
        }
    }
}
