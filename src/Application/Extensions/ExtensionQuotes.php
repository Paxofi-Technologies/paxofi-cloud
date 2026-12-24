<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Extensions;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DomainCostReport;
use PaxofiCloud\Application\Contracts\ExtensionSettingsStore;
use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Application\Operations\Switches\OrderLevel;
use PaxofiCloud\Application\Operations\Switches\OrderLevels;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\Decimal;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\ExchangeRates;

/**
 * Selling prices per extension for customers (THREAT-MODEL-DOMAIN-PRICING.md
 * DX-5, DX-13): the same registrar choice and price rules as the admin
 * Domain extensions page, loaded once per request. Only selling prices,
 * featured order and labels come out; costs and registrars never do.
 */
final class ExtensionQuotes
{
    /** @var array<string, list<RegistrarOffer>>|null */
    private ?array $offers = null;
    /** @var array<string, ExtensionSettings>|null */
    private ?array $settings = null;
    private bool $loaded = false;
    private ?DomainPricingSettings $pricing = null;
    private ?ExchangeRates $exchange = null;
    private ?string $rateSetId = null;

    /** @param array<string, string> $registrars provider => environment */
    public function __construct(
        private readonly array $registrars,
        private readonly DomainCostReport $costs,
        private readonly ExtensionSettingsStore $store,
        private readonly FxRateStore $rates,
        private readonly Clock $clock,
        private readonly OrderLevels $levels,
    ) {
    }

    /** The register and renew price, or null when the extension is not sold online. */
    public function quote(string $tld): ?ExtensionPrices
    {
        return $this->checkoutQuote($tld)?->prices;
    }

    /**
     * The same quote plus what the order line snapshots and never shows the
     * customer: the chosen registrar, its register cost and the rate set (DX-6).
     */
    public function checkoutQuote(string $tld): ?CheckoutQuote
    {
        $this->load();
        if ($this->pricing === null || $this->exchange === null || $this->rateSetId === null) {
            return null;
        }
        $choice = RegistrarChoice::choose($this->taking($tld), ($this->settings()[$tld] ?? null)?->pinnedRegistrar, $this->clock->now(), $this->exchange);
        if ($choice->chosen === null) {
            return null;
        }
        $prices = ExtensionPrices::for($choice->chosen->cost, $this->pricing, $this->exchange, $this->settings()[$tld] ?? null);

        $byRegistry = WhoisPrivacy::byRegistry($tld);
        $offered = $byRegistry || WhoisPrivacy::offered($choice->chosen->registrar, isset($this->settings()[$tld]) ? $this->settings()[$tld]->privacyOffered : true);

        return $prices->usd['register'] === null ? null : new CheckoutQuote($prices, $choice->chosen->registrar, $choice->chosen->cost->register, $this->rateSetId, $offered, $byRegistry);
    }

    /**
     * PV-141: the one-year renew price at the registrar holding the domain,
     * never the registrar checkout would choose today. Null when that
     * registrar has no healthy accepted cost for the extension (DX-3), or the
     * renewal is below the margin floor: not sold online (fails closed).
     */
    public function renewalQuote(string $tld, string $registrar): ?RenewalQuote
    {
        $this->load();
        if ($this->pricing === null || $this->exchange === null || $this->rateSetId === null) {
            return null;
        }
        $cutoff = $this->clock->now()->modify('-' . RegistrarChoice::HEALTHY_HOURS . ' hours');
        $offer = null;
        foreach ($this->offers()[$tld] ?? [] as $candidate) {
            if ($candidate->registrar === $registrar && $candidate->fetchedAt >= $cutoff) {
                $offer = $candidate;
            }
        }
        if ($offer === null) {
            return null;
        }
        $own = $this->settings()[$tld] ?? null;
        $prices = ExtensionPrices::for($offer->cost, $this->pricing, $this->exchange, $own);
        $usd = $prices->usd['renew'];
        $ngn = $prices->ngn['renew'];
        if ($usd === null || $ngn === null || $usd <= 0 || $ngn <= 0) {
            return null;
        }
        // DX-9: the grace fee is in USD cents; NGN uses the same rate set, rounded up.
        $fee = $own === null ? 0 : ($own->graceFeeMinor ?? 0);
        try {
            $feeNgn = $fee === 0 ? 0 : Decimal::ceilToInt($this->exchange->convert($fee, CostCurrency::USD, Currency::NGN));
        } catch (\Throwable) {
            return null;
        }

        return new RenewalQuote(
            $usd,
            $ngn,
            $registrar,
            $offer->cost->renew,
            $this->rateSetId,
            $own === null ? ExtensionSettings::DEFAULT_GRACE_DAYS : ($own->graceDays ?? ExtensionSettings::DEFAULT_GRACE_DAYS),
            $fee,
            $feeNgn,
        );
    }

    /**
     * PV-260: the one-year transfer price for a transfer in, at the registrar
     * the DX-2 and DX-3 choice picks among those that can take transfers here
     * (`$transferable`, PV-268) and have a transfer cost. Null when none can,
     * or the transfer or renew price is not sold online (fails closed).
     *
     * @param list<string> $transferable
     */
    public function transferQuote(string $tld, array $transferable): ?TransferQuote
    {
        $this->load();
        if ($this->pricing === null || $this->exchange === null || $this->rateSetId === null) {
            return null;
        }
        $offers = array_values(array_filter(
            $this->offers()[$tld] ?? [],
            static fn (RegistrarOffer $offer): bool => $offer->cost->transfer !== null && in_array($offer->registrar, $transferable, true),
        ));
        $own = $this->settings()[$tld] ?? null;
        $choice = RegistrarChoice::choose($offers, $own?->pinnedRegistrar, $this->clock->now(), $this->exchange);
        $chosen = $choice->chosen;
        if ($chosen === null || $chosen->cost->transfer === null) {
            return null;
        }
        $prices = ExtensionPrices::for($chosen->cost, $this->pricing, $this->exchange, $own);
        $usd = $prices->usd['transfer'];
        $ngn = $prices->ngn['transfer'];
        $renewUsd = $prices->usd['renew'];
        $renewNgn = $prices->ngn['renew'];
        if ($usd === null || $ngn === null || $renewUsd === null || $renewNgn === null || $usd <= 0 || $ngn <= 0) {
            return null;
        }
        $byRegistry = WhoisPrivacy::byRegistry($tld);

        return new TransferQuote(
            $usd,
            $ngn,
            $renewUsd,
            $renewNgn,
            $chosen->registrar,
            $chosen->cost->transfer,
            $this->rateSetId,
            $byRegistry || WhoisPrivacy::offered($chosen->registrar, $own === null ? true : $own->privacyOffered),
            $byRegistry,
        );
    }

    /**
     * OS-17: the offers of registrars that are On for new orders of this extension.
     *
     * @return list<RegistrarOffer>
     */
    private function taking(string $tld): array
    {
        return array_values(array_filter($this->offers()[$tld] ?? [], fn (RegistrarOffer $offer): bool => $this->levels->level($offer->registrar, $tld) === OrderLevel::On));
    }

    private function load(): void
    {
        if (!$this->loaded) {
            $this->loaded = true;
            $this->pricing = $this->store->pricing();
            $stored = $this->rates->latestAccepted();
            $this->exchange = $stored?->rates;
            $this->rateSetId = $stored?->id;
        }
    }

    /** @return list<string> every extension some registrar offers, alphabetical; quote() decides which are sold */
    public function extensions(): array
    {
        $tlds = array_map('strval', array_keys($this->offers()));
        sort($tlds);

        return $tlds;
    }

    /**
     * The registrars with a price list for this extension, for staff pages
     * only (the lookup coverage report, DS-31); never shown to customers.
     *
     * @return list<string>
     */
    public function offeredBy(string $tld): array
    {
        return array_values(array_unique(array_map(static fn (RegistrarOffer $o): string => $o->registrar, $this->offers()[$tld] ?? [])));
    }

    /** @return list<string> featured extensions in their order (CR-003, DX-10) */
    public function featured(): array
    {
        $featured = array_filter($this->settings(), static fn (ExtensionSettings $s): bool => $s->featuredOrder !== null);
        uasort($featured, static fn (ExtensionSettings $a, ExtensionSettings $b): int => $a->featuredOrder <=> $b->featuredOrder);

        return array_values(array_map(static fn (ExtensionSettings $s): string => $s->tld->value, $featured));
    }

    /** The price-list tab for this extension (DS-12). */
    public function category(string $tld): string
    {
        return ExtensionCategory::of($tld, ($this->settings()[$tld] ?? null)?->category);
    }

    public function label(string $tld): string
    {
        return isset($this->settings()[$tld]) ? $this->settings()[$tld]->label : 'none';
    }

    /** @return array<string, list<RegistrarOffer>> */
    private function offers(): array
    {
        if ($this->offers === null) {
            $this->offers = [];
            foreach ($this->registrars as $registrar => $environment) {
                $snapshot = $this->costs->latestSnapshot($registrar, $environment, true);
                if ($snapshot === null) {
                    continue;
                }
                foreach ($this->costs->items($snapshot->id) as $cost) {
                    $this->offers[$cost->tld->value][] = new RegistrarOffer($registrar, $cost, $snapshot->fetchedAt);
                }
            }
        }

        return $this->offers;
    }

    /** @return array<string, ExtensionSettings> */
    private function settings(): array
    {
        return $this->settings ??= $this->store->all();
    }
}
