<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\RefundReason;

use PaxofiCloud\Application\Payments\NewRefund;
use PaxofiCloud\Application\Payments\RefundOutcome;
use PaxofiCloud\Application\Payments\RefundRefused;
use PaxofiCloud\Domain\Payments\RefundState;

/**
 * Refunds and credit notes (THREAT-MODEL-PAYMENTS.md PY-22 to PY-25). Every
 * write runs in one transaction with the payment attempt row locked, and
 * works out again what is refundable under that lock (PT-40). Approval
 * issues the credit note and posts the ledger in the same transaction
 * (PY-24); a credit refund completes there, a gateway refund waits in
 * `approved` for the payments worker. A credit return (payments RC-1)
 * has no payment attempt: its payment reference and gateway are null.
 *
 * @phpstan-type RefundRow array{id: string, state: string, destination: string, reason: string, note: ?string, amount_minor: int, currency: string,
 *     needs_approval: bool, payment_reference: ?string, gateway: ?string, invoice_number: ?string, order_id: ?string, order_number: ?string, topup_number: ?string,
 *     requested_by: ?string, requested_by_name: string, automatic: bool, requested_at: string, approved_by_name: ?string, approved_at: ?string,
 *     closed_by_name: ?string, closed_at: ?string, credit_note_number: ?string, failure_reason: ?string, completed_at: ?string, outside: bool, credit_on_hold: bool,
 *     needs_decision: bool, settle_answer: ?string, settle_by: ?string, settle_by_name: ?string, settle_at: ?string, settled_by_name: ?string}
 */
interface RefundStore
{
    /**
     * Records the request; approves it at once when the four-eyes total
     * stays at or below the threshold (PY-23).
     *
     * @throws RefundRefused not_found, not_refundable, exceeds_refundable or credit_not_allowed
     */
    public function request(NewRefund $refund): RefundOutcome;

    /** @throws RefundRefused not_found, not_pending, own_refund, not_refundable or exceeds_refundable */
    public function approve(string $refundId, string $staffId, \DateTimeImmutable $now): RefundOutcome;

    /** @throws RefundRefused not_found or not_pending */
    public function reject(string $refundId, string $staffId, \DateTimeImmutable $now): RefundOutcome;

    /**
     * The requester, or anyone allowed to approve, withdraws a pending refund.
     *
     * @throws RefundRefused not_found, not_pending or not_yours
     */
    public function cancel(string $refundId, string $staffId, bool $mayCancelAny, \DateTimeImmutable $now): RefundOutcome;

    /**
     * PY-31: a failed gateway refund goes back to `approved` for the payments
     * worker, at most three payout tries in all.
     *
     * @throws RefundRefused
     */
    public function retry(string $refundId, \DateTimeImmutable $now): RefundOutcome;

    /**
     * PS-2: a member of staff says, after looking in the gateway dashboard,
     * whether a refund with no answer after its last check was paid. It takes
     * effect when a different member gives the same answer: paid → completed
     * and booked, not paid → `failed` (`staff_not_paid`) and the amount is
     * credit again. A different answer replaces the one before it and waits.
     *
     * @throws RefundRefused not_found, not_settleable or own_answer
     */
    public function settle(string $refundId, bool $paid, string $staffId, \DateTimeImmutable $now): RefundOutcome;

    /**
     * Newest first; only refunds in the given state when one is given.
     *
     * @return list<RefundRow>
     */
    public function list(?RefundState $state, int $limit): array;

    /**
     * For the refund emails: the invoice and order numbers and the account
     * owner's address and name (null address when the owner is not active).
     *
     * @return array{invoice_number: string, order_number: ?string, owner_email: ?string, owner_name: string}|null
     */
    public function noticeDetails(string $refundId): ?array;

    /**
     * Payments ER-11/ER-12: books one completed outside refund (named by its gateway and the gateway's refund
     * ID) as a completed refund of ours, in one transaction: credit note, ledger, attempt, invoice and order as
     * for an approved gateway refund, the refund-paid posting as for a completed one, and the outside row
     * linked so it is booked once. The refund never sits in `approved`, so it is never paid out.
     *
     * @throws RefundRefused not_found, not_recordable, not_refundable or exceeds_refundable
     */
    public function recordExternal(string $refundId, Gateway $gateway, string $gatewayRefundId, RefundReason $reason, ?string $note, string $staffId, \DateTimeImmutable $now): RefundOutcome;
}
