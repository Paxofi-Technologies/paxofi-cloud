<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/**
 * Support-led two-step recovery (migrations 0063 and 0071; THREAT-MODEL-IDENTITY §6.35).
 * A reset is requested by one member of staff and approved by another (T-81); only approval
 * starts the wait and creates the cancel link. Every write runs inside the caller's transaction.
 */
interface MfaResetStore
{
    /**
     * The active customer with that sign-in lookup whose two-step verification is on, locked; null otherwise (T-78).
     *
     * @return array{id: string, account_id: string, email: string, full_name: string}|null
     */
    public function customerWithMfaForUpdate(string $emailLookup): ?array;

    /** An approved reset still open, or a request made after $requestCutoff still awaiting approval. */
    public function hasOpenReset(string $identityId, \DateTimeImmutable $requestCutoff): bool;

    /** @param list<string> $checks */
    public function request(string $id, string $identityId, string $staffId, array $checks, string $reference, \DateTimeImmutable $now): void;

    /**
     * A request awaiting approval, made after $requestCutoff, for a customer who is still active with two-step on; locked.
     *
     * @return array{id: string, staff_id: string, identity_id: string, account_id: string, email: string, full_name: string}|null
     */
    public function awaitingApprovalForUpdate(string $id, \DateTimeImmutable $requestCutoff): ?array;

    public function approve(string $id, string $approverId, string $cancelTokenHash, \DateTimeImmutable $now, \DateTimeImmutable $effectiveAt): void;

    /**
     * The customer's cancel link: the open approved reset with that token, cancelled.
     *
     * @return array{id: string, identity_id: string}|null
     */
    public function cancelByToken(string $cancelTokenHash, \DateTimeImmutable $now): ?array;

    /** The customer's open approved reset, cancelled; its id, or null. */
    public function cancelForIdentity(string $identityId, string $cancelledBy, \DateTimeImmutable $now): ?string;

    /**
     * Staff: an open reset or request by id, cancelled. `approved` says whether the customer was ever told.
     *
     * @return array{id: string, identity_id: string, approved: bool}|null
     */
    public function cancelById(string $id, string $cancelledBy, \DateTimeImmutable $now): ?array;

    /** When the customer's open approved reset takes effect, if there is one. */
    public function openResetEffectiveAt(string $identityId): ?\DateTimeImmutable;

    /**
     * Applies a due, open, approved reset (T-80): deletes the authenticator and recovery codes and marks it done.
     * Returns its id, or null when none is due.
     */
    public function completeDue(string $identityId, \DateTimeImmutable $now): ?string;

    /**
     * @return list<array{id: string, email: string, staff_id: string, approved_by: ?string, checks: list<string>, reference: string, created_at: \DateTimeImmutable, approved_at: ?\DateTimeImmutable, effective_at: ?\DateTimeImmutable, cancelled_at: ?\DateTimeImmutable, cancelled_by: ?string, completed_at: ?\DateTimeImmutable}>
     */
    public function recent(\DateTimeImmutable $since): array;
}
