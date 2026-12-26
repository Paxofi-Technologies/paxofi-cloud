<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** Existing domains whose owner's email is a customer's confirmed email (THREAT-MODEL-EXISTING-DOMAINS.md ED-8, ED-9). */
interface DomainMatchStore
{
    /**
     * Compares confirmed owner emails not compared before, and makes the domains with the same hash due.
     *
     * @return int emails compared
     */
    public function compareNewEmails(OwnerEmailHash $hash, int $limit, \DateTimeImmutable $now): int;

    /**
     * The longest waiting domain that may go to a customer without staff.
     *
     * @param list<string> $registrars
     * @return array{id: string, registrar: string, name: string, expires_at: ?\DateTimeImmutable}|null
     */
    public function due(array $registrars, \DateTimeImmutable $now): ?array;

    /**
     * Whether owners are still to be read, so that how many domains an email has is not known yet.
     *
     * @param list<string> $registrars
     */
    public function ownersUnread(array $registrars, string $keyId, \DateTimeImmutable $newSince): bool;

    /** Domains at any registrar with this owner, the ones customers have here included. */
    public function domainsOf(string $ownerHash): int;

    /** The one account whose owner has this confirmed email; null for none or several. */
    public function onlyAccountOf(#[\SensitiveParameter] string $email): ?string;

    /** @param \DateTimeImmutable|null $at null: not until its owner is read again or a customer confirms the email */
    public function lookAgain(string $entryId, ?\DateTimeImmutable $at): void;

    /**
     * Creates the customer's domain, if it is still free and the account still that owner's.
     *
     * @param \Closure(AssignmentResult): void $emails queued in the same transaction (ED-12)
     */
    public function link(string $entryId, string $accountId, \DateTimeImmutable $expiry, bool $simulated, \DateTimeImmutable $now, \Closure $emails): AssignmentResult;
}
