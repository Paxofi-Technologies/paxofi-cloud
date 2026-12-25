<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Operations\Switches;

use PaxofiCloud\Application\Contracts\Clock;

/**
 * Reads the "New domain orders" settings at most once every 30 seconds per
 * process (OS-9). Any failure to read means every registrar is Paused until
 * the next successful read; a registrar never set is Off (OS-18).
 */
final class CachedOrderLevels implements OrderLevels
{
    /** @var array<string, OrderLevel>|null scope => setting; null when the last read failed */
    private ?array $levels = null;
    private ?int $readAt = null;

    /** @param \Closure(): list<array{scope: string, level: string}> $load */
    public function __construct(private readonly \Closure $load, private readonly Clock $clock)
    {
    }

    public function level(string $registrar, string $tld): OrderLevel
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->readAt === null || $now - $this->readAt >= CachedSwitchReader::TTL_SECONDS) {
            $this->readAt = $now;
            try {
                $levels = [];
                foreach (($this->load)() as $row) {
                    $levels[$row['scope']] = OrderLevel::tryFrom($row['level']) ?? OrderLevel::Paused;
                }
                $this->levels = $levels;
            } catch (\Throwable) {
                $this->levels = null;
            }
        }
        if ($this->levels === null) {
            return OrderLevel::Paused;
        }

        return $this->levels[OrderScope::of($registrar, $tld)] ?? OrderLevel::Off;
    }
}
