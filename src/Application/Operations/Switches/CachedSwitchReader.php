<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Operations\Switches;

use PaxofiCloud\Application\Contracts\Clock;

/**
 * Reads the switch table at most once every 30 seconds per process, so a
 * switch turned off stops new writes within 30 seconds (OS-9). Any failure
 * to read means every switch is off until the next successful read (OS-5).
 */
final class CachedSwitchReader implements SwitchReader
{
    public const int TTL_SECONDS = 30;

    /** @var array<string, true>|null "switch:scope" => on */
    private ?array $on = null;
    private int $readAt = 0;

    /** @param \Closure(): list<array{switch: string, scope: string}> $load the switches that are on */
    public function __construct(private readonly \Closure $load, private readonly Clock $clock)
    {
    }

    public function isOn(OperatingSwitch $switch, string $scope = ''): bool
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->on === null || $now - $this->readAt >= self::TTL_SECONDS) {
            $this->readAt = $now;
            try {
                $on = [];
                foreach (($this->load)() as $row) {
                    $on[$row['switch'] . ':' . $row['scope']] = true;
                }
                $this->on = $on;
            } catch (\Throwable) {
                // OS-5: fail closed until the next read.
                $this->on = [];
            }
        }

        return isset($this->on[$switch->value . ':' . $scope]);
    }
}
