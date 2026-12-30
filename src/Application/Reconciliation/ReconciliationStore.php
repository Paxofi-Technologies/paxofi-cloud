<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

use PaxofiCloud\Domain\Reconciliation\Area;
use PaxofiCloud\Domain\Reconciliation\DifferenceKind;
use PaxofiCloud\Domain\Reconciliation\DifferenceState;
use PaxofiCloud\Domain\Reconciliation\Source;

/**
 * What was compared and what differed (THREAT-MODEL-RECONCILIATION.md RC-8, RC-9, RC-12).
 *
 * @phpstan-type SourceRow array{source: string, area: string, label: string, requested_at: ?\DateTimeImmutable, tried_at: ?\DateTimeImmutable, completed_at: ?\DateTimeImmutable, code: ?string, compared: int, cut_off: bool}
 * @phpstan-type DifferenceRow array{id: string, source: string, area: string, label: string, kind: string, subject: string, ours: string, theirs: string, critical: bool, state: string, first_seen_at: \DateTimeImmutable, last_seen_at: \DateTimeImmutable, state_changed_at: \DateTimeImmutable, changed_by: ?string}
 */
interface ReconciliationStore
{
    /** @return list<SourceRow> */
    public function sources(): array;

    /**
     * The sources of the area are these and no others; the differences of one that went stay.
     *
     * @param list<Source> $sources
     */
    public function setSources(Area $area, array $sources): void;

    /** Asks for a comparison of everything (RC-10). */
    public function request(\DateTimeImmutable $now): void;

    /** RC-8: the comparison could not be completed; no difference changes. */
    public function failed(Source $source, string $code, \DateTimeImmutable $now): void;

    /** Writes the differences in one transaction. A solved row opens again only when its values changed or the comparison had closed it. */
    public function completed(Source $source, Comparison $comparison, \DateTimeImmutable $startedAt, \DateTimeImmutable $now): void;

    /**
     * Rows of this kind that are not solved, by subject.
     *
     * @return array<string, \DateTimeImmutable> when each was first seen
     */
    public function unsolved(Source $source, DifferenceKind $kind): array;

    /** @param list<string> $subjects solved without a member of staff */
    public function solvedThemselves(Source $source, DifferenceKind $kind, array $subjects, \DateTimeImmutable $now): void;

    /**
     * Serious rows that nobody was told about yet; they count as told from now on (RC-11).
     *
     * @return int how many
     */
    public function tell(Source $source, \DateTimeImmutable $now): int;

    /**
     * @param DifferenceState|null $state null: open and seen
     * @return list<DifferenceRow> serious ones first
     */
    public function differences(?DifferenceState $state, ?Area $area, int $limit, int $offset): array;

    /** @return array{open: int, critical: int} open: not solved; critical: the serious ones among them */
    public function counts(): array;

    /** @return DifferenceRow|null */
    public function difference(string $id): ?array;

    /**
     * @param list<string> $ids
     * @return array<string, list<array{name: string, body: string, created_at: \DateTimeImmutable}>> by difference
     */
    public function notes(array $ids): array;

    /** The new state and the note together; false when the row was no longer in the state seen. */
    public function change(string $id, DifferenceState $from, DifferenceState $to, ?string $note, string $staffId, \DateTimeImmutable $now): bool;
}
