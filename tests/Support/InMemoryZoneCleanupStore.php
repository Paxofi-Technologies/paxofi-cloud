<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Dns\Cleanup\DepartedZone;
use PaxofiCloud\Application\Domains\Dns\Cleanup\ZoneCleanupStore;
use PaxofiCloud\Domain\Dns\DnsRecord;

/** Departures and flags in memory, for the dangling-DNS tests (PV-348 to PV-354). */
final class InMemoryZoneCleanupStore implements ZoneCleanupStore
{
    /** @var array<string, DepartedZone> departures found by the next recordDepartures() */
    public array $pending = [];
    /** @var array<string, array{zone: DepartedZone, checked_at: ?\DateTimeImmutable, code: ?string, outcome: ?string}> */
    public array $departures = [];
    /** @var list<array{id: string, domain_id: string, account_id: string, record: DnsRecord}> */
    public array $records = [];
    /** @var array<string, array{domain_id: string, account_id: string}> */
    public array $flags = [];

    public function depart(DepartedZone $zone): void
    {
        $this->pending[$zone->domainId] = $zone;
    }

    public function recordDepartures(\DateTimeImmutable $now): int
    {
        $count = 0;
        foreach ($this->pending as $id => $zone) {
            if (!isset($this->departures[$id])) {
                $this->departures[$id] = ['zone' => $zone, 'checked_at' => null, 'code' => null, 'outcome' => null];
                $count++;
            }
        }
        $this->pending = [];

        return $count;
    }

    public function due(\DateTimeImmutable $now, \DateTimeImmutable $checkedBefore, int $limit): array
    {
        $due = [];
        foreach ($this->departures as $row) {
            if ($row['outcome'] === null && ($row['checked_at'] === null || $row['checked_at'] < $checkedBefore)) {
                $due[] = $row['zone'];
            }
        }

        return array_slice($due, 0, $limit);
    }

    public function earlierHolders(string $name, bool $simulated, ?string $domainId, \DateTimeImmutable $now): array
    {
        $found = [];
        foreach ($this->departures as $id => $row) {
            $zone = $row['zone'];
            if ($zone->name === $name && $zone->simulated === $simulated && (string) $id !== $domainId && ($domainId === null || $row['outcome'] === null)) {
                $found[] = $zone;
            }
        }

        return $found;
    }

    public function checked(string $domainId, \DateTimeImmutable $now, string $code): void
    {
        $row = $this->departures[$domainId];
        $row['checked_at'] = $now;
        $row['code'] = $code;
        $this->departures[$domainId] = $row;
    }

    public function finish(string $domainId, \DateTimeImmutable $now, string $outcome): void
    {
        $row = $this->departures[$domainId];
        $row['checked_at'] = $now;
        $row['outcome'] = $outcome;
        $this->departures[$domainId] = $row;
    }

    public function recordsNamingUs(int $limit): array
    {
        return array_slice($this->records, 0, $limit);
    }

    public function replaceFlags(array $flags, \DateTimeImmutable $now): array
    {
        $added = array_map('strval', array_keys(array_diff_key($flags, $this->flags)));
        $this->flags = $flags;

        return $added;
    }
}
