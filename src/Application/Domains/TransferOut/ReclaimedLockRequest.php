<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

/** A running request whose worker lost its lease (PV-277): retried, or sent to staff when no attempt is left. */
final readonly class ReclaimedLockRequest
{
    public function __construct(public string $id, public string $accountId, public string $orderId, public bool $needsStaff)
    {
    }
}
