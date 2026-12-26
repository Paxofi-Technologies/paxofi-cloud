<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Domain\Provisioning\JobState;

/** A paid hosting line as its job needs it (THREAT-MODEL-HOSTING.md HO-10, HO-15). */
final readonly class HostingServiceLine
{
    /** @param JobState|null $registration the registration of the same domain in the same order (HO-10); null when there is none */
    public function __construct(
        public string $accountId,
        public string $domain,
        public DomainSource $source,
        public string $planId,
        public string $package,
        public BillingCycle $cycle,
        public ?string $contactEmail,
        public ?JobState $registration,
    ) {
    }
}
