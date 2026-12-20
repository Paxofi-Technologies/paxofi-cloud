<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\EmailChangeRecord;
use PaxofiCloud\Application\Contracts\EmailChangeStore;
use PaxofiCloud\Application\Contracts\RecentEmailChanges;

/**
 * Mirrors MysqlEmailChangeStore's rules in memory over an InMemoryIdentityStore
 * (EmailChangeIntegrationTest proves the SQL). Completed changes also become
 * reservations in the identity store, as the shared table does in MySQL.
 */
final class InMemoryEmailChangeStore implements EmailChangeStore, RecentEmailChanges
{
    /** @var array<string, array{identity_id: string, new_email: string, new_email_lookup: string, expires_at: \DateTimeImmutable, used_at: ?\DateTimeImmutable}> */
    public array $requests = [];
    /** @var array<string, array{id: string, identity_id: string, old_email: string, old_email_lookup: string, new_email_lookup: string, changed_at: \DateTimeImmutable, revert_hash: string, revert_expires_at: \DateTimeImmutable, reverted_at: ?\DateTimeImmutable}> */
    public array $changes = [];
    /** @var array<string, string> account id => owner identity id */
    public array $owners = [];

    public function __construct(public InMemoryIdentityStore $identities)
    {
    }

    public function identityForUpdate(string $identityId): ?array
    {
        $identity = $this->identities->identities[$identityId] ?? null;

        return $identity === null ? null : ['status' => $identity['status'], 'email' => $identity['email'], 'full_name' => $identity['full_name']];
    }

    public function addressUnavailable(string $emailLookup, \DateTimeImmutable $now): bool
    {
        foreach ($this->identities->identities as $identity) {
            if ($identity['lookup'] === $emailLookup) {
                return true;
            }
        }

        return $this->identities->reservedBy($emailLookup, $now) !== null;
    }

    public function undoWindowOpen(string $identityId, \DateTimeImmutable $now): bool
    {
        foreach ($this->changes as $change) {
            if ($change['identity_id'] === $identityId && $change['reverted_at'] === null && $change['revert_expires_at'] > $now) {
                return true;
            }
        }

        return false;
    }

    public function replaceRequest(string $identityId, string $tokenHash, string $newEmail, string $newEmailLookup, \DateTimeImmutable $expiresAt): void
    {
        $this->dropUnusedRequests($identityId);
        $this->requests[$tokenHash] = ['identity_id' => $identityId, 'new_email' => $newEmail, 'new_email_lookup' => $newEmailLookup, 'expires_at' => $expiresAt, 'used_at' => null];
    }

    public function consumeRequest(string $tokenHash, \DateTimeImmutable $now): ?array
    {
        $request = $this->requests[$tokenHash] ?? null;
        if ($request === null || $request['used_at'] !== null || $request['expires_at'] <= $now
            || ($this->identities->identities[$request['identity_id']]['status'] ?? null) !== 'active') {
            return null;
        }
        $this->requests[$tokenHash]['used_at'] = $now;

        return ['identity_id' => $request['identity_id'], 'new_email' => $request['new_email'], 'new_email_lookup' => $request['new_email_lookup']];
    }

    public function applyChange(EmailChangeRecord $change): void
    {
        foreach ($this->identities->identities as $id => $identity) {
            if ($id !== $change->identityId && $identity['lookup'] === $change->newEmailLookup) {
                throw new \PDOException('Duplicate entry for uq_identities_email_lookup', 23000);
            }
        }
        $row = $this->identities->identities[$change->identityId] ?? throw new \LogicException('Unknown identity.');
        $row['email'] = $change->newEmail;
        $row['lookup'] = $change->newEmailLookup;
        $this->identities->identities[$change->identityId] = $row;
        $this->changes[$change->changeId] = [
            'id' => $change->changeId,
            'identity_id' => $change->identityId,
            'old_email' => $change->oldEmail,
            'old_email_lookup' => $change->oldEmailLookup,
            'new_email_lookup' => $change->newEmailLookup,
            'changed_at' => $change->changedAt,
            'revert_hash' => $change->undoTokenHash,
            'revert_expires_at' => $change->undoExpiresAt,
            'reverted_at' => null,
        ];
        $this->identities->reservations[$change->oldEmailLookup] = ['identity_id' => $change->identityId, 'until' => $change->undoExpiresAt];
        $this->dropUnusedRequests($change->identityId);
    }

    public function consumeUndo(string $tokenHash, \DateTimeImmutable $now): ?array
    {
        foreach ($this->changes as $change) {
            if ($change['revert_hash'] === $tokenHash && $change['reverted_at'] === null && $change['revert_expires_at'] > $now
                && ($this->identities->identities[$change['identity_id']]['status'] ?? null) === 'active') {
                return ['change_id' => $change['id'], 'identity_id' => $change['identity_id'], 'old_email' => $change['old_email'], 'old_email_lookup' => $change['old_email_lookup']];
            }
        }

        return null;
    }

    public function addressHeldByAnother(string $emailLookup, string $identityId): bool
    {
        foreach ($this->identities->identities as $id => $identity) {
            if ($id !== $identityId && $identity['lookup'] === $emailLookup) {
                return true;
            }
        }

        return false;
    }

    public function applyUndo(string $changeId, string $identityId, string $oldEmail, string $oldEmailLookup, string $passwordHash, \DateTimeImmutable $now): void
    {
        $row = $this->identities->identities[$identityId] ?? throw new \LogicException('Unknown identity.');
        $row['email'] = $oldEmail;
        $row['lookup'] = $oldEmailLookup;
        $row['password_hash'] = $passwordHash;
        $this->identities->identities[$identityId] = $row;
        $this->changes[$changeId]['reverted_at'] = $now;
        unset($this->identities->reservations[$oldEmailLookup]);
        $this->dropUnusedRequests($identityId);
    }

    public function ownerAddressRecentlyChanged(string $accountId, \DateTimeImmutable $now): bool
    {
        $owner = $this->owners[$accountId] ?? null;

        return $owner !== null && $this->undoWindowOpen($owner, $now);
    }

    private function dropUnusedRequests(string $identityId): void
    {
        foreach ($this->requests as $hash => $request) {
            if ($request['identity_id'] === $identityId && $request['used_at'] === null) {
                unset($this->requests[$hash]);
            }
        }
    }
}
