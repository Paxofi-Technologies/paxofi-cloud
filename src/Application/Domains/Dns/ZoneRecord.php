<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Domain\Dns\DnsRecord;

/** One stored record of a customer's zone. */
final readonly class ZoneRecord
{
    /**
     * @param bool $flagged PV-352: it sends traffic to a PaxofiCloud host name that is not one of our services
     * @param ?\DateTimeImmutable $updatedAt when the customer last changed it; shown to staff only (PV-361)
     */
    public function __construct(public string $id, public DnsRecord $record, public bool $flagged = false, public ?\DateTimeImmutable $updatedAt = null)
    {
    }

    /** @return array<string, string|int|bool> */
    public function toArray(): array
    {
        return ['id' => $this->id] + $this->record->fields() + ['flagged' => $this->flagged];
    }
}
