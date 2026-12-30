<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Outside;

use PaxofiCloud\Application\Contracts\HostingSalesStore;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\OrderLevel;

/**
 * Whether an account may add a domain registered elsewhere now
 * (THREAT-MODEL-PROVISIONING.md PV-402). The switch is read each time; a
 * setting that cannot be read, or is not known, is Off. The test customers
 * are the ones staff named for hosting (HO-94).
 */
final readonly class OutsideDnsAccess
{
    public function __construct(private HostingSalesStore $store)
    {
    }

    public function openTo(string $accountId): bool
    {
        try {
            return match (OrderLevel::tryFrom($this->store->level(OperatingSwitch::OutsideDns) ?? '')) {
                OrderLevel::On => true,
                OrderLevel::Test => $this->store->isTestCustomer($accountId),
                default => false,
            };
        } catch (\Throwable) {
            return false;
        }
    }
}
