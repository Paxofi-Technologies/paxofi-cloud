<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Support;

use PaxofiCloud\Domain\Support\Department;
use PaxofiCloud\Domain\Support\TicketStatus;

/** What only staff and the workers read and write (THREAT-MODEL-SUPPORT.md SU-4, SU-8, SU-12). */
interface StaffSupportStore
{
    /**
     * Tickets waiting for us come first answer due first, then longest waiting; others latest first.
     *
     * @param string|null $assignedTo a staff ID, '' for nobody, null for any
     * @param string|null $search a whole reference, or the whole email address of a member of the account
     * @return list<array{ticket: SupportTicket, customer: string}>
     */
    public function search(TicketStatus $status, ?Department $department, ?string $assignedTo, ?string $search, int $limit, int $offset): array;

    /** @return array{open: int, unassigned: int, overdue: int} */
    public function counts(\DateTimeImmutable $now): array;

    /** @return array{name: string, email: string, account: string} who opened it */
    public function customer(SupportTicket $ticket): array;

    public function addNote(string $ticketId, string $staffId, string $body, \DateTimeImmutable $at): void;

    /** @return list<array{name: string, body: string, created_at: \DateTimeImmutable}> oldest first */
    public function notes(string $ticketId): array;

    /** @return list<array{id: string, title: string, body: string}> by title */
    public function savedReplies(): array;

    /** False when another one has the title. */
    public function saveReply(string $id, string $title, string $body, string $staffId, \DateTimeImmutable $now): bool;

    public function removeReply(string $id): bool;

    /** @return list<string> IDs of tickets past their target that nobody was told about */
    public function overdue(\DateTimeImmutable $now, int $limit): array;

    /** Deletes tickets closed before `$cutoff` with all that was said in them; how many. */
    public function deleteClosedBefore(\DateTimeImmutable $cutoff, int $limit): int;
}
