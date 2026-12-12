<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

use PaxofiCloud\Domain\Provisioning\JobKind;

/** A running job whose lease ran out (PV-7): retried, or sent to staff when no attempt is left. */
final readonly class ReclaimedJob
{
    public function __construct(
        public string $orderId,
        public JobKind $kind,
        public bool $needsStaff,
    ) {
    }
}
