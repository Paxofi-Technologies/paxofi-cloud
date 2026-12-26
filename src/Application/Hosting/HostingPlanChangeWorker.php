<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingAccounts;
use PaxofiCloud\Application\Contracts\HostingPlanChangeStore;
use PaxofiCloud\Application\Contracts\HostingServerPaused;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Contracts\PlanChangeCredits;
use PaxofiCloud\Application\Payments\RefundCustomerNotice;
use PaxofiCloud\Application\Payments\RefundRefused;
use PaxofiCloud\Application\Payments\RefundStaffNotices;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Payments\RefundState;

/**
 * The worker's half of changing plan (THREAT-MODEL-HOSTING.md HO-41 to
 * HO-43): compares fresh usage with the new plan, applies a change with
 * nothing to pay, then books its credit. The credit comes only after the
 * server has the smaller package.
 */
final readonly class HostingPlanChangeWorker
{
    private const int RETRY_SECONDS = 300;
    private const int MAX_RETRY_SECONDS = 3600;

    public function __construct(
        private HostingPlanChangeStore $changes,
        private HostingServerStore $servers,
        private HostingAccounts $accounts,
        private HostingPackageSwitch $switch,
        private PlanChangeCredits $credits,
        private AuditTrail $audit,
        private Clock $clock,
        private ?RefundStaffNotices $staffNotices = null,
        private ?RefundCustomerNotice $customerNotice = null,
    ) {
    }

    /** @return int how many changes moved on: 0 or 1 */
    public function runOnce(): int
    {
        $now = $this->clock->now();
        $change = $this->changes->due($now, $this->accounts->simulated());
        if ($change === null) {
            return 0;
        }
        $term = $this->changes->termOf($change->serviceId);
        if ($change->state === HostingPlanChange::CHECKING) {
            $this->changes->answer($change->id, $term === null ? 'service_not_active' : $this->check($term->service, $change), $now);
        } elseif ($change->state === HostingPlanChange::CREDITING) {
            $this->credit($change, $term->service->accountId ?? null, $now);
        } elseif ($term === null || $term->service->state !== ServiceState::Active) {
            $this->failed($change, $term->service->accountId ?? null, 'service_not_active', $now);
        } else {
            $this->apply($change, $term->service, $now);
        }

        return 1;
    }

    /** HO-41: why the plan does not fit what the account uses now, or null. */
    private function check(HostingService $service, HostingPlanChange $change): ?string
    {
        $server = $this->servers->find($service->serverId);
        if ($server === null) {
            return HostingPackageSwitch::DIFFERS;
        }
        try {
            $usage = $this->accounts->usage($server, $service->userName);

            return $this->accounts->packageLimits($server, $change->package)->exceededBy($usage);
        } catch (HostingServerUnreadable|HostingServerPaused|\InvalidArgumentException) {
            return HostingPackageSwitch::UNREACHABLE;
        }
    }

    private function apply(HostingPlanChange $change, HostingService $service, \DateTimeImmutable $now): void
    {
        try {
            $result = $this->switch->run($service, $change->fromPackage, $change->package);
        } catch (HostingServerPaused) {
            $result = HostingPackageSwitch::UNREACHABLE;
        }
        if ($result === HostingPackageSwitch::REFUSED || $result === HostingPackageSwitch::DIFFERS) {
            $this->failed($change, $service->accountId, $result, $now);
        } elseif ($result !== HostingPackageSwitch::DONE) {
            $wait = min(self::MAX_RETRY_SECONDS, self::RETRY_SECONDS * ($change->tries + 1));
            $this->changes->later($change->id, $result, $now->modify('+' . $wait . ' seconds'));
        } elseif ($this->changes->applied($change->id, $now)) {
            $this->audit->record(AuditEventType::HOSTING_PLAN_SWITCHED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $service->accountId, details: [
                'service' => $change->serviceId, 'plan' => $change->planId,
            ]);
        }
    }

    private function credit(HostingPlanChange $change, ?string $accountId, \DateTimeImmutable $now): void
    {
        foreach ($this->changes->credits($change->id) as $invoiceId => $amount) {
            try {
                // The same ID every time, so a repeat after a crash books nothing twice.
                $refund = $this->credits->creditPlanChange(substr(hash('sha256', 'plan-change|' . $change->id . '|' . $invoiceId), 0, 32), $invoiceId, $amount, $now);
            } catch (RefundRefused) {
                $refund = null;
            }
            $this->changes->credited($change->id, $invoiceId, $refund?->refundId);
            if ($refund !== null) {
                $waiting = $refund->state === RefundState::PendingApproval;
                $this->staffNotices?->tell($refund, $waiting ? 'awaiting_approval' : 'requested', null);
                if (!$waiting) {
                    $this->customerNotice?->tell($refund);
                }
            }
            $this->audit->record(AuditEventType::HOSTING_PLAN_CREDITED, $refund === null ? AuditEvent::FAILURE : AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $accountId, details: [
                'service' => $change->serviceId, 'invoice' => $invoiceId, 'amount_minor' => $amount, 'result' => $refund === null ? 'needs_staff' : $refund->state->value,
            ]);
        }
        $this->changes->finished($change->id, $now);
    }

    private function failed(HostingPlanChange $change, ?string $accountId, string $code, \DateTimeImmutable $now): void
    {
        $this->changes->failed($change->id, $code, $now);
        $this->audit->record(AuditEventType::HOSTING_PLAN_SWITCHED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $accountId, details: ['service' => $change->serviceId, 'plan' => $change->planId, 'reason' => $code]);
    }
}
