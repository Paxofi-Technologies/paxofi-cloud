<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingServerReader;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;

/**
 * Reads each hosting server about every 10 minutes (HO-2), one per call so a
 * slow server never holds the worker long. A failed reading keeps the last
 * good one, which stops counting after 30 minutes (HO-3).
 */
final readonly class HostingServerReadings
{
    public const int EVERY_SECONDS = 600;

    public function __construct(private HostingServerStore $servers, private HostingServerReader $reader, private Clock $clock, private ?HostingTokenReminders $tokens = null)
    {
    }

    /** @return int servers read, 0 or 1 */
    public function runOnce(): int
    {
        $this->tokens?->runOnce();
        $now = $this->clock->now();
        $due = null;
        foreach ($this->servers->all() as $server) {
            $tried = $server->triedAt?->getTimestamp() ?? 0;
            if ($server->state->isRead() && $now->getTimestamp() - $tried >= self::EVERY_SECONDS && ($due === null || $tried < ($due->triedAt?->getTimestamp() ?? 0))) {
                $due = $server;
            }
        }
        if ($due === null) {
            return 0;
        }
        try {
            $this->servers->recordReading($due->id, $this->reader->read($due), $now);
        } catch (HostingServerUnreadable $e) {
            $this->servers->recordFailure($due->id, $e->reason, $now);
        } catch (\InvalidArgumentException) {
            $this->servers->recordFailure($due->id, HostingServerUnreadable::BAD_ANSWER, $now);
        }

        return 1;
    }
}
