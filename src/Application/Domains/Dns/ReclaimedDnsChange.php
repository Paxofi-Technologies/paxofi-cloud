<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

/** A change whose worker lost its lease: retried, or handed to staff when no attempt is left. */
final readonly class ReclaimedDnsChange
{
    public function __construct(
        public string $id,
        public string $domainId,
        public string $accountId,
        /** The order, or the domain itself when it has none (ED-16): what a staff alert names. */
        public string $orderId,
        public bool $needsStaff,
    ) {
    }
}
