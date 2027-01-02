<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Abuse;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Abuse\AbuseReport;
use PaxofiCloud\Application\Abuse\AbuseReportStore;
use PaxofiCloud\Domain\Abuse\AbuseKind;
use PaxofiCloud\Domain\Abuse\AbuseResult;
use PaxofiCloud\Domain\Abuse\AbuseState;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Abuse reports on MySQL (THREAT-MODEL-ABUSE-REPORTS.md). */
final readonly class MysqlAbuseReportStore implements AbuseReportStore
{
    private const string SELECT = 'SELECT id, reference, kind, address, host, details, reporter_name, reporter_email, entered_by, state, created_at, due_at, taken_by, taken_at, closed_by, closed_at, result, note FROM abuse_reports ';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function add(AbuseReport $report): void
    {
        $this->connection->execute(
            'INSERT INTO abuse_reports (id, reference, kind, address, host, details, reporter_name, reporter_email, entered_by, state, created_at, due_at)
             VALUES (:id, :reference, :kind, :address, :host, :details, :name, :email, :entered_by, :state, :created_at, :due_at)',
            [
                'id' => $report->id, 'reference' => $report->reference, 'kind' => $report->kind->value, 'address' => $report->address, 'host' => $report->host, 'details' => $report->details,
                'name' => $report->reporterName, 'email' => $report->reporterEmail, 'entered_by' => $report->enteredBy, 'state' => $report->state->value,
                'created_at' => self::utc($report->createdAt), 'due_at' => self::utc($report->dueAt),
            ],
        );
    }

    public function find(string $id): ?AbuseReport
    {
        return self::first($this->repository->fetchAll(self::SELECT . 'WHERE id = :id', ['id' => $id]));
    }

    public function lock(string $id): ?AbuseReport
    {
        return self::first($this->repository->fetchAll(self::SELECT . 'WHERE id = :id FOR UPDATE', ['id' => $id]));
    }

    public function save(AbuseReport $report): void
    {
        $this->connection->execute(
            'UPDATE abuse_reports SET state = :state, taken_by = :taken_by, taken_at = :taken_at, closed_by = :closed_by, closed_at = :closed_at, result = :result, note = :note WHERE id = :id',
            [
                'state' => $report->state->value, 'taken_by' => $report->takenBy, 'taken_at' => $report->takenAt === null ? null : self::utc($report->takenAt), 'closed_by' => $report->closedBy,
                'closed_at' => $report->closedAt === null ? null : self::utc($report->closedAt), 'result' => $report->result?->value, 'note' => $report->note, 'id' => $report->id,
            ],
        );
    }

    public function search(AbuseState $state, ?string $search, int $limit, int $offset): array
    {
        // Both columns that are searched are ASCII.
        $ascii = $search === null || preg_match('/^[\x21-\x7E]+$/D', $search) === 1 ? $search : '-';
        $rows = $this->repository->fetchAll(
            self::SELECT . "WHERE state = :state AND (:any IS NULL OR reference = :reference OR host = :host)
             ORDER BY IF(state = 'open', due_at, NULL), created_at DESC, id LIMIT " . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset),
            ['state' => $state->value, 'any' => $ascii, 'reference' => $ascii === null ? null : strtoupper($ascii), 'host' => $ascii === null ? null : strtolower($ascii)],
        );

        return array_map(self::report(...), $rows);
    }

    public function counts(\DateTimeImmutable $now): array
    {
        $row = $this->repository->fetchAll(
            "SELECT COUNT(IF(state = 'open', 1, NULL)) AS open, COUNT(IF(state = 'taken', 1, NULL)) AS taken, COUNT(IF(state = 'open' AND due_at <= :now, 1, NULL)) AS overdue FROM abuse_reports WHERE state IN ('open', 'taken')",
            ['now' => self::utc($now)],
        )[0];

        return ['open' => Row::int($row, 'open'), 'taken' => Row::int($row, 'taken'), 'overdue' => Row::int($row, 'overdue')];
    }

    public function ours(array $names): array
    {
        if ($names === []) {
            return [];
        }
        $in = [];
        foreach ($names as $i => $name) {
            foreach (['d', 'h', 'o'] as $part) {
                $in[$part . $i] = $name;
            }
        }
        $list = static fn (string $part): string => implode(', ', array_map(static fn (int $i): string => ':' . $part . $i, array_keys($names)));
        $rows = $this->repository->fetchAll(
            "SELECT 'domain' AS type, name, order_id FROM domains WHERE name IN ({$list('d')})
             UNION SELECT 'hosting', live_domain, order_id FROM hosting_services WHERE live_domain IN ({$list('h')})
             UNION SELECT 'outside_dns', active_name, NULL FROM outside_domains WHERE active_name IN ({$list('o')})
             ORDER BY type, name, order_id LIMIT 20",
            $in,
        );
        $ours = [];
        foreach ($rows as $row) {
            $type = Row::string($row, 'type');
            $ours[] = ['type' => $type === 'domain' || $type === 'hosting' ? $type : 'outside_dns', 'name' => Row::string($row, 'name'), 'order_id' => self::text($row, 'order_id')];
        }

        return $ours;
    }

    public function staffNames(array $ids): array
    {
        $names = [];
        foreach (array_unique($ids) as $id) {
            foreach ($this->repository->fetchAll('SELECT full_name FROM staff_members WHERE id = :id', ['id' => $id]) as $row) {
                $names[$id] = Row::string($row, 'full_name');
            }
        }

        return $names;
    }

    public function markMissed(\DateTimeImmutable $now): int
    {
        return $this->connection->execute("UPDATE abuse_reports SET alerted_at = :now WHERE state = 'open' AND due_at <= :due AND alerted_at IS NULL", ['now' => self::utc($now), 'due' => self::utc($now)]);
    }

    public function deleteClosedBefore(\DateTimeImmutable $cutoff, int $limit): int
    {
        return $this->connection->execute('DELETE FROM abuse_reports WHERE closed_at < :cutoff ORDER BY closed_at LIMIT ' . max(1, min(500, $limit)), ['cutoff' => self::utc($cutoff)]);
    }

    /** @param list<array<string, mixed>> $rows */
    private static function first(array $rows): ?AbuseReport
    {
        return $rows === [] ? null : self::report($rows[0]);
    }

    /** @param array<string, mixed> $row */
    private static function report(array $row): AbuseReport
    {
        $result = self::text($row, 'result');

        return new AbuseReport(
            Row::string($row, 'id'),
            Row::string($row, 'reference'),
            AbuseKind::from(Row::string($row, 'kind')),
            Row::string($row, 'address'),
            self::text($row, 'host'),
            Row::string($row, 'details'),
            Row::string($row, 'reporter_name'),
            Row::string($row, 'reporter_email'),
            self::text($row, 'entered_by'),
            AbuseState::from(Row::string($row, 'state')),
            self::time(Row::string($row, 'created_at')),
            self::time(Row::string($row, 'due_at')),
            self::text($row, 'taken_by'),
            self::maybe($row, 'taken_at'),
            self::text($row, 'closed_by'),
            self::maybe($row, 'closed_at'),
            $result === null ? null : AbuseResult::from($result),
            self::text($row, 'note'),
        );
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $column): ?string
    {
        return ($row[$column] ?? null) === null ? null : Row::string($row, $column);
    }

    /** @param array<string, mixed> $row */
    private static function maybe(array $row, string $column): ?\DateTimeImmutable
    {
        $value = self::text($row, $column);

        return $value === null ? null : self::time($value);
    }

    private static function time(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
