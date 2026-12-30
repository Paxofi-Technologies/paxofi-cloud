<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Support;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Support\SupportTicket;
use PaxofiCloud\Application\Support\SupportTicketStore;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Support tickets on MySQL for the customer's side (THREAT-MODEL-SUPPORT.md SU-1, SU-4): it never names support_notes. */
final readonly class MysqlSupportTicketStore implements SupportTicketStore
{
    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function services(string $accountId): array
    {
        $rows = $this->repository->fetchAll(
            "(SELECT 'domain' AS type, id, name, registered_at AS since FROM domains WHERE account_id = :a1)
             UNION ALL (SELECT 'hosting', id, domain, created_at FROM hosting_services WHERE account_id = :a2 AND state <> 'abandoned')
             UNION ALL (SELECT 'invoice', id, number, issued_at FROM invoices WHERE account_id = :a3 ORDER BY issued_at DESC LIMIT 100)
             ORDER BY FIELD(type, 'domain', 'hosting', 'invoice'), IF(type = 'invoice', NULL, name), since DESC",
            ['a1' => $accountId, 'a2' => $accountId, 'a3' => $accountId],
        );

        return array_map(static fn (array $row): array => ['type' => Row::string($row, 'type'), 'id' => Row::string($row, 'id'), 'name' => Row::string($row, 'name')], $rows);
    }

    public function ofAccount(string $accountId, int $limit): array
    {
        return array_map(SupportRows::ticket(...), $this->repository->fetchAll(
            'SELECT ' . SupportRows::COLUMNS . ' FROM support_tickets t WHERE t.account_id = :account ORDER BY t.last_message_at DESC, t.id LIMIT ' . max(1, min(100, $limit)),
            ['account' => $accountId],
        ));
    }

    public function find(?string $accountId, string $id): ?SupportTicket
    {
        $rows = $this->repository->fetchAll(
            'SELECT ' . SupportRows::COLUMNS . ' FROM support_tickets t WHERE t.id = :id AND (:any IS NULL OR t.account_id = :account)',
            ['id' => $id, 'any' => $accountId, 'account' => $accountId],
        );

        return $rows === [] ? null : SupportRows::ticket($rows[0]);
    }

    public function lock(?string $accountId, string $id): ?SupportTicket
    {
        $rows = $this->repository->fetchAll(
            'SELECT ' . SupportRows::COLUMNS . ' FROM support_tickets t WHERE t.id = :id AND (:any IS NULL OR t.account_id = :account) FOR UPDATE',
            ['id' => $id, 'any' => $accountId, 'account' => $accountId],
        );

        return $rows === [] ? null : SupportRows::ticket($rows[0]);
    }

    public function lockAndCountOpen(string $accountId): int
    {
        // Two new tickets side by side are counted one after the other.
        $this->repository->fetchAll('SELECT id FROM accounts WHERE id = :id FOR UPDATE', ['id' => $accountId]);

        return $this->count("SELECT COUNT(*) AS n FROM support_tickets WHERE account_id = :id AND status <> 'closed'", $accountId);
    }

    public function add(SupportTicket $ticket): void
    {
        $this->connection->execute(
            'INSERT INTO support_tickets (id, reference, account_id, opened_by, department, priority, subject, service_type, service_id, service_name, status, created_at, last_message_at, answer_due_at)
             VALUES (:id, :reference, :account, :by, :department, :priority, :subject, :type, :service, :name, :status, :at, :last, :due)',
            [
                'id' => $ticket->id, 'reference' => $ticket->reference, 'account' => $ticket->accountId, 'by' => $ticket->openedBy,
                'department' => $ticket->department->value, 'priority' => $ticket->priority->value, 'subject' => $ticket->subject,
                'type' => $ticket->service['type'] ?? null, 'service' => $ticket->service['id'] ?? null, 'name' => $ticket->service['name'] ?? null,
                'status' => $ticket->status->value, 'at' => SupportRows::utc($ticket->createdAt), 'last' => SupportRows::utc($ticket->lastMessageAt), 'due' => SupportRows::utc($ticket->answerDueAt),
            ],
        );
    }

    public function save(SupportTicket $ticket): void
    {
        $time = static fn (?\DateTimeImmutable $at): ?string => $at === null ? null : SupportRows::utc($at);
        $this->connection->execute(
            'UPDATE support_tickets SET department = :department, priority = :priority, status = :status, assigned_to = :assigned, last_message_at = :last, answer_due_at = :due,
                    first_answered_at = :first, alerted_at = :alerted, closed_at = :closed, closed_by = :by WHERE id = :id',
            [
                'department' => $ticket->department->value, 'priority' => $ticket->priority->value, 'status' => $ticket->status->value, 'assigned' => $ticket->assignedTo,
                'last' => $time($ticket->lastMessageAt), 'due' => $time($ticket->answerDueAt), 'first' => $time($ticket->firstAnsweredAt), 'alerted' => $time($ticket->alertedAt),
                'closed' => $time($ticket->closedAt), 'by' => $ticket->closedBy, 'id' => $ticket->id,
            ],
        );
    }

    public function addMessage(string $ticketId, ?string $identityId, ?string $staffId, string $body, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'INSERT INTO support_messages (ticket_id, identity_id, staff_id, body, created_at) VALUES (:ticket, :identity, :staff, :body, :at)',
            ['ticket' => $ticketId, 'identity' => $identityId, 'staff' => $staffId, 'body' => $body, 'at' => SupportRows::utc($at)],
        );
    }

    public function countMessages(string $ticketId): int
    {
        return $this->count('SELECT COUNT(*) AS n FROM support_messages WHERE ticket_id = :id', $ticketId);
    }

    public function messages(string $ticketId): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT m.staff_id IS NOT NULL AS ours, COALESCE(s.full_name, i.full_name) AS name, m.body, m.created_at FROM support_messages m
             LEFT JOIN identities i ON i.id = m.identity_id LEFT JOIN staff_members s ON s.id = m.staff_id WHERE m.ticket_id = :id ORDER BY m.seq',
            ['id' => $ticketId],
        );

        return array_map(static fn (array $row): array => [
            'from' => Row::int($row, 'ours') === 1 ? 'staff' : 'customer',
            'name' => Row::string($row, 'name'),
            'body' => Row::string($row, 'body'),
            'created_at' => SupportRows::time(Row::string($row, 'created_at')),
        ], $rows);
    }

    public function opener(SupportTicket $ticket): ?array
    {
        $row = $this->repository->fetchAll(
            "SELECT i.email, i.full_name FROM identities i JOIN account_members m ON m.identity_id = i.id AND m.account_id = :account WHERE i.id = :id AND i.status = 'active'",
            ['account' => $ticket->accountId, 'id' => $ticket->openedBy],
        )[0] ?? null;

        return $row === null ? null : ['email' => Row::string($row, 'email'), 'full_name' => Row::string($row, 'full_name')];
    }

    private function count(string $sql, string $id): int
    {
        return Row::int($this->repository->fetchAll($sql, ['id' => $id])[0] ?? ['n' => 0], 'n');
    }
}
