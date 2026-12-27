<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingClosureStore;
use PaxofiCloud\Application\Contracts\HostingRenewalStore;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\ProvisioningHandler;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/** Gives a hosting service its next term once the renewal is paid (THREAT-MODEL-HOSTING.md HO-47). Our records only: the worker then brings back a suspended account (HO-52). */
final readonly class HostingRenewHandler implements ProvisioningHandler
{
    public function __construct(private HostingRenewalStore $renewals, private HostingClosureStore $closures, private AuditTrail $audit, private Clock $clock)
    {
    }

    public function kind(): JobKind
    {
        return JobKind::HostingRenew;
    }

    public function run(ClaimedJob $job): JobOutcome
    {
        $renewal = $this->renewals->forLine($job->orderId, $job->lineNo);
        if ($renewal === null) {
            // The run that placed the order stopped before it was linked; the next run links it.
            return JobOutcome::retry('renewal_not_ready');
        }
        if ($renewal->state === HostingRenewal::PAID) {
            return JobOutcome::succeeded($renewal->serviceId);
        }
        if ($renewal->state !== HostingRenewal::INVOICED) {
            return JobOutcome::needsStaff('renewal_closed');
        }
        // HO-85: one that brings back an ended service starts now, not where the last period ended.
        $comeback = $this->closures->isComeback($renewal->id);
        $until = $comeback ? $this->closures->comeBack($renewal, $this->clock->now()) : $this->renewals->book($renewal, $this->clock->now());
        if ($until === null) {
            return JobOutcome::needsStaff('term_moved');
        }
        $this->audit->record(AuditEventType::HOSTING_RENEWED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $renewal->accountId, details: [
            'service' => $renewal->serviceId, 'order_id' => $job->orderId, 'until' => $until->format('Y-m-d'), 'comeback' => $comeback,
        ]);

        return JobOutcome::succeeded($renewal->serviceId);
    }
}
