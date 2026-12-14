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
