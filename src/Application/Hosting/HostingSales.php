<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Contracts\HostingSalesStore;
use PaxofiCloud\Application\Operations\Switches\OrderLevel;

/**
 * Whether an account may buy hosting now (THREAT-MODEL-HOSTING.md HO-93). The
 * "Hosting sales" switch is read each time, so Off works at once. A setting
 * that cannot be read, or is not known, is Off.
 */
final readonly class HostingSales
{
    public function __construct(private HostingSalesStore $store)
    {
    }

    /** HO-96: On, not "Test customers only". */
    public function openToEveryone(): bool
    {
        try {
            return OrderLevel::tryFrom($this->store->level() ?? '') === OrderLevel::On;
        } catch (\Throwable) {
            return false;
        }
    }

    public function openTo(string $accountId): bool
    {
        try {
            return match (OrderLevel::tryFrom($this->store->level() ?? '')) {
                OrderLevel::On => true,
                OrderLevel::Test => $this->store->isTestCustomer($accountId),
                default => false,
            };
        } catch (\Throwable) {
            return false;
        }
    }
}
