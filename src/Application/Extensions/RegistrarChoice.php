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
 *
 * DX-16: only a registrar we can register with (REGISTERS) is chosen. The
 * others stay in `healthy`, so staff can still compare their costs; a pin to
 * one of them is ignored and flagged unavailable.
 */
final readonly class RegistrarChoice
{
    public const array RANKING = ['domainnameapi', 'namecheap', 'dynadot', 'go54', 'spaceship'];
    public const int HEALTHY_HOURS = 72;
    /** GO-13: last label of the extension => the only registrar that may sell it. */
    public const array ONLY_REGISTRAR = ['ng' => 'go54'];
    /**
     * DX-16: the registrars the provider worker has a registration adapter for
     * (THREAT-MODEL-PROVISIONING.md PV-15). Changed only together with an adapter.
     */
    public const array REGISTERS = ['domainnameapi', 'go54', 'namecheap', 'dynadot', 'spaceship'];

    /** @param list<RegistrarOffer> $healthy cheapest first, every registrar we compare, including those never chosen (DX-16) */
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

        // DX-16: compared, but chosen only among the registrars we can register with.
        $sellable = array_values(array_filter($healthy, static fn (RegistrarOffer $offer): bool => self::canRegister($offer->registrar)));
        if ($pin !== null) {
            foreach ($sellable as $offer) {
                if ($offer->registrar === $pin) {
                    return new self($offer, false, $healthy);
                }
            }

            return new self($sellable[0] ?? null, true, $healthy);
        }

        return new self($sellable[0] ?? null, false, $healthy);
    }

    /** DX-16: whether new registrations may go to this registrar. */
    public static function canRegister(string $registrar): bool
    {
        return in_array($registrar, self::REGISTERS, true);
    }

    /** GO-13: the one registrar allowed to sell this extension, or null when any may. */
    public static function onlyRegistrar(string $tld): ?string
    {
        $labels = explode('.', strtolower($tld));

        return self::ONLY_REGISTRAR[end($labels)] ?? null;
    }
}
