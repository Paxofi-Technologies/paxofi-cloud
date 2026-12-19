<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

/** A request the worker holds under a lease (PV-277). The owner's address is set only for an active owner with a verified email (PV-278). */
final readonly class ClaimedLockRequest
{
    public function __construct(
        public string $id,
        public string $kind,
        public string $domainId,
        public string $accountId,
        public string $orderId,
        public string $domain,
        public string $registrar,
        public bool $simulated,
        public int $attempt,
        public string $leaseToken,
        public ?string $ownerEmail,
        public ?string $ownerName,
    ) {
    }
}
