<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/**
 * Which customer a domain we already hold belongs to: proposed by one staff
 * member, decided by another (THREAT-MODEL-EXISTING-DOMAINS.md ED-11, ED-16,
 * ED-18). Every change runs under the lock of the domain's registrar entry,
 * so two of them never pass each other (E-07).
 */
interface DomainAssignmentStore
{
    public const string LINK = 'link';
    public const string UNLINK = 'unlink';

    /**
     * Accounts whose owner has this email, whose name contains the text, or with this id.
     *
     * @return list<array{account_id: string, account_name: string, owner_name: string, owner_email: string, ready: bool}>
     */
    public function customers(string $text, int $limit): array;

    /**
     * @param string|null $accountId the customer for a link; null for an unlink
     * @return AssignmentResult DONE with the proposal, or why not
     */
    public function propose(string $kind, string $entryId, ?string $accountId, string $proof, string $staffId, \DateTimeImmutable $now): AssignmentResult;

    /**
     * Approve or decline. An approved unlink is done here; an approved link
     * waits for the worker, which reads the domain at its registrar first.
     *
     * @param \Closure(AssignmentResult): void $emails queued in the same transaction, for an unlink that is done
     */
    public function decide(string $proposalId, bool $approve, string $staffId, \DateTimeImmutable $now, \Closure $emails): AssignmentResult;

    /**
     * What waits for a decision or the worker, and links that failed since the time given.
     *
     * @return list<array{id: string, kind: string, state: string, domain: string, registrar: string, expires_at: ?\DateTimeImmutable, owner_hint: ?string, account_id: string, customer_name: ?string, customer_email: ?string, proof: string, proposed_by: string, proposed_by_name: ?string, proposed_at: \DateTimeImmutable, code: ?string}>
     */
    public function open(\DateTimeImmutable $failedSince, int $limit): array;

    /**
     * Domains staff linked that are still with the customer.
     *
     * @return list<array{id: string, registrar: string, name: string, active: bool, expires_at: ?\DateTimeImmutable, owner_hint: ?string, owner_read: bool, renews_itself: ?bool, account_id: string, customer_name: ?string, customer_email: ?string, linked_at: ?\DateTimeImmutable}>
     */
    public function assigned(?string $registrar, string $text, int $limit): array;

    public function countAssigned(): int;

    /**
     * Asks the worker to read one domain by name (ED-18, ED-22).
     *
     * @return bool false when a customer has it here already
     */
    public function requestCheck(string $registrar, string $name, string $staffId, \DateTimeImmutable $now): bool;

    /** @return list<array{registrar: string, name: string, requested_at: \DateTimeImmutable, result: ?string}> newest first */
    public function checks(\DateTimeImmutable $since, int $limit): array;

    /**
     * @param list<string> $registrars
     * @return array{registrar: string, name: string}|null
     */
    public function dueCheck(array $registrars): ?array;

    /** @param \DateTimeImmutable|null $expiry when the registrar has it */
    public function saveCheck(string $registrar, string $name, string $result, ?\DateTimeImmutable $expiry, \DateTimeImmutable $now): void;

    /**
     * The oldest approved link that may be tried now.
     *
     * @param list<string> $registrars
     */
    public function dueLink(array $registrars, \DateTimeImmutable $now): ?ApprovedLink;

    /** @param string|null $code why it is tried again; the link fails for good when `$again` is null */
    public function linkNotDone(ApprovedLink $link, ?string $code, ?\DateTimeImmutable $again, \DateTimeImmutable $now): void;

    /**
     * Creates the customer's domain from what the registrar just said.
     *
     * @param \Closure(AssignmentResult): void $emails queued in the same transaction (ED-12)
     */
    public function link(ApprovedLink $link, \DateTimeImmutable $expiry, bool $simulated, \DateTimeImmutable $now, \Closure $emails): AssignmentResult;
}
