<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Cleanup;

use PaxofiCloud\Domain\Dns\DnsRecord;

/** Departed domains and flagged records for the dangling-DNS work (PV-348 to PV-354). */
interface ZoneCleanupStore
{
    /** Records domains that have newly left us (a completed transfer out, or past redemption); returns how many. */
    public function recordDepartures(\DateTimeImmutable $now): int;

    /**
     * Departures not yet finished and not checked since $checkedBefore, least recently checked first.
     *
     * @return list<DepartedZone>
     */
    public function due(\DateTimeImmutable $now, \DateTimeImmutable $checkedBefore, int $limit): array;

    /**
     * Every other domain we have held under this name (PV-400): for a new registration ($domainId null) all of them,
     * otherwise those with a departure not yet finished. nameInUse says whether $domainId has put records on our DNS servers.
     *
     * @return list<DepartedZone>
     */
    public function earlierHolders(string $name, bool $simulated, ?string $domainId, \DateTimeImmutable $now): array;

    /** Notes a check that left the zone in place, with a fixed code. */
    public function checked(string $domainId, \DateTimeImmutable $now, string $code): void;

    /** Ends the work on a departure: not_registered, released, deadline or in_use. */
    public function finish(string $domainId, \DateTimeImmutable $now, string $outcome): void;

    /**
     * Records of live domains whose content names a PaxofiCloud host, at most $limit.
     *
     * @return list<array{id: string, domain_id: string, account_id: string, record: DnsRecord}>
     */
    public function recordsNamingUs(int $limit): array;

    /**
     * Makes the flags exactly this set; returns the record ids newly flagged.
     *
     * @param array<string, array{domain_id: string, account_id: string}> $flags by record id
     * @return list<string>
     */
    public function replaceFlags(array $flags, \DateTimeImmutable $now): array;
}
