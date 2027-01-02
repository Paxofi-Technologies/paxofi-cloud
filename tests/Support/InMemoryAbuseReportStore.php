<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Abuse\AbuseReport;
use PaxofiCloud\Application\Abuse\AbuseReportStore;
use PaxofiCloud\Domain\Abuse\AbuseState;

final class InMemoryAbuseReportStore implements AbuseReportStore
{
    /** @var array<string, AbuseReport> */
    public array $reports = [];
    /** @var list<string> */
    public array $alerted = [];
    /** @var list<list<string>> */
    public array $asked = [];

    public function add(AbuseReport $report): void
    {
        $this->reports[$report->id] = $report;
    }

    public function find(string $id): ?AbuseReport
    {
        return $this->reports[$id] ?? null;
    }

    public function lock(string $id): ?AbuseReport
    {
        return $this->find($id);
    }

    public function save(AbuseReport $report): void
    {
        $this->reports[$report->id] = $report;
    }

    public function search(AbuseState $state, ?string $search, int $limit, int $offset): array
    {
        $found = array_filter($this->reports, static fn (AbuseReport $r): bool => $r->state === $state && ($search === null || in_array($search, [$r->reference, $r->host], true)));

        return array_slice(array_values($found), $offset, $limit);
    }

    public function counts(\DateTimeImmutable $now): array
    {
        $in = fn (AbuseState $state): int => count(array_filter($this->reports, static fn (AbuseReport $r): bool => $r->state === $state));

        return ['open' => $in(AbuseState::Open), 'taken' => $in(AbuseState::Taken), 'overdue' => count(array_filter($this->reports, static fn (AbuseReport $r): bool => $r->overdue($now)))];
    }

    public function ours(array $names): array
    {
        $this->asked[] = $names;

        return [];
    }

    public function staffNames(array $ids): array
    {
        return array_combine($ids, array_map(static fn (string $id): string => 'Member ' . $id[0], $ids));
    }

    public function markMissed(\DateTimeImmutable $now): int
    {
        $missed = array_keys(array_filter($this->reports, fn (AbuseReport $r): bool => $r->overdue($now) && !in_array($r->id, $this->alerted, true)));
        array_push($this->alerted, ...$missed);

        return count($missed);
    }

    public function deleteClosedBefore(\DateTimeImmutable $cutoff, int $limit): int
    {
        $old = array_slice(array_keys(array_filter($this->reports, static fn (AbuseReport $r): bool => $r->closedAt !== null && $r->closedAt < $cutoff)), 0, $limit);
        $this->reports = array_diff_key($this->reports, array_flip($old));

        return count($old);
    }
}
