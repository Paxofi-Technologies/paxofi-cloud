<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;

/**
 * Whether ended accounts may be deleted now (THREAT-MODEL-HOSTING.md HO-90):
 * the switch "Hosting deletions", everything that hosting changes need, and
 * in production also HOSTING_DELETIONS=enabled in the deploy settings.
 */
final readonly class HostingDeletionGuard
{
    /** @param bool $ceiling HostingWriteGuard::ceiling() of HOSTING_DELETIONS */
    public function __construct(private bool $ceiling, private HostingWriteGuard $writes, private SwitchReader $switches)
    {
    }

    /** @phpstan-impure */
    public function allows(): bool
    {
        return $this->ceiling && $this->switches->isOn(OperatingSwitch::HostingDeletions) && $this->writes->allows();
    }
}
