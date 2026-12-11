<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

use PaxofiCloud\Domain\Provisioning\JobKind;

/**
 * A job a worker holds under a lease (PV-6). `uncertain` means an earlier
 * attempt may have reached the provider, so the handler must check the
 * provider's state before acting again (PV-7). `lossApproved` means a member
 * approved this job's price, so the loss guard is skipped for it (PV-28).
 */
final readonly class ClaimedJob
{
    public function __construct(
        public string $id,
        public string $orderId,
        public int $lineNo,
        public JobKind $kind,
        public int $attempt,
        public bool $uncertain,
        public string $leaseToken,
        public bool $lossApproved = false,
    ) {
    }
}
