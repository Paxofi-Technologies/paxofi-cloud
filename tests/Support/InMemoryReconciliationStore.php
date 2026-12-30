<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Reconciliation\Comparison;
use PaxofiCloud\Application\Reconciliation\ReconciliationStore;
use PaxofiCloud\Domain\Reconciliation\Area;
use PaxofiCloud\Domain\Reconciliation\Difference;
use PaxofiCloud\Domain\Reconciliation\DifferenceKind;
use PaxofiCloud\Domain\Reconciliation\DifferenceState;
use PaxofiCloud\Domain\Reconciliation\Source;

/**
 * Keeps the last comparison of each source. What happens to rows that were
 * there before is tested on MySQL (ReconciliationIntegrationTest).
 *
 * @phpstan-import-type SourceRow from ReconciliationStore
 * @phpstan-import-type DifferenceRow from ReconciliationStore
 */
final class InMemoryReconciliationStore implements ReconciliationStore
{
    /** @var array<string, SourceRow> */
    public array $rows = [];
    /** @var array<string, Comparison> */
    public array $completed = [];
    /** @var list<DifferenceRow> */
    public array $differences = [];
    /** @var array<string, \DateTimeImmutable> unsolved missed payments and when each was first seen */
    public array $missed = [];
    /** @var list<string> */
    public array $solved = [];
    /** @var list<array{string, string, string, ?string, string}> */
    public array $changes = [];

    public function sources(): array
    {
        return array_values($this->rows);
    }

    public function setSources(Area $area, array $sources): void
    {
        $this->rows = array_filter($this->rows, static fn (array $row): bool => $row['area'] !== $area->value || in_array($row['source'], array_column($sources, 'id'), true));
        foreach ($sources as $source) {
            $this->rows[$source->id] ??= ['source' => $source->id, 'area' => $area->value, 'label' => $source->label, 'requested_at' => null, 'tried_at' => null, 'completed_at' => null, 'code' => null, 'compared' => 0, 'cut_off' => false];
        }
    }

    public function request(\DateTimeImmutable $now): void
    {
        foreach ($this->rows as $id => $row) {
            $this->rows[$id] = ['requested_at' => $now] + $row;
        }
    }

    public function failed(Source $source, string $code, \DateTimeImmutable $now): void
    {
        $this->rows[$source->id] = ['requested_at' => null, 'tried_at' => $now, 'code' => $code] + $this->rows[$source->id];
    }

    public function completed(Source $source, Comparison $comparison, \DateTimeImmutable $startedAt, \DateTimeImmutable $now): void
    {
        $this->completed[$source->id] = $comparison;
        $this->rows[$source->id] = ['requested_at' => null, 'tried_at' => $now, 'completed_at' => $now, 'code' => $comparison->remark, 'compared' => $comparison->compared, 'cut_off' => $comparison->cutOff] + $this->rows[$source->id];
    }

    public function unsolved(Source $source, DifferenceKind $kind): array
    {
        return $kind === DifferenceKind::PaymentMissed ? $this->missed : [];
    }

    public function solvedThemselves(Source $source, DifferenceKind $kind, array $subjects, \DateTimeImmutable $now): void
    {
        foreach ($subjects as $subject) {
            unset($this->missed[$subject]);
            $this->solved[] = $subject;
        }
    }

    public function tell(Source $source, \DateTimeImmutable $now): int
    {
        return count(array_filter(($this->completed[$source->id] ?? null)->differences ?? [], static fn (Difference $d): bool => $d->critical && $d->kind->emailed()));
    }

    public function differences(?DifferenceState $state, ?Area $area, int $limit, int $offset): array
    {
        return array_slice(array_values(array_filter($this->differences, static fn (array $row): bool => ($state === null ? $row['state'] !== 'solved' : $row['state'] === $state->value) && ($area === null || $row['area'] === $area->value))), $offset, $limit);
    }

    public function counts(): array
    {
        return ['open' => count($this->differences(null, null, 500, 0)), 'critical' => count(array_filter($this->differences, static fn (array $row): bool => $row['critical'] && $row['state'] !== 'solved'))];
    }

    public function difference(string $id): ?array
    {
        return array_column($this->differences, null, 'id')[$id] ?? null;
    }

    public function notes(array $ids): array
    {
        return [];
    }

    public function change(string $id, DifferenceState $from, DifferenceState $to, ?string $note, string $staffId, \DateTimeImmutable $now): bool
    {
        if (($this->difference($id)['state'] ?? null) !== $from->value) {
            return false;
        }
        $this->changes[] = [$id, $from->value, $to->value, $note, $staffId];

        return true;
    }
}
