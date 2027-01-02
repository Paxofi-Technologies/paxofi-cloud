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
 * server offers. Who may buy them is the "Hosting sales" switch (HO-93).
 */
final readonly class HostingOffers
{
    public function __construct(private HostingPlanStore $plans, private HostingServerStore $servers, private Clock $clock, private HostingSales $sales)
    {
    }

    /** HO-93: whether this account may buy hosting now. */
    public function openTo(string $accountId): bool
    {
        return $this->sales->openTo($accountId);
    }

    /** @return list<HostingOffer> what this account can buy now; nothing while hosting is not sold to it */
    public function forSaleTo(string $accountId): array
    {
        return $this->openTo($accountId) ? $this->all() : [];
    }

    /**
     * HO-96: the plans anyone may see on the website: those that can be ordered
     * now, and only while hosting is sold to every customer.
     *
     * @return list<string> plan slugs
     */
    public function publicPlans(): array
    {
        return $this->sales->openToEveryone() ? array_values(array_unique(array_map(static fn (HostingOffer $o): string => $o->slug, $this->all()))) : [];
    }

    /**
     * Every plan in display order, one per plan and period, whoever may buy it.
     * For new orders use forSaleTo(); customers who have hosting already change
     * plan from this list, whatever the switch says (HO-93).
     *
     * @return list<HostingOffer>
     */
    public function all(): array
    {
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
                $offers[] = new HostingOffer($definition->id, $definition->slug, $definition->name, $definition->description, $plan->package, $cycle, $prices, $plan->costs[$cycle->value], $definition->label);
            }
        }

        return $offers;
    }

    /** @param list<HostingOffer> $among the offers to look in, read once per request */
    public static function find(string $slug, string $cycle, array $among): ?HostingOffer
    {
        foreach ($among as $offer) {
            if ($offer->slug === $slug && $offer->cycle->value === $cycle) {
                return $offer;
            }
        }

        return null;
    }
}
