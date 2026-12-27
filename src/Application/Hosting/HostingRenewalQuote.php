<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Money\Money;

/** What one more period of a hosting service costs now (THREAT-MODEL-HOSTING.md HO-45). */
final readonly class HostingRenewalQuote
{
    public function __construct(public Money $price, public Money $cost, public BillingDetails $details, public TaxRate $tax)
    {
    }

    public function taxMinor(): int
    {
        return $this->tax->on($this->price)->minorUnits;
    }

    public function totalMinor(): int
    {
        return $this->price->minorUnits + $this->taxMinor();
    }
}
