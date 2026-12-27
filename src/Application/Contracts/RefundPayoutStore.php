<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\RefundOutcome;
use PaxofiCloud\Application\Payments\RefundPayout;

/**
 * The payments worker's side of gateway refunds (THREAT-MODEL-PAYMENTS.md
 * PY-27 to PY-29). Every change is conditional on the refund's current
 * state, so two workers, or a worker and a webhook, cannot both act.
 */
interface RefundPayoutStore
{
    /** @return list<string> approved gateway refunds, oldest approval first */
    public function dueForSubmission(int $limit): array;

    /**
     * PY-27: commits `approved` → `submitted` before the gateway is called.
     * Null when the refund is no longer approved (another worker took it).
     * A payment with no verified gateway transaction is failed here instead
     * (`no_transaction`), and null is returned.
     */
    public function claim(string $refundId, \DateTimeImmutable $now, \DateTimeImmutable $firstCheckAt): ?RefundPayout;

    /** Stores the gateway's refund ID once; a second, different ID is ignored. */
    public function recordGatewayId(string $refundId, string $gatewayRefundId): void;

    /** @return list<RefundPayout> submitted refunds whose next check is due */
    public function dueForCheck(\DateTimeImmutable $now, int $limit): array;

    /** Null when another check was counted first, or the refund is no longer submitted. */
    public function reschedule(string $refundId, int $checksDone, \DateTimeImmutable $nextCheckAt): ?RefundOutcome;

    /**
     * PS-2: no more scheduled checks; the refund stays `submitted` and waits for two members of staff.
     * The outcome only the first time, so Billing is told once (a webhook can still bring a check).
     */
    public function endChecks(string $refundId, \DateTimeImmutable $now): ?RefundOutcome;

    /** PY-29: `submitted` → `completed`, the `refund:<id>` ledger entry and the attempt state, in one transaction. Null when it was no longer submitted. */
    public function complete(string $refundId, \DateTimeImmutable $now): ?RefundOutcome;

    /** PY-29: `approved` or `submitted` → `failed` with a reason code; nothing is posted. Null when it was in neither state. */
    public function fail(string $refundId, string $reason, \DateTimeImmutable $now): ?RefundOutcome;
}
