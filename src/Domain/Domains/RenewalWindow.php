<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Domains;

/**
 * When a domain can be renewed (THREAT-MODEL-PROVISIONING.md PV-142, PV-148):
 * any time before expiry and until the end of the grace period, for a term
 * that ends at most 10 years from now.
 */
final class RenewalWindow
{
    public const string ACTIVE = 'active';
    public const string EXPIRING = 'expiring';
    public const string GRACE = 'grace';
    public const string EXPIRED = 'expired';
    public const int EXPIRING_DAYS = 30;
    public const int MAX_TERM_YEARS = 10;

    public static function graceEnds(\DateTimeImmutable $expiresAt, int $graceDays): \DateTimeImmutable
    {
        return $expiresAt->modify('+' . max(0, $graceDays) . ' days');
    }

    public static function state(\DateTimeImmutable $expiresAt, int $graceDays, \DateTimeImmutable $now): string
    {
        return match (true) {
            $now >= self::graceEnds($expiresAt, $graceDays) => self::EXPIRED,
            $now >= $expiresAt => self::GRACE,
            $now >= $expiresAt->modify('-' . self::EXPIRING_DAYS . ' days') => self::EXPIRING,
            default => self::ACTIVE,
        };
    }

    /** PV-146: a renewal adds to the current term, never to today. */
    public static function renewedUntil(\DateTimeImmutable $expiresAt, int $years): \DateTimeImmutable
    {
        return $expiresAt->modify('+' . $years . ' years');
    }

    /** PV-142: the registries' 10-year limit. */
    public static function withinTermLimit(\DateTimeImmutable $newExpiry, \DateTimeImmutable $now): bool
    {
        return $newExpiry <= $now->modify('+' . self::MAX_TERM_YEARS . ' years');
    }
}
