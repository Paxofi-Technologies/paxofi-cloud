<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingPlanChangeStore;
use PaxofiCloud\Application\Contracts\HostingServerPaused;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\ProvisioningHandler;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/** Applies a larger plan once its invoice is paid (THREAT-MODEL-HOSTING.md HO-22, HO-43). */
final readonly class HostingChangeHandler implements ProvisioningHandler
{
    public function __construct(private HostingPlanChangeStore $changes, private HostingPackageSwitch $switch, private AuditTrail $audit, private Clock $clock)
    {
    }

    public function kind(): JobKind
    {
        return JobKind::HostingChange;
    }

    public function run(ClaimedJob $job): JobOutcome
    {
        $change = $this->changes->forLine($job->orderId, $job->lineNo);
        $term = $change === null ? null : $this->changes->termOf($change->serviceId);
        if ($change === null || $term === null) {
            return JobOutcome::needsStaff('line_missing');
        }
        if ($change->state === HostingPlanChange::DONE) {
            return JobOutcome::succeeded($change->serviceId);
        }
        if ($change->state !== HostingPlanChange::ORDERED) {
            // Paid after the order had ended and another change could have begun.
            return JobOutcome::needsStaff('change_closed');
        }
        if ($term->service->state !== ServiceState::Active || $term->paidUntil <= $this->clock->now()) {
            return JobOutcome::needsStaff('service_not_active');
        }
        try {
            $result = $this->switch->run($term->service, $change->fromPackage, $change->package);
        } catch (HostingServerPaused $e) {
            return JobOutcome::deferred('server_paused', $e->seconds);
        }
        if ($result === HostingPackageSwitch::UNREACHABLE) {
            return JobOutcome::retry($result);
        }
        if ($result === HostingPackageSwitch::UNCONFIRMED) {
            return JobOutcome::retryUncertain($result);
        }
        if ($result !== HostingPackageSwitch::DONE) {
            return JobOutcome::needsStaff($result);
        }
        if ($this->changes->applied($change->id, $this->clock->now())) {
            $this->audit->record(AuditEventType::HOSTING_PLAN_SWITCHED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $term->service->accountId, details: [
                'service' => $change->serviceId, 'plan' => $change->planId, 'order_id' => $job->orderId,
            ]);
        }

        return JobOutcome::succeeded($change->serviceId);
    }
}
