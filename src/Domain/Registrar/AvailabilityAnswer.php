<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Registrar;

/**
 * A registrar's authoritative answer for one domain (THREAT-MODEL-DOMAIN-SEARCH.md
 * DS-13): available, taken, unavailable (reserved or blocked by the registry)
 * or unknown. A premium name carries the registrar's one-year cost when it
 * gave one in a currency we can price. An unknown answer may carry the fixed
 * code of the registrar call that failed for it (THREAT-MODEL-DOMAIN-PRICING.md
 * GO-15), never a provider message.
 */
final readonly class AvailabilityAnswer
{
    public const array STATUSES = ['available', 'taken', 'unavailable', 'unknown'];

    public function __construct(
        public string $status,
        public bool $premium = false,
        public ?CostAmount $premiumCost = null,
        public ?string $failure = null,
    ) {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Unknown availability status.');
        }
        if ($failure !== null && ($status !== 'unknown' || preg_match('/^[a-z_]{1,32}$/', $failure) !== 1)) {
            throw new \InvalidArgumentException('Only an unknown answer carries a failure code.');
        }
    }

    public static function unknown(): self
    {
        return new self('unknown');
    }

    /** GO-15: no answer because this name's registrar call failed with a fixed code. */
    public static function failed(string $reason): self
    {
        return new self('unknown', failure: $reason);
    }
}
