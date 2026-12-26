<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\NameServers;

/** A change the worker holds under a lease (PV-170). */
final readonly class ClaimedNameServerChange
{
    /** @param list<string> $hosts */
    public function __construct(
        public string $id,
        public string $domainId,
        public string $accountId,
        /** The order, or the domain itself when it has none (ED-16): what a staff alert names. */
        public string $orderId,
        public string $domain,
        public string $registrar,
        public bool $simulated,
        public array $hosts,
        public int $attempt,
        public string $leaseToken,
    ) {
    }
}
