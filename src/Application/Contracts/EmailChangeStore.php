<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/**
 * Persistence for the customer email change (SRS IAM-015; threat model
 * §6.34). Every method runs on the caller's transaction; RequestEmailChange,
 * ConfirmEmailChange and RevertEmailChange own the boundary. Links are stored
 * only as SHA-256 hashes (D-2).
 */
interface EmailChangeStore
{
    /**
     * Locks the identity row (SELECT … FOR UPDATE).
     *
     * @return array{status: string, email: string, full_name: string}|null
     */
    public function identityForUpdate(string $identityId): ?array;

    /**
     * True when the address belongs to any identity, whatever its status, or is
     * reserved by an undo window that is still open (T-71, T-72).
     */
    public function addressUnavailable(string $emailLookup, \DateTimeImmutable $now): bool;

    /** True while an earlier change of this identity can still be undone (one change per 48 hours, T-72). */
    public function undoWindowOpen(string $identityId, \DateTimeImmutable $now): bool;

    /** Deletes every unused confirmation link of the identity, then stores the new one. */
    public function replaceRequest(string $identityId, string $tokenHash, string $newEmail, string $newEmailLookup, \DateTimeImmutable $expiresAt): void;

    /**
     * Marks the link used if it is unused, unexpired and belongs to an active
     * identity. The link and the identity row stay locked until the transaction ends.
     *
     * @return array{identity_id: string, new_email: string, new_email_lookup: string}|null
     */
    public function consumeRequest(string $tokenHash, \DateTimeImmutable $now): ?array;

    /**
     * Replaces the identity's address, records the change with its undo link
     * and deletes the identity's other unused confirmation links. A unique-index
     * collision on the new address throws \PDOException (T-75).
     */
    public function applyChange(EmailChangeRecord $change): void;

    /**
     * Locks the change row (unused, before its deadline) and its identity row.
     *
     * @return array{change_id: string, identity_id: string, old_email: string, old_email_lookup: string}|null
     */
    public function consumeUndo(string $tokenHash, \DateTimeImmutable $now): ?array;

    /**
     * True when the address belongs to an identity other than $identityId (the
     * undo re-check; the reservation should make this impossible).
     */
    public function addressHeldByAnother(string $emailLookup, string $identityId): bool;

    /**
     * Restores the old address, stores the replacement password hash, marks the
     * change undone and deletes the identity's unused confirmation links.
     */
    public function applyUndo(string $changeId, string $identityId, string $oldEmail, string $oldEmailLookup, #[\SensitiveParameter] string $passwordHash, \DateTimeImmutable $now): void;
}
