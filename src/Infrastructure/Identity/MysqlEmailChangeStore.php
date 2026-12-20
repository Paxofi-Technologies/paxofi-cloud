<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Identity;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\EmailChangeRecord;
use PaxofiCloud\Application\Contracts\EmailChangeStore;
use PaxofiCloud\Application\Contracts\RecentEmailChanges;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL implementation of the customer email change (migration 0062; THREAT-MODEL-IDENTITY §6.34). */
final readonly class MysqlEmailChangeStore implements EmailChangeStore, RecentEmailChanges
{
    private const string TIME = 'Y-m-d H:i:s.u';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function identityForUpdate(string $identityId): ?array
    {
        $rows = $this->repository->fetchAll(
            'SELECT status, email, full_name FROM identities WHERE id = :id FOR UPDATE',
            ['id' => $identityId],
        );
        if ($rows === []) {
            return null;
        }

        return ['status' => Row::string($rows[0], 'status'), 'email' => Row::string($rows[0], 'email'), 'full_name' => Row::string($rows[0], 'full_name')];
    }

    public function addressUnavailable(string $emailLookup, \DateTimeImmutable $now): bool
    {
        if ($this->repository->fetchAll('SELECT id FROM identities WHERE email_lookup = :lookup', ['lookup' => $emailLookup]) !== []) {
            return true;
        }

        return $this->repository->fetchAll(
            'SELECT id FROM email_changes WHERE old_email_lookup = :lookup AND reverted_at IS NULL AND revert_expires_at > :now LIMIT 1',
            ['lookup' => $emailLookup, 'now' => self::time($now)],
        ) !== [];
    }

    public function undoWindowOpen(string $identityId, \DateTimeImmutable $now): bool
    {
        return $this->repository->fetchAll(
            'SELECT id FROM email_changes WHERE identity_id = :id AND reverted_at IS NULL AND revert_expires_at > :now LIMIT 1',
            ['id' => $identityId, 'now' => self::time($now)],
        ) !== [];
    }

    public function replaceRequest(string $identityId, string $tokenHash, string $newEmail, string $newEmailLookup, \DateTimeImmutable $expiresAt): void
    {
        $this->connection->execute(
            'DELETE FROM email_change_requests WHERE identity_id = :id AND used_at IS NULL',
            ['id' => $identityId],
        );
        $this->connection->execute(
            'INSERT INTO email_change_requests (token_hash, identity_id, new_email, new_email_lookup, expires_at)
             VALUES (:hash, :id, :email, :lookup, :expires)',
            ['hash' => $tokenHash, 'id' => $identityId, 'email' => $newEmail, 'lookup' => $newEmailLookup, 'expires' => self::time($expiresAt)],
        );
    }

    public function consumeRequest(string $tokenHash, \DateTimeImmutable $now): ?array
    {
        // Locks the link and the identity, so a second use of the same link,
        // a suspension or a concurrent undo waits for this transaction.
        $rows = $this->repository->fetchAll(
            'SELECT r.identity_id, r.new_email, r.new_email_lookup FROM email_change_requests r
             JOIN identities i ON i.id = r.identity_id AND i.status = \'active\'
             WHERE r.token_hash = :hash AND r.used_at IS NULL AND r.expires_at > :now FOR UPDATE',
            ['hash' => $tokenHash, 'now' => self::time($now)],
        );
        if ($rows === []) {
            return null;
        }
        $updated = $this->connection->execute(
            'UPDATE email_change_requests SET used_at = :now WHERE token_hash = :hash AND used_at IS NULL',
            ['hash' => $tokenHash, 'now' => self::time($now)],
        );
        if ($updated !== 1) {
            return null;
        }

        return [
            'identity_id' => Row::string($rows[0], 'identity_id'),
            'new_email' => Row::string($rows[0], 'new_email'),
            'new_email_lookup' => Row::string($rows[0], 'new_email_lookup'),
        ];
    }

    public function applyChange(EmailChangeRecord $change): void
    {
        $this->connection->execute(
            'UPDATE identities SET email = :email, email_lookup = :lookup WHERE id = :id AND status = \'active\'',
            ['id' => $change->identityId, 'email' => $change->newEmail, 'lookup' => $change->newEmailLookup],
        );
        $this->connection->execute(
            'INSERT INTO email_changes (id, identity_id, old_email, old_email_lookup, new_email_lookup, changed_at, revert_token_hash, revert_expires_at)
             VALUES (:id, :identity, :old, :old_lookup, :new_lookup, :changed, :hash, :expires)',
            [
                'id' => $change->changeId,
                'identity' => $change->identityId,
                'old' => $change->oldEmail,
                'old_lookup' => $change->oldEmailLookup,
                'new_lookup' => $change->newEmailLookup,
                'changed' => self::time($change->changedAt),
                'hash' => $change->undoTokenHash,
                'expires' => self::time($change->undoExpiresAt),
            ],
        );
        $this->connection->execute(
            'DELETE FROM email_change_requests WHERE identity_id = :id AND used_at IS NULL',
            ['id' => $change->identityId],
        );
    }

    public function consumeUndo(string $tokenHash, \DateTimeImmutable $now): ?array
    {
        // FOR UPDATE on the join locks the change row and the identity row.
        $rows = $this->repository->fetchAll(
            'SELECT c.id, c.identity_id, c.old_email, c.old_email_lookup FROM email_changes c
             JOIN identities i ON i.id = c.identity_id AND i.status = \'active\'
             WHERE c.revert_token_hash = :hash AND c.reverted_at IS NULL AND c.revert_expires_at > :now FOR UPDATE',
            ['hash' => $tokenHash, 'now' => self::time($now)],
        );
        if ($rows === []) {
            return null;
        }

        return [
            'change_id' => Row::string($rows[0], 'id'),
            'identity_id' => Row::string($rows[0], 'identity_id'),
            'old_email' => Row::string($rows[0], 'old_email'),
            'old_email_lookup' => Row::string($rows[0], 'old_email_lookup'),
        ];
    }

    public function addressHeldByAnother(string $emailLookup, string $identityId): bool
    {
        return $this->repository->fetchAll(
            'SELECT id FROM identities WHERE email_lookup = :lookup AND id <> :id',
            ['lookup' => $emailLookup, 'id' => $identityId],
        ) !== [];
    }

    public function applyUndo(string $changeId, string $identityId, string $oldEmail, string $oldEmailLookup, #[\SensitiveParameter] string $passwordHash, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            'UPDATE identities SET email = :email, email_lookup = :lookup, password_hash = :hash WHERE id = :id',
            ['id' => $identityId, 'email' => $oldEmail, 'lookup' => $oldEmailLookup, 'hash' => $passwordHash],
        );
        $this->connection->execute(
            'UPDATE email_changes SET reverted_at = :now WHERE id = :id AND reverted_at IS NULL',
            ['id' => $changeId, 'now' => self::time($now)],
        );
        $this->connection->execute(
            'DELETE FROM email_change_requests WHERE identity_id = :id AND used_at IS NULL',
            ['id' => $identityId],
        );
    }

    public function ownerAddressRecentlyChanged(string $accountId, \DateTimeImmutable $now): bool
    {
        return $this->repository->fetchAll(
            'SELECT c.id FROM account_members m
             JOIN email_changes c ON c.identity_id = m.identity_id
             WHERE m.account_id = :account AND m.role = \'owner\'
               AND c.reverted_at IS NULL AND c.revert_expires_at > :now
             LIMIT 1',
            ['account' => $accountId, 'now' => self::time($now)],
        ) !== [];
    }

    private static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
    }
}
