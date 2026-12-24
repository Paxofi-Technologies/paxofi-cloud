<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Operations\Switches;

/**
 * The setting of the "New domain orders" switch for one registrar
 * (THREAT-MODEL-OPERATING-SWITCHES.md OS-14, OS-16), loosest first.
 */
enum OrderLevel: string
{
    /** May be chosen for new orders. */
    case On = 'on';
    /** Never chosen; may receive an order by failover. */
    case Backup = 'backup';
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
            self::Off => 'Off',
            self::Paused => 'Paused',
        };
    }

    private function rank(): int
    {
        return match ($this) {
            self::On => 3,
            self::Backup => 2,
            self::Off => 1,
            self::Paused => 0,
        };
    }
}
