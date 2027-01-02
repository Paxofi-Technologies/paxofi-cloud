<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Abuse;

use PaxofiCloud\Domain\Abuse\AbuseState;

/** Abuse reports in our database (THREAT-MODEL-ABUSE-REPORTS.md). */
interface AbuseReportStore
{
    public function add(AbuseReport $report): void;

    public function find(string $id): ?AbuseReport;

    /** Locks the row until the transaction ends. */
    public function lock(string $id): ?AbuseReport;

    /** Writes the state columns only (AB-14). */
    public function save(AbuseReport $report): void;

    /**
     * Open ones by the target that comes first; others latest first.
     *
     * @param string|null $search a whole reference, or a whole name such as shop.example.com
     * @return list<AbuseReport>
     */
    public function search(AbuseState $state, ?string $search, int $limit, int $offset): array;

    /** @return array{open: int, taken: int, overdue: int} */
    public function counts(\DateTimeImmutable $now): array;

    /**
     * What we hold under one of these names now (AB-9).
     *
     * @param list<string> $names
     * @return list<array{type: 'domain'|'hosting'|'outside_dns', name: string, order_id: ?string}>
     */
    public function ours(array $names): array;

    /**
     * @param list<string> $ids
     * @return array<string, string> names of staff by ID
     */
    public function staffNames(array $ids): array;

    /** Marks the open reports past their target that nobody was told about; how many. */
    public function markMissed(\DateTimeImmutable $now): int;

    /** Deletes reports closed before `$cutoff`; how many. */
    public function deleteClosedBefore(\DateTimeImmutable $cutoff, int $limit): int;
}
