<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\Compensation;

/**
 * Automatic refunds of undelivered lines (THREAT-MODEL-PROVISIONING.md
 * PV-33 to PV-38). The refund is written by the refund store's own rules,
 * under the payment-attempt lock, in the same transaction as the one
 * compensation row per order.
 */
interface OrderCompensationStore
{
    /**
     * Finished orders (`failed` or `partially_fulfilled`) with a failed job and no compensation yet, oldest first.
     *
     * @return list<string> order ids
     */
    public function dueForCompensation(int $limit): array;

    /** Returns null when the order is not (or no longer) due. */
    public function compensate(string $orderId, string $refundId, \DateTimeImmutable $now): ?Compensation;
}
