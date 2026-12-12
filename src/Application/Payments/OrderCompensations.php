<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\OrderCompensationStore;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Domain\Payments\RefundState;

/**
 * Automatic refund of lines that could not be delivered
 * (THREAT-MODEL-PROVISIONING.md PV-33 to PV-40). Runs in the payments
 * worker: each pass takes at most a few finished orders, lets the store
 * write the refund under the refund rules, then records and tells people.
 * Money only leaves through the existing payout steps (PY-27).
 */
final readonly class OrderCompensations
{
    public const int BATCH = 5;
    /** PV-39: the actor recorded for refunds nobody on the staff asked for. */
    public const string ACTOR = 'system';

    public function __construct(
        private OrderCompensationStore $store,
        private AuditTrail $audit,
        private Clock $clock,
        private Logger $logger,
        private RefundStaffNotices $staffNotices,
        private RefundCustomerNotice $customerNotice,
        private ?ProvisioningStaffAlerts $alerts = null,
    ) {
    }

    /** @return int orders compensated or sent to staff in this pass */
    public function runOnce(): int
    {
        $done = 0;
        foreach ($this->store->dueForCompensation(self::BATCH) as $orderId) {
            try {
                $result = $this->store->compensate($orderId, bin2hex(random_bytes(16)), $this->clock->now());
            } catch (\Throwable $e) {
                // Nothing was written: the whole transaction rolled back. The order is due again next pass.
                $this->logger->error('compensation.failed', ['order' => $orderId, 'error' => $e::class]);
                continue;
            }
            if ($result === null || !$result->created) {
                continue;
            }
            $this->record($result);
            ++$done;
        }

        return $done;
    }

    private function record(Compensation $result): void
    {
        $client = ClientContext::ip('0.0.0.0');
        $refund = $result->refund;
        $details = ['actor' => self::ACTOR, 'order' => $result->orderId, 'outcome' => $result->outcome->value];
        if ($result->code !== null) {
            $details['code'] = $result->code;
        }
        if ($refund !== null) {
            $details['refund'] = $refund->refundId;
            $details['amount_minor'] = $refund->amount->minorUnits;
            $details['currency'] = strtolower($refund->amount->currency->value);
        }
        $this->audit->record(AuditEventType::PROVISIONING_COMPENSATED, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: $details);
        if ($result->outcome === CompensationOutcome::NeedsStaff) {
            $this->logger->warning('compensation.needs_staff', ['order' => $result->orderId, 'code' => $result->code]);
            // Provisioning PV-41 (b): after the compensation committed; never throws (PV-46).
            $this->alerts?->compensationNeedsStaff($result->orderId, $result->code ?? 'needs_staff');
        }
        if ($refund === null) {
            return;
        }

        $this->recordRefund(AuditEventType::REFUND_REQUESTED, $client, $refund);
        if ($refund->state !== RefundState::PendingApproval) {
            $this->recordRefund(AuditEventType::REFUND_APPROVED, $client, $refund);
            if ($refund->creditNoteNumber !== null) {
                $this->audit->record(AuditEventType::CREDIT_NOTE_ISSUED, AuditEvent::SUCCESS, $client, accountId: $refund->accountId, details: [
                    'actor' => self::ACTOR,
                    'refund' => $refund->refundId,
                    'credit_note' => strtolower($refund->creditNoteNumber),
                    'invoice_fully_credited' => $refund->invoiceFullyCredited,
                    'order_cancelled' => $refund->orderCancelled,
                ]);
            }
            $this->customerNotice->tell($refund);
        }
        $this->staffNotices->tell($refund, $refund->needsApproval ? 'awaiting_approval' : 'requested', null);
    }

    private function recordRefund(string $type, ClientContext $client, RefundOutcome $refund): void
    {
        $this->audit->record($type, AuditEvent::SUCCESS, $client, accountId: $refund->accountId, details: [
            'actor' => self::ACTOR,
            'refund' => $refund->refundId,
            'state' => $refund->state->value,
            'amount_minor' => $refund->amount->minorUnits,
            'currency' => strtolower($refund->amount->currency->value),
            'destination' => $refund->destination->value,
            'reason' => $refund->reason->value,
            'needs_approval' => $refund->needsApproval,
        ]);
    }
}
