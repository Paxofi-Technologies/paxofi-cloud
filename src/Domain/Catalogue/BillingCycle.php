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

    /** The end of a term that starts then: the same day of a later month, or that month's last day. */
    public function endsAfter(\DateTimeImmutable $start): \DateTimeImmutable
    {
        $end = $start->modify('+' . $this->months() . ' months');

        return $end->format('j') === $start->format('j') ? $end : $end->modify('last day of previous month');
    }
}
