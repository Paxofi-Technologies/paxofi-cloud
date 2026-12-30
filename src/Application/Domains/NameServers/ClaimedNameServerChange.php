<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\NameServers;

/** A change the worker holds under a lease (PV-170). */
final readonly class ClaimedNameServerChange
{
    /** PV-396: who asked, when it was our own registration job and no person. */
    public const string SYSTEM = 'system';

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
        /** PV-396: asked for by our registration job, so no customer can put it right. */
        public bool $bySystem = false,
    ) {
    }
}
