<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Identity;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\MfaResetStore;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL implementation of support-led two-step recovery (migration 0063; THREAT-MODEL-IDENTITY §6.35). */
final readonly class MysqlMfaResetStore implements MfaResetStore
{
    private const string TIME = 'Y-m-d H:i:s.u';
    private const string OPEN = 'cancelled_at IS NULL AND completed_at IS NULL';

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

    public function hasOpenReset(string $identityId): bool
    {
        return $this->repository->fetchAll('SELECT id FROM mfa_resets WHERE identity_id = :id AND ' . self::OPEN . ' LIMIT 1', ['id' => $identityId]) !== [];
    }

    public function schedule(string $id, string $identityId, string $staffId, array $checks, string $reference, string $cancelTokenHash, \DateTimeImmutable $now, \DateTimeImmutable $effectiveAt): void
    {
        $this->connection->execute(
            'INSERT INTO mfa_resets (id, identity_id, staff_id, checks, reference, created_at, effective_at, cancel_token_hash)
             VALUES (:id, :identity, :staff, :checks, :reference, :created, :effective, :token)',
            [
                'id' => $id,
                'identity' => $identityId,
                'staff' => $staffId,
                'checks' => implode(',', $checks),
                'reference' => $reference,
                'created' => self::time($now),
                'effective' => self::time($effectiveAt),
                'token' => $cancelTokenHash,
            ],
        );
    }

    public function cancelByToken(string $cancelTokenHash, \DateTimeImmutable $now): ?array
    {
        $rows = $this->repository->fetchAll(
            'SELECT id, identity_id FROM mfa_resets WHERE cancel_token_hash = :token AND ' . self::OPEN . ' FOR UPDATE',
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
        $rows = $this->repository->fetchAll('SELECT id FROM mfa_resets WHERE identity_id = :id AND ' . self::OPEN . ' FOR UPDATE', ['id' => $identityId]);
        if ($rows === []) {
            return null;
        }
        $this->cancel(Row::string($rows[0], 'id'), $cancelledBy, $now);

        return Row::string($rows[0], 'id');
    }

    public function cancelById(string $id, string $cancelledBy, \DateTimeImmutable $now): ?array
    {
        $rows = $this->repository->fetchAll('SELECT id, identity_id FROM mfa_resets WHERE id = :id AND ' . self::OPEN . ' FOR UPDATE', ['id' => $id]);
        if ($rows === []) {
            return null;
        }
        $this->cancel($id, $cancelledBy, $now);

        return ['id' => $id, 'identity_id' => Row::string($rows[0], 'identity_id')];
    }

    public function openResetEffectiveAt(string $identityId): ?\DateTimeImmutable
    {
        $rows = $this->repository->fetchAll('SELECT effective_at FROM mfa_resets WHERE identity_id = :id AND ' . self::OPEN . ' LIMIT 1', ['id' => $identityId]);

        return $rows === [] ? null : self::parse(Row::string($rows[0], 'effective_at'));
    }

    public function completeDue(string $identityId, \DateTimeImmutable $now): ?string
    {
        $rows = $this->repository->fetchAll(
            'SELECT id FROM mfa_resets WHERE identity_id = :id AND ' . self::OPEN . ' AND effective_at <= :now LIMIT 1 FOR UPDATE',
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
            'SELECT r.id, i.email, r.staff_id, r.checks, r.reference, r.created_at, r.effective_at, r.cancelled_at, r.cancelled_by, r.completed_at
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
                'checks' => $checks === '' ? [] : explode(',', $checks),
                'reference' => Row::string($row, 'reference'),
                'created_at' => self::parse(Row::string($row, 'created_at')),
                'effective_at' => self::parse(Row::string($row, 'effective_at')),
                'cancelled_at' => is_string($row['cancelled_at'] ?? null) ? self::parse($row['cancelled_at']) : null,
                'cancelled_by' => is_string($row['cancelled_by'] ?? null) ? $row['cancelled_by'] : null,
                'completed_at' => is_string($row['completed_at'] ?? null) ? self::parse($row['completed_at']) : null,
            ];
        }

        return $out;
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
