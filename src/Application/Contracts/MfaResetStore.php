<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/** Support-led two-step recovery (migration 0063; THREAT-MODEL-IDENTITY §6.35). Every write runs inside the caller's transaction. */
interface MfaResetStore
{
    /**
     * The active customer with that sign-in lookup whose two-step verification is on, locked; null otherwise (T-78).
     *
     * @return array{id: string, account_id: string, email: string, full_name: string}|null
     */
    public function customerWithMfaForUpdate(string $emailLookup): ?array;

    /** Whether the identity has a reset that is neither cancelled nor done. */
    public function hasOpenReset(string $identityId): bool;

    /** @param list<string> $checks */
    public function schedule(string $id, string $identityId, string $staffId, array $checks, string $reference, string $cancelTokenHash, \DateTimeImmutable $now, \DateTimeImmutable $effectiveAt): void;

    /**
     * Cancels the open reset that the link names, if any.
     *
     * @return array{id: string, identity_id: string}|null
     */
    public function cancelByToken(string $cancelTokenHash, \DateTimeImmutable $now): ?array;

    /** Cancels the identity's open reset; returns its id, or null when there is none. */
    public function cancelForIdentity(string $identityId, string $cancelledBy, \DateTimeImmutable $now): ?string;

    /**
     * Cancels an open reset by its id (staff).
     *
     * @return array{id: string, identity_id: string}|null
     */
    public function cancelById(string $id, string $cancelledBy, \DateTimeImmutable $now): ?array;

    /** When the identity's open reset takes effect, or null. */
    public function openResetEffectiveAt(string $identityId): ?\DateTimeImmutable;

    /**
     * T-80: if the identity has an open reset whose time has come, deletes the authenticator and every recovery code,
     * marks the reset done and returns its id; otherwise changes nothing and returns null. Locks the reset row.
     */
    public function completeDue(string $identityId, \DateTimeImmutable $now): ?string;

    /**
     * Resets created since $since, newest first, for the staff view.
     *
     * @return list<array{id: string, email: string, staff_id: string, checks: list<string>, reference: string, created_at: \DateTimeImmutable, effective_at: \DateTimeImmutable, cancelled_at: ?\DateTimeImmutable, cancelled_by: ?string, completed_at: ?\DateTimeImmutable}>
     */
    public function recent(\DateTimeImmutable $since): array;
}
