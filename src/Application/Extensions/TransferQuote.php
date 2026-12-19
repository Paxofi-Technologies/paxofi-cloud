<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Extensions;

use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Registrar\CostAmount;

/**
 * The one-year transfer price at the registrar that would take a transfer in,
 * plus the cost basis the order line locks (THREAT-MODEL-PROVISIONING.md
 * PV-260) and the privacy offer (PV-264). Internal: costs and the registrar
 * never reach a customer payload (CD-5).
 */
final readonly class TransferQuote
{
    public function __construct(
        public int $usd,
        public int $ngn,
        public int $renewUsd,
        public int $renewNgn,
        public string $registrar,
        public CostAmount $transferCost,
        public string $rateSetId,
        public bool $privacyOffered,
        public bool $privacyByRegistry,
    ) {
    }

    public function price(Currency $currency): int
    {
        return $currency === Currency::NGN ? $this->ngn : $this->usd;
    }

    public function renew(Currency $currency): int
    {
        return $currency === Currency::NGN ? $this->renewNgn : $this->renewUsd;
    }
}
