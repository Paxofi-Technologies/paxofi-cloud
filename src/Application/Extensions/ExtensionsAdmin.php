<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Extensions;

use PaxofiCloud\Application\Operations\Switches\OrderLevel;
use PaxofiCloud\Application\Operations\Switches\OrderLevels;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DomainCostReport;
use PaxofiCloud\Application\Contracts\ExtensionSettingsStore;
use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\Decimal;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\ExchangeRates;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\ProfitCap;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\TldName;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The admin Domain extensions page (THREAT-MODEL-DOMAIN-PRICING.md DX-2 to
 * DX-5, DX-9 to DX-13). Every extension any registrar offers, with the
 * registrar that would take new registrations, the other healthy offers and
 * the one-year selling prices in USD and NGN.
 *
 * `catalogue.view` reads. `catalogue.manage` changes an extension's pin,
 * featured order, label, grace and redemption. The pricing settings (markup,
 * minimum margin, rounding) also need `catalogue.manage` plus a fresh
 * authenticator code, at most 5 tries per 15 minutes (DX-11 as amended:
 * `settings.manage` is held only by Super Admin, which a sole founder cannot
 * be granted). Every change is audited with before and after (DX-12).
 */
final readonly class ExtensionsAdmin
{
    public const int PAGE_SIZE = 25;
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;

    /**
     * @param array<string, string> $registrars provider => environment, in ranking order
     * @param \Closure(string, string, ClientContext): bool $verifyCode staff ID, authenticator or recovery code, client (§6.28)
     */
    public function __construct(
        private array $registrars,
        private StaffAuthorizer $authorizer,
        private DomainCostReport $costs,
        private ExtensionSettingsStore $settings,
        private FxRateStore $rates,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private Clock $clock,
        private AuditTrail $audit,
        private OrderLevels $levels,
    ) {
    }

    /**
     * @return array{
     *     can_manage: bool, registrars: list<string>, labels: list<string>, categories: list<string>,
     *     pricing: ?array{markup_bp: int, min_margin_bp: int, usd_step: int, ngn_step: int, max_profit_usd: ?int},
     *     fx: ?array{fetched_at: string, source: string}, total: int, page: int, page_size: int,
     *     rows: list<array{
     *         tld: string, featured_order: ?int, label: string, pinned_registrar: ?string, pin_unavailable: bool,
     *         chosen_registrar: ?string, only_registrar: ?string, offers: list<array{registrar: string, register: int, renew: int, currency: string, new_orders: string}>,
     *         cost: ?array<string, ?int>, usd: ?array<string, ?int>, ngn: ?array<string, ?int>, grace_days: int, grace_fee: int,
     *         redemption_days: int, redemption_fee: ?int, lifecycle_set: bool, category: ?string, category_shown: string,
     *         overrides: array{usd: array<string, ?int>, ngn: array<string, ?int>}, overrides_ignored: list<string>,
     *         privacy_offered: bool, privacy_available: bool, privacy_by_registry: bool
     *     }>
     * }
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client, string $search = '', int $page = 1, bool $featuredOnly = false): array
    {
        $principal = $this->authorizer->authorize($staffId, Permission::CatalogueView, $client);
        $now = $this->clock->now();

        /** @var array<string, list<RegistrarOffer>> $offers */
        $offers = [];
        foreach ($this->registrars as $registrar => $environment) {
            $snapshot = $this->costs->latestSnapshot($registrar, $environment, true);
            if ($snapshot === null) {
                continue;
            }
            foreach ($this->costs->items($snapshot->id) as $cost) {
                $offers[$cost->tld->value][] = new RegistrarOffer($registrar, $cost, $snapshot->fetchedAt);
            }
        }
        $settings = $this->settings->all();
        $pricing = $this->settings->pricing();
        $rates = $this->rates->latestAccepted();

        $needle = strtolower(ltrim(trim($search), '.'));
        $tlds = array_keys($offers + $settings);
        $tlds = array_values(array_filter($tlds, static function (string|int $tld) use ($needle, $featuredOnly, $settings): bool {
            $tld = (string) $tld;

            return ($needle === '' || str_contains($tld, $needle)) && (!$featuredOnly || ($settings[$tld]->featuredOrder ?? null) !== null);
        }));
        // Featured first in their order, then alphabetical.
        usort($tlds, static fn (string|int $a, string|int $b): int => [($settings[(string) $a]->featuredOrder ?? PHP_INT_MAX), (string) $a]
            <=> [($settings[(string) $b]->featuredOrder ?? PHP_INT_MAX), (string) $b]);

        $total = count($tlds);
        $page = max(1, min($page, max(1, (int) ceil($total / self::PAGE_SIZE))));
        $rows = [];
        foreach (array_slice($tlds, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE) as $tld) {
            $tld = (string) $tld;
            $own = $settings[$tld] ?? new ExtensionSettings(new TldName($tld));
            // OS-17: chosen among the registrars that are On for new orders; every healthy offer is still shown.
            $choice = RegistrarChoice::choose($this->taking($offers[$tld] ?? []), $own->pinnedRegistrar, $now, $rates?->rates);
            $healthy = RegistrarChoice::choose($offers[$tld] ?? [], null, $now, $rates?->rates)->healthy;
            $prices = $choice->chosen !== null && $pricing !== null && $rates !== null
                ? ExtensionPrices::for($choice->chosen->cost, $pricing, $rates->rates, $own)
                : null;
            $rows[] = [
                'tld' => $tld,
                'featured_order' => $own->featuredOrder,
                'label' => $own->label,
                'pinned_registrar' => $own->pinnedRegistrar,
                'pin_unavailable' => $choice->pinUnavailable,
                'chosen_registrar' => $choice->chosen?->registrar,
                'only_registrar' => RegistrarChoice::onlyRegistrar($tld),
                'offers' => array_map(fn (RegistrarOffer $o): array => [
                    'registrar' => $o->registrar,
                    'register' => $o->cost->register->minor,
                    'renew' => $o->cost->renew->minor,
                    'currency' => $o->cost->register->currency->value,
                    'new_orders' => $this->levels->level($o->registrar, $tld)->value,
                ], $healthy),
                'cost' => $choice->chosen === null ? null : self::costs($choice->chosen, $rates?->rates),
                'usd' => $prices?->usd,
                'ngn' => $prices?->ngn,
                'grace_days' => $own->graceDays ?? ExtensionSettings::DEFAULT_GRACE_DAYS,
                'grace_fee' => $own->graceFeeMinor ?? 0,
                'redemption_days' => $own->redemptionDays ?? ExtensionSettings::DEFAULT_REDEMPTION_DAYS,
                'redemption_fee' => $own->redemptionFeeMinor,
                'lifecycle_set' => $own->graceDays !== null || $own->redemptionDays !== null,
                'category' => $own->category,
                'category_shown' => ExtensionCategory::of($tld, $own->category),
                'overrides' => [
                    'usd' => array_map(static fn (string $a): ?int => $own->override('usd', $a), array_combine(ExtensionSettings::OVERRIDE_ACTIONS, ExtensionSettings::OVERRIDE_ACTIONS)),
                    'ngn' => array_map(static fn (string $a): ?int => $own->override('ngn', $a), array_combine(ExtensionSettings::OVERRIDE_ACTIONS, ExtensionSettings::OVERRIDE_ACTIONS)),
                ],
                'overrides_ignored' => $prices === null ? [] : $prices->ignored,
                // PV-104, PV-108: the staff switch, and whether the chosen registrar can make it private.
                'privacy_offered' => $own->privacyOffered,
                'privacy_available' => WhoisPrivacy::byRegistry($tld) || ($choice->chosen !== null && WhoisPrivacy::offered($choice->chosen->registrar, $own->privacyOffered)),
                // PV-112: the .ng registry keeps every name private; the staff switch does not apply.
                'privacy_by_registry' => WhoisPrivacy::byRegistry($tld),
            ];
        }

        return [
            'can_manage' => $principal->can(Permission::CatalogueManage),
            // DX-16: the registrars a pin may name.
            'registrars' => array_values(array_filter(array_map('strval', array_keys($this->registrars)), RegistrarChoice::canRegister(...))),
            'labels' => ExtensionSettings::LABELS,
            'categories' => ExtensionCategory::ALL,
            'pricing' => $pricing === null ? null : [
                'markup_bp' => $pricing->markup->basisPoints,
                'min_margin_bp' => $pricing->minimumMargin->value,
                'usd_step' => $pricing->usdStep->minorUnits,
                'ngn_step' => $pricing->ngnStep->minorUnits,
                // DX-17: US cents, null = no cap.
                'max_profit_usd' => $pricing->profitCap?->usdMinor,
            ],
            'fx' => $rates === null ? null : ['fetched_at' => $rates->fetchedAt->format(\DATE_ATOM), 'source' => $rates->rates->source],
            'total' => $total,
            'page' => $page,
            'page_size' => self::PAGE_SIZE,
            'rows' => $rows,
        ];
    }

    /**
     * @param array<array-key, mixed> $input tld, pinned_registrar, featured_order, label, grace_days, grace_fee, redemption_days, redemption_fee, category, prices, privacy_offered (missing means offered, PV-108)
     * @throws ExtensionChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function saveExtension(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::CatalogueManage, $client);
        $allowed = ['tld', 'pinned_registrar', 'featured_order', 'label', 'grace_days', 'grace_fee', 'redemption_days', 'redemption_fee', 'category', 'prices', 'privacy_offered'];
        $privacy = $input['privacy_offered'] ?? true;
        if (array_diff(array_keys($input), $allowed) !== [] || !is_string($input['tld'] ?? null) || !is_bool($privacy)) {
            throw new ExtensionChangeRefused(ExtensionChangeRefused::INVALID);
        }
        try {
            $next = new ExtensionSettings(
                new TldName($input['tld']),
                self::nullableString($input['pinned_registrar'] ?? null),
                self::nullableInt($input['featured_order'] ?? null),
                is_string($input['label'] ?? null) ? $input['label'] : 'none',
                self::nullableInt($input['grace_days'] ?? null),
                self::nullableInt($input['grace_fee'] ?? null),
                self::nullableInt($input['redemption_days'] ?? null),
                self::nullableInt($input['redemption_fee'] ?? null),
                self::nullableString($input['category'] ?? null),
                self::overrides($input['prices'] ?? null),
                $privacy,
            );
        } catch (\InvalidArgumentException) {
            throw new ExtensionChangeRefused(ExtensionChangeRefused::INVALID);
        }
        $only = RegistrarChoice::onlyRegistrar($next->tld->value);
        // GO-13, DX-16: never pin a registrar that may not sell this extension or that we cannot register with.
        if ($next->pinnedRegistrar !== null && (($only !== null && $next->pinnedRegistrar !== $only) || !RegistrarChoice::canRegister($next->pinnedRegistrar))) {
            throw new ExtensionChangeRefused(ExtensionChangeRefused::REGISTRAR_NOT_ALLOWED);
        }
        $this->refuseBelowFloor($next);
        $this->settings->save($next, $staffId, $this->clock->now());
        $this->audit->record(AuditEventType::DOMAIN_EXTENSION_CHANGED, AuditEvent::SUCCESS, $client, details: [
            'actor' => $staffId,
            'tld' => $next->tld->value,
        ] + $next->auditValues());
    }

    /**
     * @param array<array-key, mixed> $input markup_bp, min_margin_bp, usd_step, ngn_step, max_profit_usd (optional, US cents; missing or null = no cap, DX-17), code
     * @throws ExtensionChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function savePricing(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::CatalogueManage, $client);
        $retry = $this->limiter->hit('staff:domain_pricing:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        if ($retry > 0) {
            throw new ExtensionChangeRefused(ExtensionChangeRefused::THROTTLED, $retry);
        }
        $code = $input['code'] ?? null;
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            $this->audit->record(AuditEventType::DOMAIN_PRICING_CHANGE_REFUSED, AuditEvent::FAILURE, $client, details: ['actor' => $staffId, 'reason' => ExtensionChangeRefused::STEP_UP]);

            throw new ExtensionChangeRefused(ExtensionChangeRefused::STEP_UP);
        }
        if (array_diff(array_keys($input), ['markup_bp', 'min_margin_bp', 'usd_step', 'ngn_step', 'max_profit_usd', 'code']) !== []) {
            throw new ExtensionChangeRefused(ExtensionChangeRefused::INVALID);
        }
        try {
            $next = new DomainPricingSettings(
                new Markup(self::requiredInt($input['markup_bp'] ?? null)),
                new BasisPoints(self::requiredInt($input['min_margin_bp'] ?? null)),
                new RoundingStep(self::requiredInt($input['usd_step'] ?? null)),
                new RoundingStep(self::requiredInt($input['ngn_step'] ?? null)),
                self::profitCap($input['max_profit_usd'] ?? null),
            );
        } catch (\InvalidArgumentException) {
            throw new ExtensionChangeRefused(ExtensionChangeRefused::INVALID);
        }
        $this->settings->savePricing($next, $staffId, $this->clock->now());
        // The full state after the change; the previous event of this type holds the state before (DX-12).
        $this->audit->record(AuditEventType::DOMAIN_PRICING_CHANGED, AuditEvent::SUCCESS, $client, details: [
            'actor' => $staffId,
            'markup_bp' => $next->markup->basisPoints,
            'min_margin_bp' => $next->minimumMargin->value,
            'usd_step' => $next->usdStep->minorUnits,
            'ngn_step' => $next->ngnStep->minorUnits,
            // DX-17: US cents; 0 = no cap (audit details hold no nulls).
            'max_profit_usd' => $next->profitCap?->usdMinor ?? 0,
        ]);
    }

    /**
     * The optional profit cap (DX-17): null or missing = no cap.
     *
     * @throws \InvalidArgumentException
     */
    public static function profitCap(mixed $value): ?ProfitCap
    {
        $cents = self::nullableInt($value);

        return $cents === null ? null : new ProfitCap($cents);
    }

    /**
     * The chosen registrar's one-year cost per action, in USD cents, so staff
     * see the base price before any pricing settings exist. Admin only (DX-13).
     *
     * @return array<string, ?int>
     */
    /**
     * The chosen registrar's costs in USD cents for the grey "cost" hint. GO-12:
     * an NGN cost (go54) is converted at the accepted rate set and rounded up,
     * the same figure the choice compared; without rates it is not shown.
     *
     * @return array<string, ?int>
     */
    private static function costs(RegistrarOffer $offer, ?ExchangeRates $rates): array
    {
        $usd = static function (?CostAmount $a) use ($rates): ?int {
            if ($a === null) {
                return null;
            }
            if ($a->currency === CostCurrency::USD) {
                return $a->minor;
            }

            return $rates === null ? null : Decimal::ceilToInt($rates->convert($a->minor, $a->currency, Currency::USD));
        };

        return [
            'register' => $usd($offer->cost->register),
            'renew' => $usd($offer->cost->renew),
            'transfer' => $usd($offer->cost->transfer),
            'restore' => $usd($offer->cost->restore),
        ];
    }

    /**
     * DX-14: a staff price must be at or above today's floor (cost plus the
     * minimum margin) for the registrar that would take the order. Checked
     * again at every quote, so a later cost rise never sells at a loss.
     *
     * @throws ExtensionChangeRefused
     */
    private function refuseBelowFloor(ExtensionSettings $next): void
    {
        $hasOverride = false;
        foreach (['usd', 'ngn'] as $currency) {
            foreach (ExtensionSettings::OVERRIDE_ACTIONS as $action) {
                $hasOverride = $hasOverride || $next->override($currency, $action) !== null;
            }
        }
        if (!$hasOverride) {
            return;
        }
        $pricing = $this->settings->pricing();
        $rates = $this->rates->latestAccepted();
        $offers = [];
        foreach ($this->registrars as $registrar => $environment) {
            $snapshot = $this->costs->latestSnapshot($registrar, $environment, true);
            if ($snapshot === null) {
                continue;
            }
            foreach ($this->costs->items($snapshot->id) as $cost) {
                if ($cost->tld->value === $next->tld->value) {
                    $offers[] = new RegistrarOffer($registrar, $cost, $snapshot->fetchedAt);
                }
            }
        }
        // With no registrar On, the floor is still checked against the cost we would compare.
        $taking = $this->taking($offers);
        $choice = RegistrarChoice::choose($taking === [] ? $offers : $taking, $next->pinnedRegistrar, $this->clock->now(), $rates?->rates);
        if ($pricing === null || $rates === null || $choice->chosen === null) {
            throw new ExtensionChangeRefused(ExtensionChangeRefused::BELOW_FLOOR);
        }
        $prices = ExtensionPrices::for($choice->chosen->cost, $pricing, $rates->rates, $next);
        if ($prices->ignored !== []) {
            throw new ExtensionChangeRefused(ExtensionChangeRefused::BELOW_FLOOR);
        }
    }

    /**
     * OS-17: the offers of registrars that are On for new orders of their extension.
     *
     * @param list<RegistrarOffer> $offers
     * @return list<RegistrarOffer>
     */
    private function taking(array $offers): array
    {
        return array_values(array_filter($offers, fn (RegistrarOffer $o): bool => $this->levels->level($o->registrar, $o->cost->tld->value) === OrderLevel::On));
    }

    /** @return array{usd: array<string, ?int>, ngn: array<string, ?int>} */
    private static function overrides(mixed $value): array
    {
        $out = ['usd' => [], 'ngn' => []];
        if ($value === null) {
            return $out;
        }
        if (!is_array($value) || array_diff(array_keys($value), ['usd', 'ngn']) !== []) {
            throw new \InvalidArgumentException('Prices must be {usd, ngn}.');
        }
        foreach (['usd', 'ngn'] as $currency) {
            $set = $value[$currency] ?? [];
            if (!is_array($set) || array_diff(array_keys($set), ExtensionSettings::OVERRIDE_ACTIONS) !== []) {
                throw new \InvalidArgumentException('Unknown price action.');
            }
            foreach (ExtensionSettings::OVERRIDE_ACTIONS as $action) {
                $out[$currency][$action] = self::nullableInt($set[$action] ?? null);
            }
        }

        return $out;
    }

    private static function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_int($value)) {
            throw new \InvalidArgumentException('Expected a whole number.');
        }

        return $value;
    }

    private static function requiredInt(mixed $value): int
    {
        return self::nullableInt($value) ?? throw new \InvalidArgumentException('Required.');
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('Expected text.');
        }

        return $value;
    }
}
