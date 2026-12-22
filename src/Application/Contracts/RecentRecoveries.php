<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/**
 * Whether support turned off an account owner's two-step verification in the
 * last 48 hours (THREAT-MODEL-IDENTITY §6.35, T-81; THREAT-MODEL-PROVISIONING
 * PV-345). Domain unlock, transfer codes, owner contact changes and name server
 * changes wait until then, as they do after an address change (T-70).
 */
interface RecentRecoveries
{
    public const int HOLD_SECONDS = 172800;

    public function ownerRecentlyRecovered(string $accountId, \DateTimeImmutable $now): bool;
}
