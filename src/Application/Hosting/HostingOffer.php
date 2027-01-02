<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Catalogue\DatedPrice;
use PaxofiCloud\Domain\Catalogue\PlanLabel;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;

/** A plan for one billing period with its prices and cost in force now (HO-7). The cost never leaves the server (CD-5). */
final readonly class HostingOffer
{
    /** @param array<string, DatedPrice> $prices by currency */
    public function __construct(
        public string $planId,
        public string $slug,
        public string $name,
        public string $description,
        public string $package,
        public BillingCycle $cycle,
        public array $prices,
        public Money $cost,
        public PlanLabel $label = PlanLabel::None,
    ) {
    }

    public function price(Currency $currency): DatedPrice
    {
        return $this->prices[$currency->value];
    }
}
