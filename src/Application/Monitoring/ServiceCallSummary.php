<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Monitoring;

/** What the recorded real calls say about one service (SS-4). Times are Unix seconds. */
final readonly class ServiceCallSummary
{
    /** @param array<string, int> $day calls per outcome over the last 24 hours */
    public function __construct(
        public ?int $lastAt = null,
        public ?CallOutcome $lastOutcome = null,
        public int $lastCode = 0,
        public int $lastMs = 0,
        public ?int $lastOkAt = null,
        public ?int $lastFailAt = null,
        public ?CallOutcome $lastFailOutcome = null,
        public int $lastFailCode = 0,
        public int $outagesInRow = 0,
        public array $day = [],
    ) {
    }

    /** @return 'down'|'access_refused'|'rate_limited'|'errors'|'working'|'idle' (SS-5) */
    public function status(int $now): string
    {
        return match (true) {
            $this->lastAt === null || $this->lastOutcome === null || $now - $this->lastAt > 86_400 => 'idle',
            $this->outagesInRow >= 3 => 'down',
            $this->lastOutcome === CallOutcome::AuthRefused => 'access_refused',
            $this->lastOutcome === CallOutcome::RateLimited => 'rate_limited',
            $this->outagesInRow > 0, $this->lastFailAt !== null && $now - $this->lastFailAt < 3_600 => 'errors',
            default => 'working',
        };
    }
}
