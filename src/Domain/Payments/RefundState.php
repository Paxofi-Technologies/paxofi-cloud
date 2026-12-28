<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Payments;

use PaxofiCloud\Domain\Orders\InvalidTransition;

/**
 * The refund state machine (THREAT-MODEL-PAYMENTS.md PY-22 to PY-31).
 * `approved` is a gateway refund waiting for the payments worker; a credit
 * refund goes straight to `completed` when it is approved. A `failed`
 * payout can be sent again by staff (PY-31), back to `approved`.
 */
enum RefundState: string
{
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Submitted = 'submitted';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Failed = 'failed';

    /** @return list<self> */
    public function next(): array
    {
        return match ($this) {
            self::PendingApproval => [self::Approved, self::Completed, self::Rejected, self::Cancelled],
            self::Approved => [self::Submitted, self::Completed, self::Failed],
            self::Submitted => [self::Completed, self::Failed],
            // Submitted again when the gateway says a failed refund was paid after all (payments PS-2).
            self::Failed => [self::Approved, self::Submitted],
            self::Completed, self::Rejected, self::Cancelled => [],
        };
    }

    /** @throws InvalidTransition */
    public function to(self $next): self
    {
        if (!in_array($next, $this->next(), true)) {
            throw new InvalidTransition('refund', $this->value, $next->value);
        }

        return $next;
    }

    /**
     * Counts against what is still refundable on its payment (PY-22) and
     * towards the four-eyes total (PY-23). A failed payout still counts: its
     * value has already moved to the customer's credit (PY-29).
     */
    public function isLive(): bool
    {
        return !in_array($this, [self::Rejected, self::Cancelled], true);
    }
}
