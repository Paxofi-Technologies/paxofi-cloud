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
use PaxofiCloud\Application\Contracts\HostingPlanChangeStore;
use PaxofiCloud\Application\Contracts\HostingRenewalStore;
use PaxofiCloud\Application\Contracts\HostingSuspensionStore;
use PaxofiCloud\Application\Contracts\InvoiceExpiryStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Domain\Identity\CustomerPermission;

/**
 * Turning the renewal of a hosting service off or on (THREAT-MODEL-HOSTING.md
 * HO-56). The caller has checked `hosting.manage`; ordering is checked here.
 */
final readonly class HostingRenewalChoice
{
    private const int PER_HOUR = 20;

    public function __construct(
        private HostingPlanChangeStore $services,
        private HostingRenewalStore $renewals,
        private HostingSuspensionStore $suspensions,
        private InvoiceExpiryStore $invoices,
        private BillingStore $billing,
        private ExclusiveLock $lock,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input service_id, renew
     * @return array{renews: bool}
     * @throws PlanChangeRefused
     */
    public function choose(string $identityId, string $accountId, ClientContext $client, array $input): array
    {
        $serviceId = $input['service_id'] ?? null;
        $renew = $input['renew'] ?? null;
        if (count($input) !== 2 || !is_string($serviceId) || preg_match('/^[a-f0-9]{32}$/D', $serviceId) !== 1 || !is_bool($renew)) {
            throw new PlanChangeRefused(PlanChangeRefused::MALFORMED);
        }
        if (!$this->billing->may($identityId, $accountId, CustomerPermission::OrdersPlace)) {
            throw new PlanChangeRefused(PlanChangeRefused::NOT_ALLOWED);
        }
        $retry = $this->limiter->hit('hosting:renew:' . $accountId, self::PER_HOUR, 3600);
        if ($retry > 0) {
            throw new PlanChangeRefused(PlanChangeRefused::TOO_MANY, $retry);
        }
        // The lock of plan changes and renewal invoices (HO-48), so no invoice is made for a service just turned off.
        $lock = HostingPlanChanges::LOCK . $serviceId;
        if (!$this->lock->acquire($lock)) {
            throw new PlanChangeRefused(PlanChangeRefused::BUSY, 5);
        }
        try {
            $now = $this->clock->now();
            $term = $this->services->term($accountId, $serviceId) ?? throw new PlanChangeRefused(PlanChangeRefused::NOT_FOUND);
            if ($term->paidUntil <= $now) {
                throw new PlanChangeRefused(PlanChangeRefused::PERIOD_OVER);
            }
            if (!$renew) {
                $this->cancelInvoice($term, $identityId, $client, $now);
            }
            if ($this->suspensions->setRenew($accountId, $serviceId, $renew, $now)) {
                $this->audit->record(AuditEventType::HOSTING_RENEWAL_CHOSEN, AuditEvent::SUCCESS, $client, $identityId, $accountId, ['service' => $serviceId, 'renew' => $renew]);
            }
        } finally {
            $this->lock->release($lock);
        }

        return ['renews' => $renew];
    }

    private function cancelInvoice(HostingTerm $term, string $identityId, ClientContext $client, \DateTimeImmutable $now): void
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
        $this->audit->record(AuditEventType::ORDER_CANCELLED, AuditEvent::SUCCESS, $client, $identityId, $term->service->accountId, ['order' => $renewal->orderId, 'reason' => 'not_renewed']);
    }
}
