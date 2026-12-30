<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Support\StaffSupportStore;
use PaxofiCloud\Application\Support\SupportTicket;
use PaxofiCloud\Application\Support\SupportTicketStore;
use PaxofiCloud\Domain\Support\Department;
use PaxofiCloud\Domain\Support\TicketStatus;

/** Support tickets in memory; the MySQL stores are checked in SupportIntegrationTest. */
final class InMemorySupportStore implements SupportTicketStore, StaffSupportStore
{
    /** @var array<string, SupportTicket> */
    public array $tickets = [];
    /** @var list<array{ticket: string, from: 'customer'|'staff', name: string, body: string, created_at: \DateTimeImmutable}> */
    public array $messages = [];
    /** @var list<array{ticket: string, name: string, body: string, created_at: \DateTimeImmutable}> */
    public array $notes = [];
    /** @var array<string, array{id: string, title: string, body: string}> */
    public array $replies = [];
    /** @var array<string, list<array{type: string, id: string, name: string}>> */
    public array $services = [];
    /** @var array<string, array{email: string, full_name: string}> who can still get email */
    public array $people = [];

    public function services(string $accountId): array
    {
        return $this->services[$accountId] ?? [];
    }

    public function ofAccount(string $accountId, int $limit): array
    {
        return array_slice(array_values(array_filter($this->tickets, static fn (SupportTicket $t): bool => $t->accountId === $accountId)), 0, $limit);
    }

    public function find(?string $accountId, string $id): ?SupportTicket
    {
        $ticket = $this->tickets[$id] ?? null;

        return $ticket !== null && ($accountId === null || $ticket->accountId === $accountId) ? $ticket : null;
    }

    public function lock(?string $accountId, string $id): ?SupportTicket
    {
        return $this->find($accountId, $id);
    }

    public function lockAndCountOpen(string $accountId): int
    {
        return count(array_filter($this->ofAccount($accountId, PHP_INT_MAX), static fn (SupportTicket $t): bool => $t->status !== TicketStatus::Closed));
    }

    public function add(SupportTicket $ticket): void
    {
        $this->tickets[$ticket->id] = $ticket;
    }

    public function save(SupportTicket $ticket): void
    {
        $this->tickets[$ticket->id] = $ticket;
    }

    public function addMessage(string $ticketId, ?string $identityId, ?string $staffId, string $body, \DateTimeImmutable $at): void
    {
        $this->messages[] = ['ticket' => $ticketId, 'from' => $staffId === null ? 'customer' : 'staff', 'name' => $identityId ?? $staffId ?? '', 'body' => $body, 'created_at' => $at];
    }

    public function countMessages(string $ticketId): int
    {
        return count($this->messages($ticketId));
    }

    public function messages(string $ticketId): array
    {
        return array_values(array_filter($this->messages, static fn (array $m): bool => $m['ticket'] === $ticketId));
    }

    public function opener(SupportTicket $ticket): ?array
    {
        return $this->people[$ticket->openedBy] ?? null;
    }

    public function search(TicketStatus $status, ?Department $department, ?string $assignedTo, ?string $search, int $limit, int $offset): array
    {
        $found = array_filter($this->tickets, static fn (SupportTicket $t): bool => $t->status === $status
            && ($department === null || $t->department === $department)
            && ($assignedTo === null || $assignedTo === ($t->assignedTo ?? ''))
            && ($search === null || $search === $t->reference));

        return array_map(static fn (SupportTicket $t): array => ['ticket' => $t, 'customer' => $t->openedBy], array_slice(array_values($found), $offset, $limit));
    }

    public function counts(\DateTimeImmutable $now): array
    {
        $open = array_filter($this->tickets, static fn (SupportTicket $t): bool => $t->status === TicketStatus::Open);

        return [
            'open' => count($open),
            'unassigned' => count(array_filter($open, static fn (SupportTicket $t): bool => $t->assignedTo === null)),
            'overdue' => count(array_filter($open, static fn (SupportTicket $t): bool => $t->overdue($now))),
        ];
    }

    public function customer(SupportTicket $ticket): array
    {
        return ['name' => $ticket->openedBy, 'email' => $this->people[$ticket->openedBy]['email'] ?? '', 'account' => $ticket->accountId];
    }

    public function addNote(string $ticketId, string $staffId, string $body, \DateTimeImmutable $at): void
    {
        $this->notes[] = ['ticket' => $ticketId, 'name' => $staffId, 'body' => $body, 'created_at' => $at];
    }

    public function notes(string $ticketId): array
    {
        return array_values(array_filter($this->notes, static fn (array $n): bool => $n['ticket'] === $ticketId));
    }

    public function savedReplies(): array
    {
        return array_values($this->replies);
    }

    public function saveReply(string $id, string $title, string $body, string $staffId, \DateTimeImmutable $now): bool
    {
        foreach ($this->replies as $reply) {
            if ($reply['title'] === $title && $reply['id'] !== $id) {
                return false;
            }
        }
        $this->replies[$id] = ['id' => $id, 'title' => $title, 'body' => $body];

        return true;
    }

    public function removeReply(string $id): bool
    {
        $there = isset($this->replies[$id]);
        unset($this->replies[$id]);

        return $there;
    }

    public function overdue(\DateTimeImmutable $now, int $limit): array
    {
        return array_keys(array_slice(array_filter($this->tickets, static fn (SupportTicket $t): bool => $t->alertedAt === null && $t->overdue($now)), 0, $limit));
    }

    public function deleteClosedBefore(\DateTimeImmutable $cutoff, int $limit): int
    {
        $old = array_slice(array_keys(array_filter($this->tickets, static fn (SupportTicket $t): bool => $t->closedAt !== null && $t->closedAt < $cutoff)), 0, $limit);
        foreach ($old as $id) {
            unset($this->tickets[$id]);
        }

        return count($old);
    }
}
