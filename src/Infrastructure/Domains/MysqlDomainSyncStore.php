<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Domains\Sync\DomainSyncStore;
use PaxofiCloud\Application\Domains\Sync\RegistryRead;
use PaxofiCloud\Application\Domains\Sync\SyncDomain;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * The daily sync's reads and its one row per domain (THREAT-MODEL-PROVISIONING.md
 * PV-303, PV-304). Our expiry is the latest renewal's, or the registration's.
 * A domain wants its registrant verification read (PV-331) unless it is .ng
 * or a read since the registrar's 15 days last started found it confirmed.
 */
final readonly class MysqlDomainSyncStore implements DomainSyncStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    private const string EXPIRY = 'COALESCE((SELECT MAX(r.expires_at) FROM domain_renewals r WHERE r.domain_id = d.id), d.expires_at)';
    private const string NOT_LEFT = 'NOT EXISTS (SELECT 1 FROM domain_transfers_out x WHERE x.domain_id = d.id AND x.left_at IS NOT NULL)';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function due(array $keys, \DateTimeImmutable $readBefore, \DateTimeImmutable $goneReadBefore, \DateTimeImmutable $expiredBefore, int $limit): array
    {
        $kinds = [];
        $params = [
            'read_before' => self::utc($readBefore),
            'gone_before' => self::utc($goneReadBefore),
            'expired_before' => self::utc($expiredBefore),
        ];
        foreach ($keys as $i => $key) {
            [$kind, $registrar] = array_pad(explode(':', $key, 2), 2, '');
            $kinds[] = "(d.registrar = :r{$i} AND d.simulated = :s{$i})";
            $params['r' . $i] = $registrar;
            $params['s' . $i] = $kind === 'simulated' ? 1 : 0;
        }
        if ($kinds === []) {
            return [];
        }
        $rows = $this->repository->fetchAll(
            'SELECT d.id, d.account_id, d.name, d.registrar, d.simulated, ' . self::EXPIRY . ' AS expires_at,
                    s.read_at, s.code, s.registry_expiry, s.missing_since, s.gone_at, s.differs_expiry, s.differs_told_expiry, s.unknown_since,
                    s.verification_read_at, s.verified, s.verified_at,
                    CASE WHEN d.name LIKE \'%.ng\' OR ' . MysqlVerificationReminderStore::CONFIRMED . ' THEN 0 ELSE 1 END AS wants_verification
             FROM domains d
             LEFT JOIN domain_registry_reads s ON s.domain_id = d.id
             WHERE (' . implode(' OR ', $kinds) . ') AND ' . self::NOT_LEFT . '
               AND ' . self::EXPIRY . ' >= :expired_before
               AND (s.domain_id IS NULL
                    OR (s.gone_at IS NULL AND s.read_at < :read_before)
                    OR (s.gone_at IS NOT NULL AND s.read_at < :gone_before))
             ORDER BY s.read_at IS NOT NULL, s.read_at, d.id
             LIMIT ' . max(1, min(200, $limit)),
            $params,
        );

        return array_map(static function (array $row): SyncDomain {
            $id = Row::string($row, 'id');
            $readAt = self::time($row, 'read_at');
            $last = $readAt === null ? null : new RegistryRead(
                $id,
                $readAt,
                Row::string($row, 'code'),
                self::time($row, 'registry_expiry'),
                self::time($row, 'missing_since'),
                self::time($row, 'gone_at'),
                self::time($row, 'differs_expiry'),
                self::time($row, 'differs_told_expiry'),
                self::time($row, 'unknown_since'),
                self::time($row, 'verification_read_at'),
                ($row['verified'] ?? null) === null ? null : Row::int($row, 'verified') === 1,
                self::time($row, 'verified_at'),
            );

            return new SyncDomain(
                $id,
                Row::string($row, 'account_id'),
                Row::string($row, 'name'),
                Row::string($row, 'registrar'),
                Row::int($row, 'simulated') === 1,
                self::time($row, 'expires_at') ?? throw new \UnexpectedValueException('A domain has no expiry.'),
                $last,
                Row::int($row, 'wants_verification') === 1,
            );
        }, $rows);
    }

    public function save(RegistryRead $read): void
    {
        $this->connection->execute(
            'INSERT INTO domain_registry_reads (domain_id, read_at, code, registry_expiry, missing_since, gone_at, differs_expiry, differs_told_expiry, unknown_since,
                verification_read_at, verified, verified_at)
             VALUES (:domain_id, :read_at, :code, :registry_expiry, :missing_since, :gone_at, :differs_expiry, :differs_told_expiry, :unknown_since,
                :verification_read_at, :verified, :verified_at)
             ON DUPLICATE KEY UPDATE read_at = VALUES(read_at), code = VALUES(code), registry_expiry = VALUES(registry_expiry),
                missing_since = VALUES(missing_since), gone_at = VALUES(gone_at), differs_expiry = VALUES(differs_expiry),
                differs_told_expiry = VALUES(differs_told_expiry), unknown_since = VALUES(unknown_since),
                verification_read_at = VALUES(verification_read_at), verified = VALUES(verified), verified_at = VALUES(verified_at)',
            [
                'domain_id' => $read->domainId,
                'read_at' => self::utc($read->readAt),
                'code' => $read->code,
                'registry_expiry' => self::date($read->registryExpiry),
                'missing_since' => $read->missingSince === null ? null : self::utc($read->missingSince),
                'gone_at' => $read->goneAt === null ? null : self::utc($read->goneAt),
                'differs_expiry' => self::date($read->differsExpiry),
                'differs_told_expiry' => self::date($read->differsToldExpiry),
                'unknown_since' => $read->unknownSince === null ? null : self::utc($read->unknownSince),
                'verification_read_at' => $read->verificationReadAt === null ? null : self::utc($read->verificationReadAt),
                'verified' => $read->verified === null ? null : ($read->verified ? 1 : 0),
                'verified_at' => $read->verifiedAt === null ? null : self::utc($read->verifiedAt),
            ],
        );
    }

    /** @param array<string, mixed> $row */
    private static function time(array $row, string $column): ?\DateTimeImmutable
    {
        $value = $row[$column] ?? null;

        return is_string($value) && $value !== '' ? new \DateTimeImmutable($value, new \DateTimeZone('UTC')) : null;
    }

    private static function date(?\DateTimeImmutable $at): ?string
    {
        return $at?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
