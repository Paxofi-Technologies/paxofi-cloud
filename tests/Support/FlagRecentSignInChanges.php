<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\RecentEmailChanges;
use PaxofiCloud\Application\Contracts\RecentRecoveries;

/** Per-account switches for the 48-hour domain-control holds (T-70, T-81; PV-345). */
final class FlagRecentSignInChanges implements RecentEmailChanges, RecentRecoveries
{
    /** @var array<string, bool> */
    public array $emailChanged = [];
    /** @var array<string, bool> */
    public array $recovered = [];

    public function ownerAddressRecentlyChanged(string $accountId, \DateTimeImmutable $now): bool
    {
        return $this->emailChanged[$accountId] ?? false;
    }

    public function ownerRecentlyRecovered(string $accountId, \DateTimeImmutable $now): bool
    {
        return $this->recovered[$accountId] ?? false;
    }
}
