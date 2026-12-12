<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/**
 * Persistence for customer password reset (SRS IAM-012; threat model §6.5).
 * Every method runs on the caller's transaction; RequestPasswordReset and
 * ResetPassword own the transaction boundary. Tokens are stored only as
 * SHA-256 hashes (D-2).
 */
interface PasswordResetStore
{
    /**
     * Locks the identity row (SELECT … FOR UPDATE).
     *
     * @return array{id: string, status: string, full_name: string}|null
     */
    public function findByEmailLookupForUpdate(string $emailLookup): ?array;

    /** Deletes every unused reset token of the identity, then stores the new one. */
    public function replaceResetToken(string $identityId, string $tokenHash, \DateTimeImmutable $expiresAt): void;

    /**
     * Marks the token used if it is unused, unexpired and belongs to an active
     * identity. The identity row is locked until the transaction ends.
     *
     * @return string|null the identity ID, or null when the token cannot be used
     */
    public function consumeResetToken(string $tokenHash, \DateTimeImmutable $now): ?string;

    /** Stores the new password hash and deletes the identity's other unused reset tokens. */
    public function completeReset(string $identityId, #[\SensitiveParameter] string $passwordHash): void;
}
