<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Cleanup;

/** A domain that has left us whose zone may still be on our DNS servers (PV-348). */
final readonly class DepartedZone
{
    public function __construct(
        public string $domainId,
        public string $accountId,
        public string $name,
        public bool $simulated,
        public \DateTimeImmutable $leftAt,
        /** False when the domain is ours again (for example renewed after all): the zone is kept. */
        public bool $stillLeft,
        /** True when another domain of the same name is held with us now and has put records on our DNS servers, so the zone is theirs. */
        public bool $nameInUse,
        /** True when another domain of the same name is held with us now, whether or not it uses our DNS servers. */
        public bool $nameHeld = false,
    ) {
    }
}
