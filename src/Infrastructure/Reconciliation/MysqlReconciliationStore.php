<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Reconciliation;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Reconciliation\Comparison;
use PaxofiCloud\Application\Reconciliation\ReconciliationStore;
use PaxofiCloud\Domain\Reconciliation\Area;
use PaxofiCloud\Domain\Reconciliation\DifferenceKind;
use PaxofiCloud\Domain\Reconciliation\DifferenceState;
use PaxofiCloud\Domain\Reconciliation\Source;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Migration 0100 (THREAT-MODEL-RECONCILIATION.md RC-8, RC-9, RC-12). */
final readonly class MysqlReconciliationStore implements ReconciliationStore
{
    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function sources(): array
    {
        return array_map(static fn (array $row): array => [
            'source' => Row::string($row, 'source'),
            'area' => Row::string($row, 'area'),
            'label' => Row::string($row, 'label'),
            'requested_at' => self::time($row, 'requested_at'),
            'tried_at' => self::time($row, 'tried_at'),
            'completed_at' => self::time($row, 'completed_at'),
            'code' => ($row['code'] ?? null) === null ? null : Row::string($row, 'code'),
            'compared' => Row::int($row, 'compared'),
            'cut_off' => Row::int($row, 'cut_off') === 1,
        ], $this->repository->fetchAll("SELECT * FROM reconciliation_sources ORDER BY FIELD(area, 'payments', 'domains', 'hosting'), label, source"));
    }

    public function setSources(Area $area, array $sources): void
    {
        $have = [];
        foreach ($this->repository->fetchAll('SELECT source, label FROM reconciliation_sources WHERE area = :area', ['area' => $area->value]) as $row) {
            $have[Row::string($row, 'source')] = Row::string($row, 'label');
        }
        foreach ($sources as $source) {
            if (($have[$source->id] ?? null) !== $source->label) {
                $this->connection->execute(
                    'INSERT INTO reconciliation_sources (source, area, label) VALUES (:source, :area, :label) AS new ON DUPLICATE KEY UPDATE label = new.label',
                    ['source' => $source->id, 'area' => $area->value, 'label' => $source->label],
                );
            }
            unset($have[$source->id]);
        }
        foreach (array_keys($have) as $gone) {
            $this->connection->execute('DELETE FROM reconciliation_sources WHERE source = :source', ['source' => $gone]);
        }
    }

    public function request(\DateTimeImmutable $now): void
    {
        $this->connection->execute('UPDATE reconciliation_sources SET requested_at = :at', ['at' => self::utc($now)]);
    }

    public function failed(Source $source, string $code, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            'UPDATE reconciliation_sources SET requested_at = NULL, tried_at = :at, code = :code WHERE source = :source',
            ['at' => self::utc($now), 'code' => $code, 'source' => $source->id],
        );
    }

    public function completed(Source $source, Comparison $comparison, \DateTimeImmutable $startedAt, \DateTimeImmutable $now): void
    {
        $at = self::utc($now);
        $this->transactions->transaction(function () use ($source, $comparison, $startedAt, $at): null {
            $known = [];
            foreach ($this->repository->fetchAll('SELECT id, kind, subject, ours, theirs, state, changed_by FROM reconciliation_differences WHERE source = :source FOR UPDATE', ['source' => $source->id]) as $row) {
                $known[Row::string($row, 'kind') . '|' . Row::string($row, 'subject')] = $row;
            }
            foreach ($comparison->differences as $found) {
                $row = $known[$found->kind->value . '|' . $found->subject] ?? null;
                $values = ['label' => $source->label, 'ours' => $found->ours, 'theirs' => $found->theirs, 'critical' => $found->critical ? 1 : 0, 'at' => $at];
                if ($row === null) {
                    $this->connection->execute(
                        "INSERT INTO reconciliation_differences (id, source, area, label, kind, subject, ours, theirs, critical, state, first_seen_at, last_seen_at, state_changed_at)
                         VALUES (:id, :source, :area, :label, :kind, :subject, :ours, :theirs, :critical, 'open', :at, :at2, :at3) AS new
                         ON DUPLICATE KEY UPDATE last_seen_at = new.last_seen_at",
                        $values + ['id' => bin2hex(random_bytes(16)), 'source' => $source->id, 'area' => $source->area->value, 'kind' => $found->kind->value, 'subject' => $found->subject, 'at2' => $at, 'at3' => $at],
                    );
                    continue;
                }
                $again = $row['state'] === DifferenceState::Solved->value
                    && (($row['changed_by'] ?? null) === null || $row['ours'] !== $found->ours || $row['theirs'] !== $found->theirs);
                $values['id'] = Row::string($row, 'id');
                $this->connection->execute(
                    $again
                        ? "UPDATE reconciliation_differences SET label = :label, ours = :ours, theirs = :theirs, critical = :critical, last_seen_at = :at,
                               state = 'open', changed_by = NULL, told_at = NULL, first_seen_at = :at2, state_changed_at = :at3 WHERE id = :id"
                        : 'UPDATE reconciliation_differences SET label = :label, ours = :ours, theirs = :theirs, critical = :critical, last_seen_at = :at WHERE id = :id',
                    $again ? $values + ['at2' => $at, 'at3' => $at] : $values,
                );
            }
            // RC-9; a list that was cut off proves nothing about the rest.
            if ($comparison->closesOthers && !$comparison->cutOff) {
                $this->connection->execute(
                    "UPDATE reconciliation_differences SET state = 'solved', changed_by = NULL, state_changed_at = :at WHERE source = :source AND state <> 'solved' AND last_seen_at <> :at2",
                    ['at' => $at, 'at2' => $at, 'source' => $source->id],
                );
            }
            $this->connection->execute(
                'UPDATE reconciliation_sources SET requested_at = IF(requested_at > :started, requested_at, NULL), tried_at = :at, completed_at = :at2, code = :code, compared = :compared, cut_off = :cut WHERE source = :source',
                ['started' => self::utc($startedAt), 'at' => $at, 'at2' => $at, 'code' => $comparison->remark, 'compared' => $comparison->compared, 'cut' => $comparison->cutOff ? 1 : 0, 'source' => $source->id],
            );

            return null;
        });
    }

    public function unsolved(Source $source, DifferenceKind $kind): array
    {
        $open = [];
        foreach ($this->repository->fetchAll(
            "SELECT subject, first_seen_at FROM reconciliation_differences WHERE source = :source AND kind = :kind AND state <> 'solved'",
            ['source' => $source->id, 'kind' => $kind->value],
        ) as $row) {
            $open[Row::string($row, 'subject')] = new \DateTimeImmutable(Row::string($row, 'first_seen_at'), new \DateTimeZone('UTC'));
        }

        return $open;
    }

    public function solvedThemselves(Source $source, DifferenceKind $kind, array $subjects, \DateTimeImmutable $now): void
    {
        foreach ($subjects as $subject) {
            $this->connection->execute(
                "UPDATE reconciliation_differences SET state = 'solved', changed_by = NULL, state_changed_at = :at WHERE source = :source AND kind = :kind AND subject = :subject AND state <> 'solved'",
                ['at' => self::utc($now), 'source' => $source->id, 'kind' => $kind->value, 'subject' => $subject],
            );
        }
    }

    public function tell(Source $source, \DateTimeImmutable $now): int
    {
        $kinds = [];
        foreach (DifferenceKind::cases() as $i => $kind) {
            if ($kind->emailed()) {
                $kinds['k' . $i] = $kind->value;
            }
        }

        return $this->connection->execute(
            "UPDATE reconciliation_differences SET told_at = :at WHERE source = :source AND critical = 1 AND state = 'open' AND told_at IS NULL AND kind IN (:" . implode(', :', array_keys($kinds)) . ')',
            ['at' => self::utc($now), 'source' => $source->id] + $kinds,
        );
    }

    public function differences(?DifferenceState $state, ?Area $area, int $limit, int $offset): array
    {
        return array_map(self::toRow(...), $this->repository->fetchAll(
            'SELECT d.*, s.full_name FROM reconciliation_differences d LEFT JOIN staff_members s ON s.id = d.changed_by
             WHERE ((:state IS NULL AND d.state <> \'solved\') OR d.state = :state2) AND (:area IS NULL OR d.area = :area2)
             ORDER BY d.critical DESC, d.state_changed_at DESC, d.id LIMIT ' . max(1, min(200, $limit)) . ' OFFSET ' . max(0, min(1_000_000, $offset)),
            ['state' => $state?->value, 'state2' => $state?->value, 'area' => $area?->value, 'area2' => $area?->value],
        ));
    }

    public function counts(): array
    {
        $row = $this->repository->fetchAll("SELECT COUNT(*) AS open, COALESCE(SUM(critical), 0) AS critical FROM reconciliation_differences WHERE state <> 'solved'")[0];

        return ['open' => Row::int($row, 'open'), 'critical' => Row::int($row, 'critical')];
    }

    public function difference(string $id): ?array
    {
        $row = $this->repository->fetchAll('SELECT d.*, s.full_name FROM reconciliation_differences d LEFT JOIN staff_members s ON s.id = d.changed_by WHERE d.id = :id', ['id' => $id])[0] ?? null;

        return $row === null ? null : self::toRow($row);
    }

    public function notes(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $names = [];
        foreach ($ids as $i => $id) {
            $names['i' . $i] = $id;
        }
        $notes = [];
        foreach ($this->repository->fetchAll(
            'SELECT n.difference_id, s.full_name, n.body, n.created_at FROM reconciliation_notes n JOIN staff_members s ON s.id = n.staff_id WHERE n.difference_id IN (:' . implode(', :', array_keys($names)) . ') ORDER BY n.seq',
            $names,
        ) as $row) {
            $notes[Row::string($row, 'difference_id')][] = [
                'name' => Row::string($row, 'full_name'),
                'body' => Row::string($row, 'body'),
                'created_at' => new \DateTimeImmutable(Row::string($row, 'created_at'), new \DateTimeZone('UTC')),
            ];
        }

        return $notes;
    }

    public function change(string $id, DifferenceState $from, DifferenceState $to, ?string $note, string $staffId, \DateTimeImmutable $now): bool
    {
        return (bool) $this->transactions->transaction(function () use ($id, $from, $to, $note, $staffId, $now): bool {
            $at = self::utc($now);
            $row = $this->repository->fetchAll('SELECT state FROM reconciliation_differences WHERE id = :id FOR UPDATE', ['id' => $id])[0] ?? null;
            if (($row['state'] ?? null) !== $from->value) {
                return false;
            }
            if ($from !== $to) {
                $this->connection->execute(
                    'UPDATE reconciliation_differences SET state = :state, changed_by = :staff, state_changed_at = :at WHERE id = :id',
                    ['state' => $to->value, 'staff' => $staffId, 'at' => $at, 'id' => $id],
                );
            }
            if ($note !== null) {
                $this->connection->execute('INSERT INTO reconciliation_notes (difference_id, staff_id, body, created_at) VALUES (:id, :staff, :body, :at)', ['id' => $id, 'staff' => $staffId, 'body' => $note, 'at' => $at]);
            }

            return true;
        });
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, source: string, area: string, label: string, kind: string, subject: string, ours: string, theirs: string, critical: bool, state: string, first_seen_at: \DateTimeImmutable, last_seen_at: \DateTimeImmutable, state_changed_at: \DateTimeImmutable, changed_by: ?string}
     */
    private static function toRow(array $row): array
    {
        $time = static fn (string $column): \DateTimeImmutable => new \DateTimeImmutable(Row::string($row, $column), new \DateTimeZone('UTC'));

        return [
            'id' => Row::string($row, 'id'),
            'source' => Row::string($row, 'source'),
            'area' => Row::string($row, 'area'),
            'label' => Row::string($row, 'label'),
            'kind' => Row::string($row, 'kind'),
            'subject' => Row::string($row, 'subject'),
            'ours' => Row::string($row, 'ours'),
            'theirs' => Row::string($row, 'theirs'),
            'critical' => Row::int($row, 'critical') === 1,
            'state' => Row::string($row, 'state'),
            'first_seen_at' => $time('first_seen_at'),
            'last_seen_at' => $time('last_seen_at'),
            'state_changed_at' => $time('state_changed_at'),
            'changed_by' => ($row['full_name'] ?? null) === null ? null : Row::string($row, 'full_name'),
        ];
    }

    /** @param array<string, mixed> $row */
    private static function time(array $row, string $column): ?\DateTimeImmutable
    {
        return ($row[$column] ?? null) === null ? null : new \DateTimeImmutable(Row::string($row, $column), new \DateTimeZone('UTC'));
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
