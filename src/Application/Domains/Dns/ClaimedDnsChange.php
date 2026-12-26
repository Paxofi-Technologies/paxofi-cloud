<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Domain\Dns\RecordType;

/** A record set change the worker holds under a lease (DM-1). */
final readonly class ClaimedDnsChange
{
    public function __construct(
        public string $id,
        public string $domainId,
        public string $accountId,
        /** The order, or the domain itself when it has none (ED-16): what a staff alert names. */
        public string $orderId,
        public string $zone,
        public bool $simulated,
        public string $name,
        public RecordType $type,
        public int $attempt,
        public string $leaseToken,
    ) {
    }
}
