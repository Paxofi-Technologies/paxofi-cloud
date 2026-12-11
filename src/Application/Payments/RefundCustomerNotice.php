<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\RefundStore;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;

/** The account owner hears about an approved refund (PY-26). Best effort: the money and the audit record stand either way. */
final readonly class RefundCustomerNotice
{
    public function __construct(
        private RefundStore $refunds,
        private EmailOutbox $outbox,
        private Logger $logger,
    ) {
    }

    public function tell(RefundOutcome $outcome): void
    {
        try {
            $details = $this->refunds->noticeDetails($outcome->refundId);
            if ($details === null || $details['owner_email'] === null) {
                $this->logger->warning('refunds.notice_no_owner', ['refund' => $outcome->refundId]);

                return;
            }
            $this->outbox->enqueue(new EmailAddress($details['owner_email']), EmailTemplates::REFUND_APPROVED, [
                'name' => $details['owner_name'],
                'invoice' => $details['invoice_number'],
                'credit_note' => $outcome->creditNoteNumber ?? '',
                'amount_minor' => (string) $outcome->amount->minorUnits,
                'currency' => $outcome->amount->currency->value,
                'destination' => $outcome->destination->value,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('refunds.notice_failed', ['refund' => $outcome->refundId, 'error' => $e::class]);
        }
    }
}
