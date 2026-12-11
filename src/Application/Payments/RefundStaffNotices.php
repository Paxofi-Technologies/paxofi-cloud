<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\RefundStore;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/**
 * Billing and the staff managers hear about every refund request, decision
 * and payout failure (THREAT-MODEL-PAYMENTS.md PY-26, PY-29, PY-31). Best
 * effort: the money and the audit record stand either way. Never the
 * internal note.
 */
final readonly class RefundStaffNotices
{
    public function __construct(
        private RefundStore $refunds,
        private StaffDirectory $staff,
        private EmailOutbox $outbox,
        private Logger $logger,
    ) {
    }

    /** @param string|null $actorId null when the payments worker acted */
    public function tell(RefundOutcome $outcome, string $event, ?string $actorId): void
    {
        try {
            $details = $this->refunds->noticeDetails($outcome->refundId);
            if ($details === null) {
                return;
            }
            $roles = array_values(array_filter(
                StaffRole::cases(),
                static fn (StaffRole $r): bool => $r === StaffRole::Billing || in_array(Permission::StaffManage, $r->permissions(), true),
            ));
            $members = $this->staff->activeHoldersOf($roles);
            $actorName = '';
            foreach ($members as $member) {
                if ($actorId !== null && $member['id'] === $actorId) {
                    $actorName = $member['full_name'];
                }
            }
            foreach ($members as $member) {
                $this->outbox->enqueue(new EmailAddress($member['email']), EmailTemplates::BILLING_REFUND, [
                    'name' => $member['full_name'],
                    'event' => $event,
                    'invoice' => $details['invoice_number'],
                    'amount_minor' => (string) $outcome->amount->minorUnits,
                    'currency' => $outcome->amount->currency->value,
                    'destination' => $outcome->destination->value,
                    'reason' => $outcome->reason->value,
                    'actor_name' => $actorName,
                    // PV-39: no staff member asked for an automatic refund of undelivered lines.
                    'automatic' => $actorId === null && $outcome->requestedBy === null ? '1' : '0',
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('refunds.notice_failed', ['refund' => $outcome->refundId, 'event' => $event, 'error' => $e::class]);
        }
    }
}
