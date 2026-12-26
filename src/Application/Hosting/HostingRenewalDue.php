<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** A service that needs a renewal invoice now (THREAT-MODEL-HOSTING.md HO-44). */
final readonly class HostingRenewalDue
{
    public function __construct(
        public HostingTerm $term,
        /** Who the order is placed for: the member who bought it, else the owner; null when there is neither. */
        public ?string $identityId,
        /** Set when an earlier run stopped halfway. */
        public ?string $renewalId,
    ) {
    }
}
