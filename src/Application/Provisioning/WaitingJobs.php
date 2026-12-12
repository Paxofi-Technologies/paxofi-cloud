<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

/** Jobs in `needs_staff`, for the daily summary (PV-45). */
final readonly class WaitingJobs
{
    public function __construct(
        public int $count,
        public int $uncertain,
        public ?\DateTimeImmutable $oldestSince,
    ) {
        if ($count < 0 || $uncertain < 0 || $uncertain > $count || ($count === 0) !== ($oldestSince === null)) {
            throw new \InvalidArgumentException('Inconsistent waiting-job counts.');
        }
    }
}
