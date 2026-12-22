<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

/**
 * Jobs in `needs_staff`, orders held in `fraud_review` and domains the daily
 * sync has not been able to read for three days, for the daily summary
 * (PV-45, PV-70, PV-308), and the dangling-DNS counts (PV-354): records that
 * point at an unused PaxofiCloud name and departed zones still on our DNS
 * servers after the 30 days.
 */
final readonly class WaitingJobs
{
    public function __construct(
        public int $count,
        public int $uncertain,
        public ?\DateTimeImmutable $oldestSince,
        public int $held = 0,
        public int $unread = 0,
        public int $flagged = 0,
        public int $staleZones = 0,
    ) {
        if ($count < 0 || $uncertain < 0 || $uncertain > $count || ($count === 0) !== ($oldestSince === null) || $held < 0 || $unread < 0 || $flagged < 0 || $staleZones < 0) {
            throw new \InvalidArgumentException('Inconsistent waiting-job counts.');
        }
    }

    public function nothing(): bool
    {
        return $this->count === 0 && $this->held === 0 && $this->unread === 0 && $this->flagged === 0 && $this->staleZones === 0;
    }
}
