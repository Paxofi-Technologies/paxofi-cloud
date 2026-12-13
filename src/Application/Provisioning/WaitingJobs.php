<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

/** Jobs in `needs_staff` and orders held in `fraud_review`, for the daily summary (PV-45, PV-70). */
final readonly class WaitingJobs
{
    public function __construct(
        public int $count,
        public int $uncertain,
        public ?\DateTimeImmutable $oldestSince,
        public int $held = 0,
    ) {
        if ($count < 0 || $uncertain < 0 || $uncertain > $count || ($count === 0) !== ($oldestSince === null) || $held < 0) {
            throw new \InvalidArgumentException('Inconsistent waiting-job counts.');
        }
    }
}
