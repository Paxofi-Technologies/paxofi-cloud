<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\NameServers;

/** A customer's request about to be written (PV-168). The hosts are already checked (PV-167). */
final readonly class NewNameServerChange
{
    /** @param list<string> $hosts */
    public function __construct(
        public string $domainId,
        public string $accountId,
        public array $hosts,
        public string $actorId,
        public \DateTimeImmutable $now,
    ) {
        if (count($hosts) < NameServerHosts::MIN || count($hosts) > NameServerHosts::MAX) {
            throw new \InvalidArgumentException('PV-167: 2 to 4 hosts.');
        }
    }
}
