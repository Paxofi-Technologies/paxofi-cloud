<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Pricing;

/**
 * The most a markup price may earn above the registrar cost, per action and
 * year, in US cents (THREAT-MODEL-DOMAIN-PRICING.md DX-17). 150 caps the
 * profit at USD 1.50. Bounded at USD 1,000.00. No cap means the markup alone
 * decides (the default).
 */
final readonly class ProfitCap
{
    public const int MAX = 100_000;

    /** @throws \InvalidArgumentException */
    public function __construct(public int $usdMinor)
    {
        if ($usdMinor < 1 || $usdMinor > self::MAX) {
            throw new \InvalidArgumentException('Profit cap must be between 1 and 100000 US cents.');
        }
    }
}
