<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Extensions;

use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\Decimal;
use PaxofiCloud\Domain\Pricing\ExchangeRates;

/**
 * Which registrar takes new registrations of an extension
 * (THREAT-MODEL-DOMAIN-PRICING.md DX-2, DX-3). An offer is healthy when its
 * snapshot is under 72 hours old and its cost can be compared in USD: a USD
 * cost always, another currency (go54 bills NGN) only with an accepted rate
 * set, converted and rounded up (DX-1, GO-12). The cheapest one-year
 * register cost in USD wins; ties go to the CEO ranking. A
 * pin wins when the pinned offer is healthy; otherwise the cheapest is used
 * and the pin is flagged unavailable. Existing domains keep their registrar.
 *
 * GO-13: Nigerian extensions (`ng` and `*.ng`) are sold through go54 only.
 * Other registrars' offers for them are dropped before ranking and there is
 * no fallback: without a healthy go54 offer the extension is not sold. A
 * stored pin to another registrar is ignored and flagged unavailable.
 */
final readonly class RegistrarChoice
{
    public const array RANKING = ['domainnameapi', 'namecheap', 'dynadot', 'go54', 'spaceship'];
    public const int HEALTHY_HOURS = 72;
    /** GO-13: last label of the extension => the only registrar that may sell it. */
    public const array ONLY_REGISTRAR = ['ng' => 'go54'];

    /** @param list<RegistrarOffer> $healthy cheapest first */
    private function __construct(
        public ?RegistrarOffer $chosen,
        public bool $pinUnavailable,
        public array $healthy,
    ) {
    }

    /**
     * @param list<RegistrarOffer> $offers
     * @param ExchangeRates|null $rates the accepted set the quote uses; without one only USD offers compare
     */
    public static function choose(array $offers, ?string $pin, \DateTimeImmutable $now, ?ExchangeRates $rates = null): self
    {
        $cutoff = $now->modify('-' . self::HEALTHY_HOURS . ' hours');
        $usd = [];
        $healthy = [];
        foreach ($offers as $offer) {
            if ($offer->fetchedAt <= $cutoff || !in_array($offer->registrar, self::RANKING, true)) {
                continue;
            }
            $only = self::onlyRegistrar($offer->cost->tld->value);
            if ($only !== null && $offer->registrar !== $only) {
                continue;
            }
            $register = $offer->cost->register;
            if ($register->currency === CostCurrency::USD) {
                $cents = $register->minor;
            } elseif ($rates !== null) {
                // GO-12, GO-T11: rounded up, so a converted cost never looks cheaper than it is.
                $cents = Decimal::ceilToInt($rates->convert($register->minor, $register->currency, Currency::USD));
            } else {
                continue;
            }
            $usd[spl_object_id($offer)] = $cents;
            $healthy[] = $offer;
        }
        usort($healthy, static fn (RegistrarOffer $a, RegistrarOffer $b): int => [$usd[spl_object_id($a)], array_search($a->registrar, self::RANKING, true)]
            <=> [$usd[spl_object_id($b)], array_search($b->registrar, self::RANKING, true)]);

        if ($pin !== null) {
            foreach ($healthy as $offer) {
                if ($offer->registrar === $pin) {
                    return new self($offer, false, $healthy);
                }
            }

            return new self($healthy[0] ?? null, true, $healthy);
        }

        return new self($healthy[0] ?? null, false, $healthy);
    }

    /** GO-13: the one registrar allowed to sell this extension, or null when any may. */
    public static function onlyRegistrar(string $tld): ?string
    {
        $labels = explode('.', strtolower($tld));

        return self::ONLY_REGISTRAR[end($labels)] ?? null;
    }
}
