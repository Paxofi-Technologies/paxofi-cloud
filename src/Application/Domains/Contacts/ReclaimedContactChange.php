<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

/** A running change whose worker lost its lease (PV-325): retried, or sent to staff when no attempt is left. */
final readonly class ReclaimedContactChange
{
    public function __construct(public string $id, public string $accountId, public string $orderId, public bool $needsStaff)
    {
    }
}
