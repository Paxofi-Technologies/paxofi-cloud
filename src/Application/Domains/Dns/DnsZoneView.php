<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

/** A customer's zone as the DNS page shows it: the records we hold for it and where their changes stand. */
final readonly class DnsZoneView
{
    /** @param list<ZoneRecord> $records */
    public function __construct(
        public string $domainId,
        public string $domain,
        public array $records,
        public DnsChangeStatus $status,
        public ?string $unavailable,
        public int $maxRecords,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'domain_id' => $this->domainId,
            'domain' => $this->domain,
            'records' => array_map(static fn (ZoneRecord $r): array => $r->toArray(), $this->records),
            'pending' => $this->status->pending,
            'problem' => $this->status->problem,
            'editable' => $this->unavailable === null,
            'unavailable_reason' => $this->unavailable,
            'max_records' => $this->maxRecords,
        ];
    }
}
