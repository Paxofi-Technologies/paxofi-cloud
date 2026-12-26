<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Billing\BillingAccount;
use PaxofiCloud\Application\Checkout\Checkout;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Contracts\BillingStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DuplicateIdempotencyKey;
use PaxofiCloud\Application\Contracts\ExclusiveLock;
use PaxofiCloud\Application\Contracts\HostingPlanChangeStore;
use PaxofiCloud\Application\Contracts\HostingRenewalStore;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Contracts\InvoiceExpiryStore;
use PaxofiCloud\Application\Contracts\OrderStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\TaxRateStore;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Hosting\TermShare;
use PaxofiCloud\Domain\Identity\CustomerPermission;
use PaxofiCloud\Domain\Money\Money;

/**
 * Changing the plan of a hosting service (THREAT-MODEL-HOSTING.md HO-22, HO-40
 * to HO-43). The customer picks a plan with the same billing period; the
 * worker checks that what the account uses fits; the customer confirms the
 * amount shown. More to pay makes an ordinary order; otherwise the worker
 * applies it and the difference becomes account credit. Every amount is worked
 * out here, never in the browser.
 *
 * @phpstan-type PlanQuote array{pay: int, tax: int, credit: int, price: int, net: int, credits: array<string, int>}
 */
final readonly class HostingPlanChanges
{
    /** Too close to the end an unpaid invoice could outlive the term. */
    public const int MIN_DAYS_LEFT = 7;
    /** A checked plan can be confirmed for this long. */
    public const int CONFIRM_SECONDS = 1800;
    /** Held while a change is confirmed or a renewal is invoiced (HO-48). */
    public const string LOCK = 'hosting-change:';
    private const int ASKS_PER_HOUR = 20;
    private const string ID = '/^[a-f0-9]{32}$/D';

    public function __construct(
        private HostingPlanChangeStore $changes,
        private HostingOffers $offers,
        private HostingServerStore $servers,
        private BillingStore $billing,
        private TaxRateStore $taxes,
        private OrderStore $orders,
        private HostingRenewalStore $renewals,
        private InvoiceExpiryStore $invoices,
        private ExclusiveLock $lock,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
        private string $termsVersion,
    ) {
    }

    /**
     * The plans this service can move to, with what each costs or gives back
     * now, and the change under way.
     *
     * @return array<string, mixed>
     * @throws PlanChangeRefused
     */
    public function options(string $accountId, mixed $serviceId): array
    {
        $term = $this->term($accountId, $serviceId);
        $now = $this->clock->now();
        $problem = null;
        $plans = [];
        try {
            [$tax] = $this->ready($term, $now);
            foreach ($this->targets($term) as $offer) {
                $quote = $this->quote($term, $offer, $tax, $now);
                if ($quote !== null) {
                    $plans[] = ['plan' => $offer->slug, 'name' => $offer->name, 'description' => $offer->description, 'price' => $quote['price'], 'pay' => $quote['pay'], 'tax' => $quote['tax'], 'credit' => $quote['credit']];
                }
            }
        } catch (PlanChangeRefused $e) {
            $problem = $e->reason;
        }

        return [
            'plan' => $term->planName,
            'cycle' => $term->service->cycle->value,
            'currency' => $term->currency->value,
            'price' => $term->priceMinor,
            'paid_until' => $term->paidUntil->format(\DATE_ATOM),
            'days_left' => TermShare::at($term->startedAt, $term->paidUntil, $now)->daysLeft,
            'problem' => $problem,
            'plans' => $plans,
            'terms_version' => $this->termsVersion,
            'change' => $this->state($term, $now),
        ];
    }

    /**
     * Asks the worker whether the plan fits.
     *
     * @param array<array-key, mixed> $input service_id, plan
     * @return array<string, mixed>
     * @throws PlanChangeRefused
     */
    public function ask(string $identityId, string $accountId, array $input): array
    {
        $plan = $input['plan'] ?? null;
        if (array_diff(array_keys($input), ['service_id', 'plan']) !== [] || !is_string($plan) || strlen($plan) > 64) {
            throw new PlanChangeRefused(PlanChangeRefused::MALFORMED);
        }
        $this->mayOrder($identityId, $accountId);
        $term = $this->term($accountId, $input['service_id'] ?? null);
        $retry = $this->limiter->hit('hosting:change:' . $accountId, self::ASKS_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new PlanChangeRefused(PlanChangeRefused::TOO_MANY, $retry);
        }
        $now = $this->clock->now();
        [$tax] = $this->ready($term, $now);
        $offer = null;
        foreach ($this->targets($term) as $target) {
            $offer = $target->slug === $plan ? $target : $offer;
        }
        if ($offer === null || $this->quote($term, $offer, $tax, $now) === null) {
            throw new PlanChangeRefused(PlanChangeRefused::UNAVAILABLE);
        }
        $change = new HostingPlanChange(bin2hex(random_bytes(16)), $term->service->id, $identityId, $term->service->package, $offer->planId, $offer->name, $offer->package, HostingPlanChange::CHECKING, null, $now);
        if (!$this->changes->ask($change)) {
            throw new PlanChangeRefused(PlanChangeRefused::PENDING);
        }

        return ['change' => $this->state($term, $now)];
    }

    /**
     * Confirms the amount the customer saw: an order when there is more to
     * pay, otherwise the change itself.
     *
     * @param array<array-key, mixed> $input service_id, change, pay, credit, accept_terms
     * @return array{order_id: ?string, invoice_number: ?string}
     * @throws PlanChangeRefused
     */
    public function confirm(string $identityId, string $accountId, ClientContext $client, array $input): array
    {
        $changeId = $input['change'] ?? null;
        if (array_diff(array_keys($input), ['service_id', 'change', 'pay', 'credit', 'accept_terms']) !== [] || !is_string($changeId) || !is_int($input['pay'] ?? null) || !is_int($input['credit'] ?? null)) {
            throw new PlanChangeRefused(PlanChangeRefused::MALFORMED);
        }
        $this->mayOrder($identityId, $accountId);
        $term = $this->term($accountId, $input['service_id'] ?? null);
        if (($input['accept_terms'] ?? null) !== true) {
            throw new PlanChangeRefused(PlanChangeRefused::TERMS_REQUIRED);
        }
        $lock = self::LOCK . $term->service->id;
        if (!$this->lock->acquire($lock)) {
            throw new PlanChangeRefused(PlanChangeRefused::BUSY, 2);
        }
        try {
            // Read again under the lock: another tab may have confirmed first.
            return $this->confirmLocked($identityId, $this->term($accountId, $term->service->id), $client, $changeId, $input['pay'], $input['credit']);
        } finally {
            $this->lock->release($lock);
        }
    }

    /** @return array{order_id: ?string, invoice_number: ?string} */
    private function confirmLocked(string $identityId, HostingTerm $term, ClientContext $client, string $changeId, int $pay, int $credit): array
    {
        $now = $this->clock->now();
        $change = $this->changes->latest($term->service->id);
        if ($change === null || $change->id !== $changeId || $change->state !== HostingPlanChange::FITS || self::stale($change, $now)) {
            throw new PlanChangeRefused(PlanChangeRefused::NOT_READY);
        }
        [$tax, $billing] = $this->ready($term, $now);
        $offer = $this->target($term, $change);
        $quote = $offer === null ? null : $this->quote($term, $offer, $tax, $now);
        if ($offer === null || $quote === null) {
            throw new PlanChangeRefused(PlanChangeRefused::UNAVAILABLE);
        }
        if ($quote['pay'] !== $pay || $quote['credit'] !== $credit) {
            throw new PlanChangeRefused(PlanChangeRefused::PRICE_CHANGED);
        }
        $accountId = $term->service->accountId;
        if ($quote['pay'] > 0) {
            $retry = $this->limiter->hit('checkout:order:' . hash('sha256', $accountId), Checkout::ORDERS_PER_HOUR, 3600);
            if ($retry > 0) {
                throw new PlanChangeRefused(PlanChangeRefused::TOO_MANY, $retry);
            }
        }
        $this->cancelRenewal($term, $client, $identityId, $now);
        if ($quote['pay'] === 0) {
            if (!$this->changes->applying($change->id, $quote['price'], $quote['credits'], $now)) {
                throw new PlanChangeRefused(PlanChangeRefused::NOT_READY);
            }
            $this->audit->record(AuditEventType::HOSTING_PLAN_CHANGE_ASKED, AuditEvent::SUCCESS, $client, $identityId, $accountId, [
                'service' => $term->service->id, 'plan' => $offer->planId, 'credit_minor' => $quote['credit'], 'currency' => strtolower($term->currency->value),
            ]);

            return ['order_id' => null, 'invoice_number' => null];
        }
        [$orderId, $invoiceNumber] = $this->order($identityId, $term, $billing, $tax, $offer, $quote, $change, $now);
        if (!$this->changes->ordered($change->id, $orderId, 1, $quote['price'])) {
            throw new PlanChangeRefused(PlanChangeRefused::NOT_READY);
        }
        $this->audit->record(AuditEventType::ORDER_PLACED, AuditEvent::SUCCESS, $client, $identityId, $accountId, [
            'order' => $orderId, 'lines' => 1, 'total_minor' => $quote['pay'], 'currency' => strtolower($term->currency->value), 'flagged' => false, 'kind' => 'hosting_change', 'service' => $term->service->id,
        ]);

        return ['order_id' => $orderId, 'invoice_number' => $invoiceNumber];
    }

    /** HO-48: an unpaid renewal invoice is for the old plan; the renewal run makes a new one at the new plan's price. */
    private function cancelRenewal(HostingTerm $term, ClientContext $client, string $identityId, \DateTimeImmutable $now): void
    {
        $renewal = $this->renewals->open($term->service->id);
        if ($renewal === null) {
            return;
        }
        if ($renewal->orderId === null) {
            // The run stopped halfway; its next pass finishes the invoice.
            throw new PlanChangeRefused(PlanChangeRefused::BUSY, 60);
        }
        if ($this->invoices->cancel($term->service->accountId, $renewal->orderId, $now) !== 'cancelled') {
            throw new PlanChangeRefused(PlanChangeRefused::RENEWAL_PAYING);
        }
        $this->audit->record(AuditEventType::ORDER_CANCELLED, AuditEvent::SUCCESS, $client, $identityId, $term->service->accountId, ['order' => $renewal->orderId, 'reason' => 'plan_change']);
    }

    /**
     * @param PlanQuote $quote
     * @return array{string, string} order ID, invoice number
     */
    private function order(string $identityId, HostingTerm $term, BillingAccount $billing, TaxRate $tax, HostingOffer $offer, array $quote, HostingPlanChange $change, \DateTimeImmutable $now): array
    {
        $share = TermShare::at($term->startedAt, $term->paidUntil, $now);
        // One key per change: a crash between the order and the change finds the same order again.
        $key = 'hosting-change-' . $change->id;
        $order = new NewOrder(
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(16)),
            $term->service->accountId,
            $identityId,
            $term->currency,
            $tax,
            $billing->details,
            null,
            false,
            $this->termsVersion,
            $key,
            hash('sha256', $key),
            $now,
            $now->modify('+' . Checkout::EXPIRES_AFTER_SECONDS . ' seconds'),
            [new NewOrderLine(
                $term->service->domain,
                $quote['net'],
                $quote['tax'],
                $offer->price($term->currency)->renewal->minorUnits,
                null,
                max(1, $share->of($offer->cost->minorUnits)),
                $offer->cost->currency->value,
                null,
                hosting: new HostingLineChoice($offer->planId, $offer->name, $offer->package, $offer->cycle, DomainSource::Account, change: true),
            )],
        );
        try {
            return [$order->orderId, $this->orders->place($order)['invoice_number']];
        } catch (DuplicateIdempotencyKey) {
            $placed = $this->orders->findByIdempotencyKey($term->service->accountId, $key);
            $row = $placed === null ? null : $this->orders->find($term->service->accountId, $placed['id']);

            return $row === null ? throw new PlanChangeRefused(PlanChangeRefused::NOT_READY) : [$row['id'], $row['invoice_number']];
        }
    }

    /**
     * What moving now costs or gives back, or null when the old invoices
     * cannot carry the credit (staff refunded one by hand).
     *
     * @return PlanQuote|null
     */
    private function quote(HostingTerm $term, HostingOffer $offer, TaxRate $tax, \DateTimeImmutable $now): ?array
    {
        $dated = $offer->price($term->currency);
        // HO-48: like with like. A first-term price against a renewal price could give credit for a larger plan.
        $price = ($term->renewed ? $dated->renewal : $dated->firstTerm)->minorUnits;
        $net = TermShare::at($term->startedAt, $term->paidUntil, $now)->of($price - $term->priceMinor);
        if ($net > 0) {
            $vat = $tax->on(new Money($net, $term->currency))->minorUnits;

            return ['pay' => $net + $vat, 'tax' => $vat, 'credit' => 0, 'price' => $price, 'net' => $net, 'credits' => []];
        }
        $credits = $net === 0 ? [] : PaidHostingLine::share(-$net, $this->changes->paidLines($term->service->id));

        return $credits === null ? null : ['pay' => 0, 'tax' => 0, 'credit' => array_sum($credits), 'price' => $price, 'net' => 0, 'credits' => $credits];
    }

    /**
     * @return array{TaxRate, BillingAccount}
     * @throws PlanChangeRefused
     */
    private function ready(HostingTerm $term, \DateTimeImmutable $now): array
    {
        $billing = $this->billing->find($term->service->accountId);
        if ($term->service->state !== ServiceState::Active || $billing === null || $billing->currency !== $term->currency) {
            throw new PlanChangeRefused(PlanChangeRefused::UNAVAILABLE);
        }
        if ($now < $term->startedAt) {
            throw new PlanChangeRefused(PlanChangeRefused::RENEWED);
        }
        if ($now->modify('+' . self::MIN_DAYS_LEFT . ' days') > $term->paidUntil) {
            throw new PlanChangeRefused(PlanChangeRefused::TERM_ENDING);
        }

        return [$this->taxes->inForce($billing->details->country, $now), $billing];
    }

    /** @return list<HostingOffer> other plans on sale for the same period that the service's own server has */
    private function targets(HostingTerm $term): array
    {
        $server = $this->servers->find($term->service->serverId);

        return array_values(array_filter(
            $this->offers->all(),
            static fn (HostingOffer $o): bool => $o->cycle === $term->service->cycle && $o->planId !== $term->service->planId && $o->package !== $term->service->package && $server?->offers($o->package) === true,
        ));
    }

    private function target(HostingTerm $term, HostingPlanChange $change): ?HostingOffer
    {
        foreach ($this->targets($term) as $offer) {
            if ($offer->planId === $change->planId && $offer->package === $change->package) {
                return $offer;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null the newest change as the customer sees it */
    private function state(HostingTerm $term, \DateTimeImmutable $now): ?array
    {
        $change = $this->changes->latest($term->service->id);
        if ($change === null || $change->state === HostingPlanChange::CANCELLED || ($change->state === HostingPlanChange::FITS && self::stale($change, $now))) {
            return null;
        }
        $answer = ['id' => $change->id, 'plan' => $change->planName, 'state' => $change->state, 'code' => null, 'order_id' => $change->orderId, 'invoice_number' => $change->invoiceNumber, 'credit' => $this->changes->creditOf($change->id), 'quote' => null];
        if ($change->state === HostingPlanChange::REFUSED || $change->state === HostingPlanChange::FAILED) {
            return ['code' => $change->code] + $answer;
        }
        if ($change->state === HostingPlanChange::FITS) {
            try {
                $offer = $this->target($term, $change);
                $quote = $offer === null ? null : $this->quote($term, $offer, $this->ready($term, $now)[0], $now);
            } catch (PlanChangeRefused) {
                $quote = null;
            }
            if ($quote === null) {
                return null;
            }

            return ['quote' => ['pay' => $quote['pay'], 'tax' => $quote['tax'], 'credit' => $quote['credit']]] + $answer;
        }

        return $answer;
    }

    private static function stale(HostingPlanChange $change, \DateTimeImmutable $now): bool
    {
        return $now->getTimestamp() - $change->requestedAt->getTimestamp() >= self::CONFIRM_SECONDS;
    }

    private function mayOrder(string $identityId, string $accountId): void
    {
        if (!$this->billing->may($identityId, $accountId, CustomerPermission::OrdersPlace)) {
            throw new PlanChangeRefused(PlanChangeRefused::NOT_ALLOWED);
        }
    }

    private function term(string $accountId, mixed $serviceId): HostingTerm
    {
        if (!is_string($serviceId) || preg_match(self::ID, $serviceId) !== 1) {
            throw new PlanChangeRefused(PlanChangeRefused::MALFORMED);
        }

        return $this->changes->term($accountId, $serviceId) ?? throw new PlanChangeRefused(PlanChangeRefused::NOT_FOUND);
    }
}
