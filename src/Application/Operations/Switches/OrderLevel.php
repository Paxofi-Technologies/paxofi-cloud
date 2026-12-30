<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Operations\Switches;

/**
 * The setting of a switch that is not only on or off, loosest first: "New
 * domain orders" for one registrar (THREAT-MODEL-OPERATING-SWITCHES.md OS-14,
 * OS-16) and "Hosting sales" (OS-25). OperatingSwitch::levels() says which a
 * switch may have.
 */
enum OrderLevel: string
{
    /** May be chosen for new orders. */
    case On = 'on';
    /** Never chosen; may receive an order by failover. */
    case Backup = 'backup';
    /** Hosting sales only: just the accounts staff named may buy (OS-25). */
    case Test = 'test';
    /** Never chosen, never a backup; orders already paid for still complete. */
    case Off = 'off';
    /** As Off, and paid orders not yet sent wait. */
    case Paused = 'paused';

    /** OS-16: a looser setting lets more orders spend money, so it needs a second person. */
    public function looserThan(self $other): bool
    {
        return $this->rank() > $other->rank();
    }

    /** OS-17: whether failover may move an order here. */
    public function takesFailover(): bool
    {
        return $this === self::On || $this === self::Backup;
    }

    public function label(): string
    {
        return match ($this) {
            self::On => 'On',
            self::Backup => 'Backup only',
            self::Test => 'Test customers only',
            self::Off => 'Off',
            self::Paused => 'Paused',
        };
    }

    private function rank(): int
    {
        return match ($this) {
            self::On => 4,
            self::Backup => 3,
            self::Test => 2,
            self::Off => 1,
            self::Paused => 0,
        };
    }
}
