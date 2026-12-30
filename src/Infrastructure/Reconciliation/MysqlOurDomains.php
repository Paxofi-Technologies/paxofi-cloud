<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Reconciliation;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Reconciliation\OurDomains;
use PaxofiCloud\Domain\Reconciliation\Difference;
use PaxofiCloud\Domain\Reconciliation\DifferenceKind;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Domains against the daily reads of migrations 0066 and 0077 (THREAT-MODEL-RECONCILIATION.md RC-5, RC-6). Reads only. */
final readonly class MysqlOurDomains implements OurDomains
{
    private const string EXPIRY = 'COALESCE((SELECT MAX(r.expires_at) FROM domain_renewals r WHERE r.domain_id = d.id), d.expires_at)';
    private const string OURS = 'd.registrar = :registrar AND NOT EXISTS (SELECT 1 FROM domain_transfers_out x WHERE x.domain_id = d.id AND x.left_at IS NOT NULL)';
    /** One more than a comparison lists, so it knows there were more. */
    private const string LIMIT = ' LIMIT 501';

    public function __construct(private Repository $repository)
    {
    }

    public function registrars(): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT a.registrar, s.registrar AS listed, s.completed_at FROM (SELECT registrar FROM domains UNION SELECT registrar FROM registrar_domain_syncs) a
             LEFT JOIN registrar_domain_syncs s ON s.registrar = a.registrar ORDER BY a.registrar',
        );

        return array_map(static fn (array $row): array => [
            'registrar' => Row::string($row, 'registrar'),
            'has_list' => ($row['listed'] ?? null) !== null,
            'list_completed_at' => ($row['completed_at'] ?? null) === null ? null : new \DateTimeImmutable(Row::string($row, 'completed_at'), new \DateTimeZone('UTC')),
        ], $rows);
    }

    public function read(string $registrar, \DateTimeImmutable $readSince, \DateTimeImmutable $now): array
    {
        $since = self::utc($readSince);
        $row = $this->repository->fetchAll(
            'SELECT COUNT(*) AS total, COUNT(IF(d.registered_at < :since AND (s.domain_id IS NULL OR s.read_at < :since2 OR s.unknown_since < :since3), 1, NULL)) AS unread
             FROM domains d LEFT JOIN domain_registry_reads s ON s.domain_id = d.id WHERE ' . self::OURS . ' AND ' . self::EXPIRY . ' >= :now',
            ['since' => $since, 'since2' => $since, 'since3' => $since, 'registrar' => $registrar, 'now' => self::utc($now)],
        )[0];

        return ['all' => Row::int($row, 'total'), 'unread' => Row::int($row, 'unread')];
    }

    public function differences(string $registrar, \DateTimeImmutable $now): array
    {
        $found = [];
        foreach ($this->repository->fetchAll('SELECT d.name FROM domains d JOIN domain_registry_reads s ON s.domain_id = d.id WHERE ' . self::OURS . ' AND s.gone_at IS NOT NULL ORDER BY d.name' . self::LIMIT, ['registrar' => $registrar]) as $row) {
            $found[] = new Difference(DifferenceKind::DomainNotThere, Row::string($row, 'name'), 'a customer has it', 'not in our account');
        }
        // PV-307 decides when a date differs; a renewal since then may have made them equal again.
        foreach ($this->repository->fetchAll(
            'SELECT d.name, DATE(' . self::EXPIRY . ') AS ours, s.registry_expiry AS theirs FROM domains d JOIN domain_registry_reads s ON s.domain_id = d.id
             WHERE ' . self::OURS . ' AND s.gone_at IS NULL AND s.differs_expiry IS NOT NULL AND ABS(DATEDIFF(s.registry_expiry, ' . self::EXPIRY . ')) > 2 ORDER BY d.name' . self::LIMIT,
            ['registrar' => $registrar],
        ) as $row) {
            $found[] = new Difference(DifferenceKind::DomainExpiry, Row::string($row, 'name'), Row::string($row, 'ours'), Row::string($row, 'theirs'));
        }
        // The first list brings the domains of before PaxofiCloud; the Existing domains page has those. A new order gets a day to be booked.
        foreach ($this->repository->fetchAll(
            'SELECT r.name FROM registrar_domains r WHERE r.registrar = :registrar AND r.active = 1 AND r.missing_since IS NULL AND r.hidden_at IS NULL AND r.first_seen_at < :yesterday
               AND r.first_seen_at > (SELECT MIN(f.first_seen_at) FROM registrar_domains f WHERE f.registrar = r.registrar) + INTERVAL 1 DAY
               AND NOT EXISTS (SELECT 1 FROM domains d WHERE d.name = r.name AND d.registrar = r.registrar
                   AND NOT EXISTS (SELECT 1 FROM domain_transfers_out x WHERE x.domain_id = d.id AND x.left_at IS NOT NULL)) ORDER BY r.name' . self::LIMIT,
            ['registrar' => $registrar, 'yesterday' => self::utc($now->modify('-1 day'))],
        ) as $row) {
            $found[] = new Difference(DifferenceKind::DomainNotOurs, Row::string($row, 'name'), 'no customer', 'in our account');
        }

        return $found;
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
