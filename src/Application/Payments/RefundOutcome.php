<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\RefundDestination;
use PaxofiCloud\Domain\Payments\RefundReason;
use PaxofiCloud\Domain\Payments\RefundState;

/** What a refund request or decision left behind, for the audit log, the emails and the response (PY-26). */
final readonly class RefundOutcome
{
    public function __construct(
        public string $refundId,
        public string $accountId,
        public RefundState $state,
        public bool $needsApproval,
        public Money $amount,
        public RefundDestination $destination,
        public RefundReason $reason,
        /** Null for an automatic refund of undelivered lines (AC-1). */
        public ?string $requestedBy,
        public ?string $creditNoteId = null,
        public ?string $creditNoteNumber = null,
        public bool $invoiceFullyCredited = false,
        public bool $orderCancelled = false,
    ) {
    }
}
