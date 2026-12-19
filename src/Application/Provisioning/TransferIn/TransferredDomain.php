<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\TransferIn;

/** A completed transfer, recorded as one `domains` row for its order line (PV-267). */
final readonly class TransferredDomain
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $orderId,
        public int $lineNo,
        public string $name,
        public string $registrar,
        public bool $simulated,
        public \DateTimeImmutable $transferredAt,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
