<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Domains;

/**
 * When a domain can be renewed (THREAT-MODEL-PROVISIONING.md PV-142, PV-148):
 * any time before expiry and until the end of the grace period, for a term
 * that ends at most 10 years from now. After grace the registry may still
 * restore it until the end of redemption (PV-227); after that it is gone.
 */
final class RenewalWindow
{
    public const string ACTIVE = 'active';
    public const string EXPIRING = 'expiring';
    public const string GRACE = 'grace';
    /** PV-227: past grace, still restorable by staff at the registry. */
    public const string REDEMPTION = 'redemption';
    /** PV-227: past redemption; no longer registered to the customer as far as we know. */
    public const string EXPIRED = 'expired';
    public const int EXPIRING_DAYS = 30;
    /** DX-9: redemption days when staff have not set them. */
    public const int DEFAULT_REDEMPTION_DAYS = 30;
    public const int MAX_TERM_YEARS = 10;

    public static function graceEnds(\DateTimeImmutable $expiresAt, int $graceDays): \DateTimeImmutable
    {
        return $expiresAt->modify('+' . max(0, $graceDays) . ' days');
    }

    /** PV-227: the end of redemption, counted from the end of grace. */
    public static function redemptionEnds(\DateTimeImmutable $expiresAt, int $graceDays, int $redemptionDays): \DateTimeImmutable
    {
        return self::graceEnds($expiresAt, $graceDays)->modify('+' . max(0, $redemptionDays) . ' days');
    }

    public static function state(\DateTimeImmutable $expiresAt, int $graceDays, \DateTimeImmutable $now, int $redemptionDays = self::DEFAULT_REDEMPTION_DAYS): string
    {
        return match (true) {
            $now >= self::redemptionEnds($expiresAt, $graceDays, $redemptionDays) => self::EXPIRED,
            $now >= self::graceEnds($expiresAt, $graceDays) => self::REDEMPTION,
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
