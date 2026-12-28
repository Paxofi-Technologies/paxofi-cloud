<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\ExternalRefundCheck;
use PaxofiCloud\Application\Payments\GatewayRefund;

/** Refunds made outside PaxofiCloud (payments §13, ER-1 to ER-5). */
interface ExternalRefundStore
{
    /** @return list<ExternalRefundCheck> payments whose check is due, oldest first */
    public function dueChecks(\DateTimeImmutable $now, int $limit): array;

    /**
     * Our own refunds on the payment, to tell them apart from outside ones.
     *
     * @return list<array{id: string, state: string, amount_minor: int, gateway_refund_id: ?string}>
     */
    public function ourRefunds(string $attemptId): array;

    /**
     * PS-2: the gateway lists one of our `failed` refunds as completed. It goes back to `submitted`, due
     * now, with that gateway refund ID: held back again, then booked by the normal check. False when it
     * is not a failed refund that was once sent.
     */
    public function reopenOurs(string $refundId, string $gatewayRefundId, \DateTimeImmutable $now): bool;

    /**
     * Records an outside refund the gateway listed on the payment, or updates its status.
     *
     * @return 'new'|'changed'|'same'
     */
    public function record(ExternalRefundCheck $check, GatewayRefund $refund, \DateTimeImmutable $now): string;

    /**
     * Stores the checks done, the next check (null when there is nothing left
     * to follow) and the outcome of the check just done (ER-8).
     *
     * @param 'none'|'found'|'unverifiable'|'failed'|'no_transaction' $result
     * @param ?string $error a short reason code ([a-z0-9_]{1,32}) when the check failed
     */
    public function reschedule(string $attemptId, int $checksDone, ?\DateTimeImmutable $nextAt, string $result, ?string $error, \DateTimeImmutable $checkedAt): void;

    /**
     * ER-7: makes the payment's outside-refund check due now, inserting it
     * when missing. Only a payment with a gateway transaction ID that is
     * succeeded, partially refunded or refunded qualifies.
     *
     * @return array{outcome: 'queued'|'not_found'|'not_eligible', attempt_id: ?string, account_id: ?string}
     */
    public function requestCheck(string $reference, \DateTimeImmutable $now): array;

    /** Whether an "unverified" alert may go out now (at most one a day per payment); records it when so. */
    public function claimUnverifiedAlert(string $attemptId, \DateTimeImmutable $now): bool;
}
