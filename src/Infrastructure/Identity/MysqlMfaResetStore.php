<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Identity;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\MfaResetStore;
use PaxofiCloud\Application\Contracts\RecentRecoveries;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL implementation of support-led two-step recovery (migrations 0063, 0071; THREAT-MODEL-IDENTITY §6.35). */
final readonly class MysqlMfaResetStore implements MfaResetStore, RecentRecoveries
{
    private const string TIME = 'Y-m-d H:i:s.u';
    private const string OPEN = 'cancelled_at IS NULL AND completed_at IS NULL';
    /** T-81: only an approved reset has a wait, a cancel link and an effect. */
    private const string APPROVED = self::OPEN . ' AND approved_at IS NOT NULL';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function customerWithMfaForUpdate(string $emailLookup): ?array
    {
        $rows = $this->repository->fetchAll(
            'SELECT i.id, i.email, i.full_name, m.account_id
             FROM identities i
             JOIN account_members m ON m.identity_id = i.id AND m.role = \'owner\'
             JOIN accounts a ON a.id = m.account_id AND a.type = \'personal\'
             JOIN identity_totp t ON t.identity_id = i.id AND t.confirmed_at IS NOT NULL
             WHERE i.email_lookup = :lookup AND i.status = \'active\'
             LIMIT 1
             FOR UPDATE',
            ['lookup' => $emailLookup],
        );
        if ($rows === []) {
            return null;
        }

        return [
            'id' => Row::string($rows[0], 'id'),
            'account_id' => Row::string($rows[0], 'account_id'),
            'email' => Row::string($rows[0], 'email'),
            'full_name' => Row::string($rows[0], 'full_name'),
        ];
    }

    public function hasOpenReset(string $identityId, \DateTimeImmutable $requestCutoff): bool
    {
        return $this->repository->fetchAll(
            'SELECT id FROM mfa_resets WHERE identity_id = :id AND ' . self::OPEN . ' AND (approved_at IS NOT NULL OR created_at > :cutoff) LIMIT 1',
            ['id' => $identityId, 'cutoff' => self::time($requestCutoff)],
        ) !== [];
    }

    public function request(string $id, string $identityId, string $staffId, array $checks, string $reference, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            'INSERT INTO mfa_resets (id, identity_id, staff_id, checks, reference, created_at)
             VALUES (:id, :identity, :staff, :checks, :reference, :created)',
            [
                'id' => $id,
                'identity' => $identityId,
                'staff' => $staffId,
                'checks' => implode(',', $checks),
                'reference' => $reference,
                'created' => self::time($now),
            ],
        );
    }

    public function awaitingApprovalForUpdate(string $id, \DateTimeImmutable $requestCutoff): ?array
    {
        $rows = $this->repository->fetchAll(
            'SELECT r.id, r.staff_id, i.id AS identity_id, m.account_id, i.email, i.full_name
             FROM mfa_resets r
             JOIN identities i ON i.id = r.identity_id AND i.status = \'active\'
             JOIN account_members m ON m.identity_id = i.id AND m.role = \'owner\'
             JOIN accounts a ON a.id = m.account_id AND a.type = \'personal\'
             JOIN identity_totp t ON t.identity_id = i.id AND t.confirmed_at IS NOT NULL
             WHERE r.id = :id AND r.cancelled_at IS NULL AND r.completed_at IS NULL AND r.approved_at IS NULL AND r.created_at > :cutoff
             LIMIT 1
             FOR UPDATE',
            ['id' => $id, 'cutoff' => self::time($requestCutoff)],
        );
        if ($rows === []) {
            return null;
        }

        return [
            'id' => Row::string($rows[0], 'id'),
            'staff_id' => Row::string($rows[0], 'staff_id'),
            'identity_id' => Row::string($rows[0], 'identity_id'),
            'account_id' => Row::string($rows[0], 'account_id'),
            'email' => Row::string($rows[0], 'email'),
            'full_name' => Row::string($rows[0], 'full_name'),
        ];
    }

    public function approve(string $id, string $approverId, string $cancelTokenHash, \DateTimeImmutable $now, \DateTimeImmutable $effectiveAt): void
    {
        $this->connection->execute(
            'UPDATE mfa_resets SET approved_by = :approver, approved_at = :now, effective_at = :effective, cancel_token_hash = :token
             WHERE id = :id AND approved_at IS NULL',
            [
                'id' => $id,
                'approver' => $approverId,
                'now' => self::time($now),
                'effective' => self::time($effectiveAt),
                'token' => $cancelTokenHash,
            ],
        );
    }

    public function cancelByToken(string $cancelTokenHash, \DateTimeImmutable $now): ?array
    {
        $rows = $this->repository->fetchAll(
            'SELECT id, identity_id FROM mfa_resets WHERE cancel_token_hash = :token AND ' . self::APPROVED . ' FOR UPDATE',
            ['token' => $cancelTokenHash],
        );
        if ($rows === []) {
            return null;
        }
        $this->cancel(Row::string($rows[0], 'id'), 'customer', $now);

        return ['id' => Row::string($rows[0], 'id'), 'identity_id' => Row::string($rows[0], 'identity_id')];
    }

    public function cancelForIdentity(string $identityId, string $cancelledBy, \DateTimeImmutable $now): ?string
    {
        $rows = $this->repository->fetchAll('SELECT id FROM mfa_resets WHERE identity_id = :id AND ' . self::APPROVED . ' FOR UPDATE', ['id' => $identityId]);
        if ($rows === []) {
            return null;
        }
        $this->cancel(Row::string($rows[0], 'id'), $cancelledBy, $now);

        return Row::string($rows[0], 'id');
    }

    public function cancelById(string $id, string $cancelledBy, \DateTimeImmutable $now): ?array
    {
        $rows = $this->repository->fetchAll('SELECT id, identity_id, approved_at FROM mfa_resets WHERE id = :id AND ' . self::OPEN . ' FOR UPDATE', ['id' => $id]);
        if ($rows === []) {
            return null;
        }
        $this->cancel($id, $cancelledBy, $now);

        return ['id' => $id, 'identity_id' => Row::string($rows[0], 'identity_id'), 'approved' => is_string($rows[0]['approved_at'] ?? null)];
    }

    public function openResetEffectiveAt(string $identityId): ?\DateTimeImmutable
    {
        $rows = $this->repository->fetchAll('SELECT effective_at FROM mfa_resets WHERE identity_id = :id AND ' . self::APPROVED . ' LIMIT 1', ['id' => $identityId]);

        return $rows === [] ? null : self::parse(Row::string($rows[0], 'effective_at'));
    }

    public function completeDue(string $identityId, \DateTimeImmutable $now): ?string
    {
        $rows = $this->repository->fetchAll(
            'SELECT id FROM mfa_resets WHERE identity_id = :id AND ' . self::APPROVED . ' AND effective_at <= :now LIMIT 1 FOR UPDATE',
            ['id' => $identityId, 'now' => self::time($now)],
        );
        if ($rows === []) {
            return null;
        }
        $id = Row::string($rows[0], 'id');
        $this->connection->execute('DELETE FROM identity_recovery_codes WHERE identity_id = :id', ['id' => $identityId]);
        $this->connection->execute('DELETE FROM identity_totp WHERE identity_id = :id', ['id' => $identityId]);
        $this->connection->execute('UPDATE mfa_resets SET completed_at = :now WHERE id = :id', ['id' => $id, 'now' => self::time($now)]);

        return $id;
    }

    public function recent(\DateTimeImmutable $since): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT r.id, i.email, r.staff_id, r.approved_by, r.checks, r.reference, r.created_at, r.approved_at, r.effective_at, r.cancelled_at, r.cancelled_by, r.completed_at
             FROM mfa_resets r JOIN identities i ON i.id = r.identity_id
             WHERE r.created_at >= :since
             ORDER BY r.created_at DESC
             LIMIT 200',
            ['since' => self::time($since)],
        );
        $out = [];
        foreach ($rows as $row) {
            $checks = Row::string($row, 'checks');
            $out[] = [
                'id' => Row::string($row, 'id'),
                'email' => Row::string($row, 'email'),
                'staff_id' => Row::string($row, 'staff_id'),
                'approved_by' => is_string($row['approved_by'] ?? null) ? $row['approved_by'] : null,
                'checks' => $checks === '' ? [] : explode(',', $checks),
                'reference' => Row::string($row, 'reference'),
                'created_at' => self::parse(Row::string($row, 'created_at')),
                'approved_at' => is_string($row['approved_at'] ?? null) ? self::parse($row['approved_at']) : null,
                'effective_at' => is_string($row['effective_at'] ?? null) ? self::parse($row['effective_at']) : null,
                'cancelled_at' => is_string($row['cancelled_at'] ?? null) ? self::parse($row['cancelled_at']) : null,
                'cancelled_by' => is_string($row['cancelled_by'] ?? null) ? $row['cancelled_by'] : null,
                'completed_at' => is_string($row['completed_at'] ?? null) ? self::parse($row['completed_at']) : null,
            ];
        }

        return $out;
    }

    public function ownerRecentlyRecovered(string $accountId, \DateTimeImmutable $now): bool
    {
        return $this->repository->fetchAll(
            'SELECT r.id FROM account_members m
             JOIN mfa_resets r ON r.identity_id = m.identity_id
             WHERE m.account_id = :account AND m.role = \'owner\' AND r.completed_at > :since
             LIMIT 1',
            ['account' => $accountId, 'since' => self::time($now->modify('-' . RecentRecoveries::HOLD_SECONDS . ' seconds'))],
        ) !== [];
    }

    private function cancel(string $id, string $cancelledBy, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            'UPDATE mfa_resets SET cancelled_at = :now, cancelled_by = :by WHERE id = :id',
            ['id' => $id, 'by' => $cancelledBy, 'now' => self::time($now)],
        );
    }

    private static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
    }

    private static function parse(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
}
