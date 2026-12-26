<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingPlanStore;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Domain\Money\Currency;

/**
 * The hosting plans a customer can order now (THREAT-MODEL-HOSTING.md HO-1,
 * HO-7): active, fully priced, with a cost, and with a package every open
 * server offers. Nothing is offered while hosting is not sold here (HO-27).
 */
final readonly class HostingOffers
{
    public function __construct(private HostingPlanStore $plans, private HostingServerStore $servers, private Clock $clock, public bool $open)
    {
    }

    /** @return list<HostingOffer> in display order, one per plan and period */
    public function all(): array
    {
        if (!$this->open) {
            return [];
        }
        $now = $this->clock->now();
        $servers = $this->servers->all();
        $offers = [];
        foreach ($this->plans->all() as $plan) {
            $definition = $plan->definition;
            if (!$definition->isForSale($now) || $plan->missing($servers, $now) !== []) {
                continue;
            }
            foreach ($definition->cycles as $cycle) {
                $prices = [];
                foreach (Currency::cases() as $currency) {
                    $price = $definition->price($cycle, $currency, $now);
                    if ($price === null || $price->firstTerm->minorUnits <= 0 || $price->renewal->minorUnits <= 0) {
                        continue 2;
                    }
                    $prices[$currency->value] = $price;
                }
                $offers[] = new HostingOffer($definition->id, $definition->slug, $definition->name, $definition->description, $plan->package, $cycle, $prices, $plan->costs[$cycle->value]);
            }
        }

        return $offers;
    }

    /** @param list<HostingOffer>|null $among offers already read, to ask the database once per request */
    public function find(string $slug, string $cycle, ?array $among = null): ?HostingOffer
    {
        foreach ($among ?? $this->all() as $offer) {
            if ($offer->slug === $slug && $offer->cycle->value === $cycle) {
                return $offer;
            }
        }

        return null;
    }
}
