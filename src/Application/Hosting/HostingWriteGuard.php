<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;

/**
 * Whether hosting accounts may be created or changed now
 * (THREAT-MODEL-HOSTING.md HO-6, HO-32): the "Hosting changes" switch, and in
 * production also HOSTING_WRITES=enabled in the deploy settings. Test sites
 * obey the switch too, though their server is simulated.
 */
final readonly class HostingWriteGuard
{
    public function __construct(private bool $ceiling, private SwitchReader $switches)
    {
    }

    public static function ceiling(string $setting, string $appEnv): bool
    {
        return $appEnv !== 'production' || $setting === 'enabled';
    }

    /** @phpstan-impure */
    public function allows(): bool
    {
        return $this->ceiling && $this->switches->isOn(OperatingSwitch::HostingWrites);
    }
}
