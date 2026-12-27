<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Contracts\BillingStore;
use PaxofiCloud\Application\Contracts\DuplicateIdempotencyKey;
use PaxofiCloud\Application\Contracts\HostingPlanStore;
use PaxofiCloud\Application\Contracts\HostingRenewalStore;
use PaxofiCloud\Application\Contracts\OrderStore;
use PaxofiCloud\Application\Contracts\TaxRateStore;
use PaxofiCloud\Domain\Hosting\DomainSource;

/**
 * The invoice for one more period of a hosting service, at the renewal price
 * in force (THREAT-MODEL-HOSTING.md HO-44, HO-45): made by the renewal run, or
 * asked for by the customer once the service has ended (HO-85).
 */
final readonly class HostingRenewalInvoices
{
    public const string NO_PRICE = 'no_renewal_price';
    public const string NO_BILLING = 'no_billing_details';

    public function __construct(
        private HostingRenewalStore $renewals,
        private HostingPlanStore $plans,
        private BillingStore $billing,
        private TaxRateStore $taxes,
        private OrderStore $orders,
        private AuditTrail $audit,
        private string $termsVersion,
    ) {
    }

    /** @return HostingRenewalQuote|self::NO_PRICE|self::NO_BILLING */
    public function quote(HostingTerm $term, \DateTimeImmutable $now): HostingRenewalQuote|string
    {
        $plan = $this->plans->find($term->service->planId);
        // HO-45: a plan that is no longer sold still renews.
        $price = $plan?->definition->price($term->service->cycle, $term->currency, $now)?->renewal;
        $cost = $plan->costs[$term->service->cycle->value] ?? null;
        if ($plan === null || $price === null || $price->minorUnits < 1 || $cost === null) {
            return self::NO_PRICE;
        }
        $billing = $this->billing->find($term->service->accountId);
        if ($billing === null || $billing->currency !== $term->currency) {
            return self::NO_BILLING;
        }

        return new HostingRenewalQuote($price, $cost, $billing->details, $this->taxes->inForce($billing->details->country, $now));
    }

    /**
     * One order per renewal: after a crash the same renewal finds the same order again.
     *
     * @param string $placedBy the identity the order is placed for
     * @param string|null $actorId the member who asked, null for the run
     */
    public function place(HostingTerm $term, HostingRenewalQuote $quote, string $renewalId, string $placedBy, \DateTimeImmutable $now, \DateTimeImmutable $payableUntil, \DateTimeImmutable $dueAt, ClientContext $client, ?string $actorId = null): void
    {
        $service = $term->service;
        $key = 'hosting-renew-' . $renewalId;
        $order = new NewOrder(
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(16)),
            $service->accountId,
            $placedBy,
            $term->currency,
            $quote->tax,
            $quote->details,
            null,
            false,
            $this->termsVersion,
            $key,
            hash('sha256', $key),
            $now,
            $payableUntil,
            [new NewOrderLine(
                $service->domain,
                $quote->price->minorUnits,
                $quote->tax->on($quote->price)->minorUnits,
                $quote->price->minorUnits,
                null,
                $quote->cost->minorUnits,
                $quote->cost->currency->value,
                null,
                hosting: new HostingLineChoice($service->planId, $term->planName, $service->package, $service->cycle, DomainSource::Account, renew: true),
            )],
            $dueAt,
        );
        [$orderId, $priceMinor, $totalMinor] = [$order->orderId, $quote->price->minorUnits, $order->subtotalMinor() + $order->taxMinor()];
        try {
            $this->orders->place($order);
        } catch (DuplicateIdempotencyKey) {
            $placed = $this->orders->findByIdempotencyKey($service->accountId, $key);
            $row = $placed === null ? null : $this->orders->find($service->accountId, $placed['id']);
            if ($row === null) {
                throw new \RuntimeException('A renewal order could not be read back.');
            }
            [$orderId, $priceMinor, $totalMinor] = [$row['id'], $row['subtotal'], $row['total']];
        }
        if ($this->renewals->invoiced($renewalId, $orderId, 1, $priceMinor)) {
            $this->audit->record(AuditEventType::ORDER_PLACED, AuditEvent::SUCCESS, $client, $actorId, $service->accountId, [
                'order' => $orderId, 'lines' => 1, 'total_minor' => $totalMinor, 'currency' => strtolower($term->currency->value), 'flagged' => false, 'kind' => 'hosting_renew', 'service' => $service->id,
            ]);
        }
    }
}
