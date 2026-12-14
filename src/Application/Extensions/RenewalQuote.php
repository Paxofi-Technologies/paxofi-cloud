<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Extensions;

use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Registrar\CostAmount;

/**
 * The one-year renew price at the registrar holding a domain, plus the cost
 * basis the order line locks (PV-141) and the extension's grace terms
 * (DX-9, PV-142). Internal: costs never reach a customer payload (CD-5).
 */
final readonly class RenewalQuote
{
    public function __construct(
        public int $usd,
        public int $ngn,
        public string $registrar,
        public CostAmount $renewCost,
        public string $rateSetId,
        public int $graceDays,
        public int $graceFeeUsd,
        public int $graceFeeNgn,
    ) {
    }

    public function price(Currency $currency): int
    {
        return $currency === Currency::NGN ? $this->ngn : $this->usd;
    }

    public function graceFee(Currency $currency): int
    {
        return $currency === Currency::NGN ? $this->graceFeeNgn : $this->graceFeeUsd;
    }
}
