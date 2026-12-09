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
     * Records an outside refund the gateway listed on the payment, or updates its status.
     *
     * @return 'new'|'changed'|'same'
     */
    public function record(ExternalRefundCheck $check, GatewayRefund $refund, \DateTimeImmutable $now): string;

    /** Stores the checks done and the next check; null when there is nothing left to follow. */
    public function reschedule(string $attemptId, int $checksDone, ?\DateTimeImmutable $nextAt): void;

    /** Whether an "unverified" alert may go out now (at most one a day per payment); records it when so. */
    public function claimUnverifiedAlert(string $attemptId, \DateTimeImmutable $now): bool;
}
