<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * The authoritative DNS servers that answer for customer zones (ADR-003
 * rule 5). Called only by the provider worker, never by the web app
 * (domain management threat model DM-1). Every call is safe to repeat:
 * creating a zone that exists, or setting a record set to what it already
 * holds, succeeds and changes nothing. Outcomes carry fixed codes only.
 */
interface DnsZones
{
    /** A short fixed name for logs and job keys, for example "powerdns" or "simulated". */
    public function provider(): string;

    /** True for the staging simulator, which serves simulated domains only. */
    public function simulated(): bool;

    /** Creates the zone with its SOA and our name servers, or does nothing when it exists. */
    public function createZone(string $zone): JobOutcome;

    /**
     * Sets one record set (one name and type) to exactly these records, sent
     * as structured data (DM-14). An empty list removes the record set.
     *
     * @param list<DnsRecord> $records all with this name, type and one TTL
     */
    public function replaceRecordSet(string $zone, string $name, RecordType $type, array $records): JobOutcome;

    /** Removes the zone, or does nothing when it is already gone. */
    public function deleteZone(string $zone): JobOutcome;
}
