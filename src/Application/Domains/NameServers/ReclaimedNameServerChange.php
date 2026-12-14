<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\NameServers;

/** A running change whose worker lost its lease (PV-170): retried, or sent to staff when no attempt is left. */
final readonly class ReclaimedNameServerChange
{
    public function __construct(public string $id, public string $accountId, public string $orderId, public bool $needsStaff)
    {
    }
}
