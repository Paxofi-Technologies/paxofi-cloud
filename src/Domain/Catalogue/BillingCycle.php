<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Catalogue;

enum BillingCycle: string
{
    case Monthly = 'monthly';
    case Annual = 'annual';
    case Biennial = 'biennial';
    case Triennial = 'triennial';

    public function months(): int
    {
        return match ($this) {
            self::Monthly => 1,
            self::Annual => 12,
            self::Biennial => 24,
            self::Triennial => 36,
        };
    }

    /**
     * The end of a term that starts then: the same day of a later month, or
     * that month's last day. With the day the first term started on, a start
     * that a short month moved to its last day goes back to that day, so
     * renewals from 31 January do not stay on the 28th.
     */
    public function endsAfter(\DateTimeImmutable $start, ?int $firstDay = null): \DateTimeImmutable
    {
        $day = (int) $start->format('j');
        if ($firstDay !== null && $firstDay > $day && $start->format('j') === $start->format('t')) {
            $day = $firstDay;
        }
        $month = $start->modify('first day of this month')->modify('+' . $this->months() . ' months');

        return $month->modify('+' . (min($day, (int) $month->format('t')) - 1) . ' days');
    }
}
