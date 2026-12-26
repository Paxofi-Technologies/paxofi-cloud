<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\DomainSource;

/** The plan and period locked on a hosting order line (HO-7, ORD-002). */
final readonly class HostingLineChoice
{
    public function __construct(
        public string $planId,
        public string $planName,
        public string $package,
        public BillingCycle $cycle,
        public DomainSource $source,
        /** HO-43: this line moves a service to the plan for the rest of its period. */
        public bool $change = false,
        /** HO-44: this line gives a service its next term. */
        public bool $renew = false,
    ) {
    }

    public function period(): string
    {
        return match ($this->cycle) {
            BillingCycle::Monthly => '1 month',
            BillingCycle::Annual => '1 year',
            BillingCycle::Biennial => '2 years',
            BillingCycle::Triennial => '3 years',
        };
    }
}
