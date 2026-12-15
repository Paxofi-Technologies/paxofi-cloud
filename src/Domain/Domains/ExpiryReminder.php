<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Domains;

/**
 * Which expiry reminder is due (THREAT-MODEL-PROVISIONING.md PV-219, PV-226):
 * 60, 30, 7 and 1 days before expiry, then at expiry. Only the latest stage
 * whose time has passed counts, so missed earlier stages are never sent late;
 * nothing is due more than 60 days out or once the grace period has ended.
 */
final class ExpiryReminder
{
    public const string D60 = 'd60';
    public const string D30 = 'd30';
    public const string D7 = 'd7';
    public const string D1 = 'd1';
    public const string EXPIRED = 'expired';

    /** Latest first: the stage and how many days before expiry it starts. */
    public const array STAGES = [self::EXPIRED => 0, self::D1 => 1, self::D7 => 7, self::D30 => 30, self::D60 => 60];

    public static function dueStage(\DateTimeImmutable $expiresAt, int $graceDays, \DateTimeImmutable $now): ?string
    {
        if ($now >= RenewalWindow::graceEnds($expiresAt, $graceDays)) {
            return null;
        }
        foreach (self::STAGES as $stage => $days) {
            if ($now >= $expiresAt->modify('-' . $days . ' days')) {
                return $stage;
            }
        }

        return null;
    }

    public static function isStage(string $value): bool
    {
        return array_key_exists($value, self::STAGES);
    }
}
