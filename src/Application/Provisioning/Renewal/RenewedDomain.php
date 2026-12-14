<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Renewal;

/** One confirmed renewal, as recorded in `domain_renewals` (PV-146). */
final readonly class RenewedDomain
{
    public function __construct(
        public string $id,
        public string $domainId,
        public string $orderId,
        public int $lineNo,
        public int $years,
        public \DateTimeImmutable $expiresBefore,
        public \DateTimeImmutable $expiresAt,
        public bool $simulated,
        public \DateTimeImmutable $renewedAt,
    ) {
    }
}
