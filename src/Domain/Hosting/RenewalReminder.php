<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/**
 * The dates of a hosting renewal (THREAT-MODEL-HOSTING.md HO-44, HO-49),
 * counted from the end of the paid period. Only the latest stage whose time
 * has passed is due, so an outage never sends several at once.
 */
final class RenewalReminder
{
    /** The invoice is made this long before the period ends. */
    public const int INVOICE_DAYS = 14;
    /** The CEO's decision of 26 Dec 2026; it was 7. */
    public const int SUSPEND_DAYS = 3;
    /** The invoice can be paid until this long after it. */
    public const int END_DAYS = 30;

    /** HO-54: the most extra time staff can give for one paid period. */
    public const int MAX_EXTRA_DAYS = 14;
    public const string INVOICE = 'invoice';
    public const string D7 = 'd7';
    public const string D1 = 'd1';
    public const string DUE = 'due';
    public const string LATE = 'late';
    public const string LAST = 'last';

    /** Latest first: days after the end of the period. */
    public const array STAGES = [self::LAST => 23, self::LATE => 2, self::DUE => 0, self::D1 => -1, self::D7 => -7, self::INVOICE => -self::INVOICE_DAYS];

    /** @param int $extraDays given by staff: they move the suspension and the end, and the two warnings before them */
    public static function dueStage(\DateTimeImmutable $paidUntil, \DateTimeImmutable $now, int $extraDays = 0): ?string
    {
        if ($now >= $paidUntil->modify('+' . (self::END_DAYS + $extraDays) . ' days')) {
            return null;
        }
        foreach (self::STAGES as $stage => $days) {
            if ($now >= $paidUntil->modify(sprintf('%+d days', $days > 0 ? $days + $extraDays : $days))) {
                return $stage;
            }
        }

        return null;
    }
}
