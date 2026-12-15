<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Domain\Dns\DnsRecord;

/** One stored record of a customer's zone. */
final readonly class ZoneRecord
{
    public function __construct(public string $id, public DnsRecord $record)
    {
    }

    /** @return array<string, string|int> */
    public function toArray(): array
    {
        return ['id' => $this->id] + $this->record->fields();
    }
}
