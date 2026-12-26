<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\BillingStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ExclusiveLock;
use PaxofiCloud\Application\Contracts\HostingClosureStore;
use PaxofiCloud\Application\Contracts\HostingRenewalStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Domain\Hosting\EndedHosting;
use PaxofiCloud\Domain\Identity\CustomerPermission;

/**
 * "Get this hosting back" (THREAT-MODEL-HOSTING.md HO-85): one invoice, at the
 * normal renewal price, for a service that ended and whose files are still
 * kept. It charges nobody; paying it brings the hosting back.
 */
final readonly class HostingComeback
{
    private const int PER_HOUR = 20;

    public function __construct(
        private HostingClosureStore $closures,
        private HostingRenewalStore $renewals,
        private HostingRenewalInvoices $invoices,
        private BillingStore $billing,
        private ExclusiveLock $lock,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
    }

    /**
     * @return array{plan: string, cycle: string, price: int, tax: int, total: int, currency: string, kept_until: string, pay_days: int}
     * @throws PlanChangeRefused
     */
    public function quote(string $identityId, string $accountId, mixed $serviceId): array
    {
        [$closure, $quote] = $this->checked($identityId, $accountId, $serviceId, $this->clock->now());

        return [
            'plan' => $closure->term->planName,
            'cycle' => $closure->term->service->cycle->value,
            'price' => $quote->price->minorUnits,
            'tax' => $quote->taxMinor(),
            'total' => $quote->totalMinor(),
            'currency' => $closure->term->currency->value,
            'kept_until' => $closure->keptUntil->format(\DATE_ATOM),
            'pay_days' => EndedHosting::PAY_DAYS,
        ];
    }

    /**
     * @param array<array-key, mixed> $input service_id, total: what the member was shown
     * @return array{status: 'invoiced'}
     * @throws PlanChangeRefused
     */
    public function ask(string $identityId, string $accountId, ClientContext $client, array $input): array
    {
        $serviceId = $input['service_id'] ?? null;
        $total = $input['total'] ?? null;
        if (count($input) !== 2 || !is_string($serviceId) || !is_int($total)) {
            throw new PlanChangeRefused(PlanChangeRefused::MALFORMED);
        }
        $retry = $this->limiter->hit('hosting:comeback:' . $accountId, self::PER_HOUR, 3600);
        if ($retry > 0) {
            throw new PlanChangeRefused(PlanChangeRefused::TOO_MANY, $retry);
        }
        $now = $this->clock->now();
        $this->checked($identityId, $accountId, $serviceId, $now);
        $lock = HostingPlanChanges::LOCK . $serviceId;
        if (!$this->lock->acquire($lock)) {
            throw new PlanChangeRefused(PlanChangeRefused::BUSY, 5);
        }
        try {
            [$closure, $quote] = $this->checked($identityId, $accountId, $serviceId, $now);
            if ($quote->totalMinor() !== $total) {
                throw new PlanChangeRefused(PlanChangeRefused::PRICE_CHANGED);
            }
            $renewalId = $closure->comebackId;
            if ($renewalId === null) {
                $renewalId = $this->renewals->reserve($serviceId, $now, $now);
                if ($renewalId === null || !$this->closures->comebackAsked($closure->id, $renewalId)) {
                    throw new PlanChangeRefused(PlanChangeRefused::BUSY, 5);
                }
            }
            $until = $now->modify('+' . EndedHosting::PAY_DAYS . ' days');
            $this->invoices->place($closure->term, $quote, $renewalId, $identityId, $now, $until, $until, $client, $identityId);
            $this->audit->record(AuditEventType::HOSTING_COMEBACK_ASKED, AuditEvent::SUCCESS, $client, $identityId, $accountId, ['service' => $serviceId, 'total_minor' => $total]);
        } finally {
            $this->lock->release($lock);
        }

        return ['status' => 'invoiced'];
    }

    /**
     * @return array{HostingClosure, HostingRenewalQuote}
     * @throws PlanChangeRefused
     */
    private function checked(string $identityId, string $accountId, mixed $serviceId, \DateTimeImmutable $now): array
    {
        if (!is_string($serviceId) || preg_match('/^[a-f0-9]{32}$/D', $serviceId) !== 1) {
            throw new PlanChangeRefused(PlanChangeRefused::MALFORMED);
        }
        // It makes an invoice, so this is asked here as well as on the route.
        if (!$this->billing->may($identityId, $accountId, CustomerPermission::PaymentsMake)) {
            throw new PlanChangeRefused(PlanChangeRefused::NOT_ALLOWED);
        }
        $closure = $this->closures->find($accountId, $serviceId) ?? throw new PlanChangeRefused(PlanChangeRefused::NOT_FOUND);
        if (!$closure->mayComeBack($now)) {
            throw new PlanChangeRefused(PlanChangeRefused::PERIOD_OVER);
        }
        $quote = $this->invoices->quote($closure->term, $now);
        if (is_string($quote)) {
            throw new PlanChangeRefused(PlanChangeRefused::UNAVAILABLE);
        }

        return [$closure, $quote];
    }
}
