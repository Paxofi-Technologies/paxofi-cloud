<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email;

/** Remaining send credits, and whether they all belong to a free plan (E-18). */
final readonly class QuotaReading
{
    public const int MAX_CREDITS = 999_999_999;

    public function __construct(
        public int $credits,
        public bool $freePlan,
    ) {
        if ($credits < 0 || $credits > self::MAX_CREDITS) {
            throw new \InvalidArgumentException('Credits out of range.');
        }
    }
}
