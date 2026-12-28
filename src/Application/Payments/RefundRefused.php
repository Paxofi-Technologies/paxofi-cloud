<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

/** A refund request or decision was refused; the reason is a fixed code (THREAT-MODEL-PAYMENTS.md PY-22, PY-23). */
final class RefundRefused extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'throttled';
    /** No such payment or refund. */
    public const string NOT_FOUND = 'not_found';
    /** The payment did not succeed, or is fully refunded (PT-43). */
    public const string NOT_REFUNDABLE = 'not_refundable';
    /** More than is still refundable on the payment (PT-40). */
    public const string EXCEEDS_REFUNDABLE = 'exceeds_refundable';
    /** The payment went to account credit, so a credit refund would change nothing. */
    public const string CREDIT_NOT_ALLOWED = 'credit_not_allowed';
    /** Payments AR-4: a refund of credited money may not take more than the account's available credit. */
    public const string EXCEEDS_CREDIT = 'exceeds_credit';
    /** Payments TF-11: staff have put the account's credit on hold. */
    public const string CREDIT_ON_HOLD = 'credit_on_hold';
    /** The refund is no longer waiting for a decision. */
    public const string NOT_PENDING = 'not_pending';
    /** The requester may not approve their own refund (PT-41). */
    public const string OWN_REFUND = 'own_refund';
    /** Only the requester or an approver may cancel a pending refund. */
    public const string NOT_YOURS = 'not_yours';
    /** Only a failed gateway refund can be sent again (PY-31). */
    public const string NOT_RETRYABLE = 'not_retryable';
    /** A refund is sent to the gateway at most three times (PY-31). */
    public const string TRIES_EXHAUSTED = 'tries_exhausted';
    /** ER-11: the outside refund is not completed at the gateway, or is already recorded. */
    public const string NOT_RECORDABLE = 'not_recordable';

    /** PS-2: only a refund whose checks have ended without an answer is decided by staff. */
    public const string NOT_SETTLEABLE = 'not_settleable';
    /** PS-2: this member already gave this answer; a different member must confirm it. */
    public const string OWN_ANSWER = 'own_answer';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Refund refused: ' . $reason);
    }
}
