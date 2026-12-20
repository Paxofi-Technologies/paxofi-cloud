<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/**
 * Whether an account owner's sign-in address changed recently and the change
 * can still be undone (THREAT-MODEL-IDENTITY §6.34, T-70). Domain unlock and
 * transfer codes wait until it cannot.
 */
interface RecentEmailChanges
{
    public function ownerAddressRecentlyChanged(string $accountId, \DateTimeImmutable $now): bool;
}
