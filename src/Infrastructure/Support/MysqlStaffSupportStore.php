<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Support;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Support\StaffSupportStore;
use PaxofiCloud\Application\Support\SupportTicket;
use PaxofiCloud\Domain\Support\Department;
use PaxofiCloud\Domain\Support\TicketStatus;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** What staff and the mail worker read of support tickets on MySQL (THREAT-MODEL-SUPPORT.md). */
final readonly class MysqlStaffSupportStore implements StaffSupportStore
{
    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function search(TicketStatus $status, ?Department $department, ?string $assignedTo, ?string $search, int $limit, int $offset): array
    {
        // Both columns that are searched are ASCII.
        $ascii = $search === null || preg_match('/^[\x21-\x7E]+$/D', $search) === 1 ? $search : '-';
        $rows = $this->repository->fetchAll(
            'SELECT ' . SupportRows::COLUMNS . ", i.full_name AS customer FROM support_tickets t JOIN identities i ON i.id = t.opened_by
             WHERE t.status = :status AND (:any_department IS NULL OR t.department = :department) AND (:any_member IS NULL OR t.assigned_to <=> NULLIF(:assigned, ''))
               AND (:any_search IS NULL OR t.reference = :reference
                    OR t.account_id IN (SELECT m.account_id FROM account_members m JOIN identities s ON s.id = m.identity_id WHERE s.email = :email))
             ORDER BY IF(t.status = 'open', t.first_answered_at IS NOT NULL, 0),
                      IF(t.status = 'open', IF(t.first_answered_at IS NULL, t.answer_due_at, t.last_message_at), NULL), t.last_message_at DESC, t.id
             LIMIT " . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset),
            [
                'status' => $status->value, 'any_department' => $department?->value, 'department' => $department?->value, 'any_member' => $assignedTo, 'assigned' => $assignedTo,
                'any_search' => $ascii, 'reference' => $ascii === null ? null : strtoupper($ascii), 'email' => $ascii === null ? null : strtolower($ascii),
            ],
        );

        return array_map(static fn (array $row): array => ['ticket' => SupportRows::ticket($row), 'customer' => Row::string($row, 'customer')], $rows);
    }

    public function counts(\DateTimeImmutable $now): array
    {
        $row = $this->repository->fetchAll(
            "SELECT COUNT(*) AS open, COUNT(IF(assigned_to IS NULL, 1, NULL)) AS unassigned, COUNT(IF(first_answered_at IS NULL AND answer_due_at <= :now, 1, NULL)) AS overdue
             FROM support_tickets WHERE status = 'open'",
            ['now' => SupportRows::utc($now)],
        )[0];

        return ['open' => Row::int($row, 'open'), 'unassigned' => Row::int($row, 'unassigned'), 'overdue' => Row::int($row, 'overdue')];
    }

    public function customer(SupportTicket $ticket): array
    {
        $row = $this->repository->fetchAll(
            'SELECT i.full_name, i.email, a.name AS account FROM identities i JOIN accounts a ON a.id = :account WHERE i.id = :id',
            ['account' => $ticket->accountId, 'id' => $ticket->openedBy],
        )[0];

        return ['name' => Row::string($row, 'full_name'), 'email' => Row::string($row, 'email'), 'account' => Row::string($row, 'account')];
    }

    public function addNote(string $ticketId, string $staffId, string $body, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'INSERT INTO support_notes (ticket_id, staff_id, body, created_at) VALUES (:ticket, :staff, :body, :at)',
            ['ticket' => $ticketId, 'staff' => $staffId, 'body' => $body, 'at' => SupportRows::utc($at)],
        );
    }

    public function notes(string $ticketId): array
    {
        $rows = $this->repository->fetchAll('SELECT s.full_name, n.body, n.created_at FROM support_notes n JOIN staff_members s ON s.id = n.staff_id WHERE n.ticket_id = :id ORDER BY n.seq', ['id' => $ticketId]);

        return array_map(static fn (array $row): array => ['name' => Row::string($row, 'full_name'), 'body' => Row::string($row, 'body'), 'created_at' => SupportRows::time(Row::string($row, 'created_at'))], $rows);
    }

    public function savedReplies(): array
    {
        $rows = $this->repository->fetchAll('SELECT id, title, body FROM support_saved_replies ORDER BY title LIMIT 200');

        return array_map(static fn (array $row): array => ['id' => Row::string($row, 'id'), 'title' => Row::string($row, 'title'), 'body' => Row::string($row, 'body')], $rows);
    }

    public function saveReply(string $id, string $title, string $body, string $staffId, \DateTimeImmutable $now): bool
    {
        if ($this->repository->fetchAll('SELECT id FROM support_saved_replies WHERE title = :title AND id <> :id', ['title' => $title, 'id' => $id]) !== []) {
            return false;
        }
        $this->connection->execute(
            'INSERT INTO support_saved_replies (id, title, body, updated_by, updated_at) VALUES (:id, :title, :body, :staff, :at) AS new
             ON DUPLICATE KEY UPDATE title = new.title, body = new.body, updated_by = new.updated_by, updated_at = new.updated_at',
            ['id' => $id, 'title' => $title, 'body' => $body, 'staff' => $staffId, 'at' => SupportRows::utc($now)],
        );

        return true;
    }

    public function removeReply(string $id): bool
    {
        return $this->connection->execute('DELETE FROM support_saved_replies WHERE id = :id', ['id' => $id]) === 1;
    }

    public function overdue(\DateTimeImmutable $now, int $limit): array
    {
        $rows = $this->repository->fetchAll(
            "SELECT id FROM support_tickets WHERE alerted_at IS NULL AND first_answered_at IS NULL AND answer_due_at <= :now AND status = 'open' ORDER BY answer_due_at LIMIT " . max(1, min(100, $limit)),
            ['now' => SupportRows::utc($now)],
        );

        return array_map(static fn (array $row): string => Row::string($row, 'id'), $rows);
    }

    public function deleteClosedBefore(\DateTimeImmutable $cutoff, int $limit): int
    {
        // Its messages and notes go with it (foreign keys of migration 0099).
        return $this->connection->execute('DELETE FROM support_tickets WHERE closed_at < :cutoff ORDER BY closed_at LIMIT ' . max(1, min(500, $limit)), ['cutoff' => SupportRows::utc($cutoff)]);
    }
}
