<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Support;

/**
 * What a customer's request may read and write (THREAT-MODEL-SUPPORT.md).
 * Nothing here returns an internal note (SU-4). Writes run in the caller's
 * transaction, after the ticket or the account was locked.
 */
interface SupportTicketStore
{
    /** @return list<array{type: string, id: string, name: string}> the account's domains, hosting and invoices (SU-3) */
    public function services(string $accountId): array;

    /** @return list<SupportTicket> latest message first */
    public function ofAccount(string $accountId, int $limit): array;

    /** Null `accountId` for staff only. */
    public function find(?string $accountId, string $id): ?SupportTicket;

    /** The same, holding the row until the transaction ends. */
    public function lock(?string $accountId, string $id): ?SupportTicket;

    /** Tickets that are not closed, counted under the account's lock. */
    public function lockAndCountOpen(string $accountId): int;

    public function add(SupportTicket $ticket): void;

    public function save(SupportTicket $ticket): void;

    /** Exactly one of the two IDs. */
    public function addMessage(string $ticketId, ?string $identityId, ?string $staffId, string $body, \DateTimeImmutable $at): void;

    public function countMessages(string $ticketId): int;

    /** @return list<array{from: 'customer'|'staff', name: string, body: string, created_at: \DateTimeImmutable}> oldest first */
    public function messages(string $ticketId): array;

    /**
     * SU-6: who opened it, while active and still a member of its account.
     *
     * @return array{email: string, full_name: string}|null
     */
    public function opener(SupportTicket $ticket): ?array;
}
