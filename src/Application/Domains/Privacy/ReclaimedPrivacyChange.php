<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

/** A running change whose worker lost its lease (PV-118): retried, or sent to staff when no attempt is left. */
final readonly class ReclaimedPrivacyChange
{
    public function __construct(public string $id, public string $accountId, public string $orderId, public bool $needsStaff)
    {
    }
}
