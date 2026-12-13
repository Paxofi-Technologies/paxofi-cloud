<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ProvisioningJobStore;

/**
 * Starts fulfilment of paid orders (THREAT-MODEL-PROVISIONING.md PV-1 to
 * PV-3). The order's 'paid' status is the outbox: an order the starter has
 * not reached yet, or one it was killed in the middle of, is simply still
 * paid and is started on the next loop. A newly held order is alerted to
 * staff after the hold has committed (PV-67).
 */
final readonly class FulfilmentStarter
{
    private const int BATCH = 20;

    public function __construct(
        private ProvisioningJobStore $jobs,
        private Clock $clock,
        private AuditTrail $audit,
        private ?ProvisioningStaffAlerts $alerts = null,
    ) {
    }

    /** @return int orders started or held */
    public function runOnce(): int
    {
        $handled = 0;
        foreach ($this->jobs->paidOrders(self::BATCH) as $order) {
            $result = $this->jobs->start($order['order_id'], $this->clock->now());
            if ($result === ProvisioningJobStore::FRAUD_HOLD) {
                $this->audit->record(AuditEventType::ORDER_FRAUD_HOLD, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $order['account_id'], details: [
                    'order_id' => $order['order_id'],
                ]);
                // Best effort: it never throws and never changes the hold (PV-46, PV-67).
                $this->alerts?->orderHeld($order['order_id']);
            }
            if ($result === ProvisioningJobStore::STARTED || $result === ProvisioningJobStore::FRAUD_HOLD) {
                $handled++;
            }
        }

        return $handled;
    }
}
