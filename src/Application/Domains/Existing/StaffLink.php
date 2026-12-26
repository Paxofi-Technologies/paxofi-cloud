<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** The quiet days after staff link a domain to an account (THREAT-MODEL-EXISTING-DOMAINS.md ED-12). */
final class StaffLink
{
    public const int HOLD_DAYS = 7;

    public static function heldUntil(\DateTimeImmutable $linkedAt): \DateTimeImmutable
    {
        return $linkedAt->modify('+' . self::HOLD_DAYS . ' days');
    }

    public static function holds(?\DateTimeImmutable $linkedAt, \DateTimeImmutable $now): bool
    {
        return $linkedAt !== null && $now < self::heldUntil($linkedAt);
    }
}
