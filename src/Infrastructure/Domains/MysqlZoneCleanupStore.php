<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Domains\Dns\Cleanup\DepartedZone;
use PaxofiCloud\Application\Domains\Dns\Cleanup\PaxofiHosts;
use PaxofiCloud\Application\Domains\Dns\Cleanup\ZoneCleanupStore;
use PaxofiCloud\Application\Extensions\ExtensionSettings;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Departed domains and flagged records in MySQL (THREAT-MODEL-PROVISIONING PV-348 to PV-354). */
final readonly class MysqlZoneCleanupStore implements ZoneCleanupStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    /** PV-227: the end of a domain's redemption period, from its extension's settings or the defaults. */
    private const string END_D = 'DATE_ADD(DATE_ADD(d.expires_at, INTERVAL COALESCE(es.grace_days, '
        . ExtensionSettings::DEFAULT_GRACE_DAYS . ') DAY), INTERVAL COALESCE(es.redemption_days, '
        . ExtensionSettings::DEFAULT_REDEMPTION_DAYS . ') DAY)';
    public const string END_O = 'DATE_ADD(DATE_ADD(o.expires_at, INTERVAL COALESCE(oes.grace_days, '
        . ExtensionSettings::DEFAULT_GRACE_DAYS . ') DAY), INTERVAL COALESCE(oes.redemption_days, '
        . ExtensionSettings::DEFAULT_REDEMPTION_DAYS . ') DAY)';
    private const string JOIN_D = " LEFT JOIN domain_extension_settings es ON es.tld = SUBSTRING(d.name, LOCATE('.', d.name) + 1)";
    public const string JOIN_O = " LEFT JOIN domain_extension_settings oes ON oes.tld = SUBSTRING(o.name, LOCATE('.', o.name) + 1)";
    private const string TRANSFERRED_D = 'EXISTS (SELECT 1 FROM domain_transfers_out tx WHERE tx.domain_id = d.id AND tx.left_at IS NOT NULL)';
    public const string TRANSFERRED_O = 'EXISTS (SELECT 1 FROM domain_transfers_out otx WHERE otx.domain_id = o.id AND otx.left_at IS NOT NULL)';
    /** Another live domain of the same name; `o` is that domain. */
    private const string HELD_O = 'EXISTS (SELECT 1 FROM domains o' . self::JOIN_O
        . ' WHERE o.name = d.name AND o.id <> d.id AND NOT ' . self::TRANSFERRED_O . ' AND ' . self::END_O . ' >= ';
    private const string WROTE_O = " AND EXISTS (SELECT 1 FROM dns_changes oc WHERE oc.domain_id = o.id AND oc.state = 'succeeded')";
    /** PV-410: the name's DNS is kept here for a domain registered elsewhere. */
    private const string OUTSIDE = 'EXISTS (SELECT 1 FROM outside_domains x WHERE x.active_name = d.name';
    private const string WROTE_X = " AND EXISTS (SELECT 1 FROM dns_changes xc WHERE xc.domain_id = x.id AND xc.state = 'succeeded')";
    private const int MAX_DUE = 100;
    private const int MAX_RECORDS = 10_000;

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function recordDepartures(\DateTimeImmutable $now): int
    {
        $at = self::time($now);
        $count = $this->connection->execute(
            'INSERT IGNORE INTO dns_zone_departures (domain_id, reason, left_at, found_at)
             SELECT tx.domain_id, \'transferred_out\', tx.left_at, :now FROM domain_transfers_out tx
             WHERE tx.left_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dns_zone_departures z WHERE z.domain_id = tx.domain_id)',
            ['now' => $at],
        );

        return $count + $this->connection->execute(
            'INSERT IGNORE INTO dns_zone_departures (domain_id, reason, left_at, found_at)
             SELECT d.id, \'expired\', ' . self::END_D . ', :now FROM domains d' . self::JOIN_D
            . ' WHERE ' . self::END_D . ' < :now_e AND NOT EXISTS (SELECT 1 FROM dns_zone_departures z WHERE z.domain_id = d.id)',
            ['now' => $at, 'now_e' => $at],
        );
    }

    public function due(\DateTimeImmutable $now, \DateTimeImmutable $checkedBefore, int $limit): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT p.domain_id, d.account_id, d.name, d.simulated, p.left_at,
                    (' . self::TRANSFERRED_D . ' OR ' . self::END_D . ' < :now_s) AS still_left,
                    (' . self::HELD_O . ':now_h) OR ' . self::OUTSIDE . ')) AS name_held,
                    (' . self::HELD_O . ':now_o' . self::WROTE_O . ') OR ' . self::OUTSIDE . self::WROTE_X . ')) AS name_in_use
             FROM dns_zone_departures p
             JOIN domains d ON d.id = p.domain_id' . self::JOIN_D . '
             WHERE p.done_at IS NULL AND (p.checked_at IS NULL OR p.checked_at < :cut)
             ORDER BY p.checked_at IS NOT NULL, p.checked_at, p.left_at, p.domain_id
             LIMIT ' . self::MAX_DUE,
            ['now_s' => self::time($now), 'now_h' => self::time($now), 'now_o' => self::time($now), 'cut' => self::time($checkedBefore)],
        );

        return array_map(self::zone(...), array_slice($rows, 0, max(1, $limit)));
    }

    public function earlierHolders(string $name, bool $simulated, ?string $domainId, \DateTimeImmutable $now): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT d.id AS domain_id, d.account_id, d.name, d.simulated, COALESCE(p.left_at, ' . self::END_D . ') AS left_at,
                    (' . self::TRANSFERRED_D . ' OR ' . self::END_D . ' < :now_s) AS still_left,
                    (:holder_h IS NOT NULL) AS name_held,
                    EXISTS (SELECT 1 FROM dns_changes c WHERE c.domain_id = :holder_c AND c.state = \'succeeded\') AS name_in_use
             FROM domains d' . self::JOIN_D . '
             LEFT JOIN dns_zone_departures p ON p.domain_id = d.id
             WHERE d.name = :name AND d.simulated = :simulated
               AND (:holder_n IS NULL OR (d.id <> :holder_d AND p.domain_id IS NOT NULL AND p.done_at IS NULL))
             ORDER BY d.id',
            ['now_s' => self::time($now), 'holder_h' => $domainId, 'holder_c' => $domainId, 'name' => $name, 'simulated' => $simulated ? 1 : 0,
                'holder_n' => $domainId, 'holder_d' => $domainId],
        );

        return array_map(self::zone(...), $rows);
    }

    public function checked(string $domainId, \DateTimeImmutable $now, string $code): void
    {
        $this->connection->execute(
            'UPDATE dns_zone_departures SET checked_at = :now, last_code = :code WHERE domain_id = :id AND done_at IS NULL',
            ['now' => self::time($now), 'code' => $code, 'id' => $domainId],
        );
    }

    public function finish(string $domainId, \DateTimeImmutable $now, string $outcome): void
    {
        $this->connection->execute(
            'UPDATE dns_zone_departures SET checked_at = :now, done_at = :done, outcome = :outcome WHERE domain_id = :id AND done_at IS NULL',
            ['now' => self::time($now), 'done' => self::time($now), 'outcome' => $outcome, 'id' => $domainId],
        );
    }

    public function recordsNamingUs(int $limit): array
    {
        $ours = [];
        foreach (PaxofiHosts::SUFFIXES as $i => $suffix) {
            $ours['ours' . $i] = '%' . $suffix;
        }
        $rows = $this->repository->fetchAll(
            'SELECT r.id, r.domain_id, r.account_id, r.name, r.type, r.ttl, r.content FROM dns_records r
             WHERE r.type IN (\'CNAME\', \'MX\', \'SRV\') AND (r.content LIKE :' . implode(' OR r.content LIKE :', array_keys($ours)) . ')
               AND NOT EXISTS (SELECT 1 FROM dns_zone_departures z WHERE z.domain_id = r.domain_id)
             ORDER BY r.id LIMIT ' . self::MAX_RECORDS,
            $ours,
        );
        $records = [];
        foreach (array_slice($rows, 0, max(1, $limit)) as $row) {
            $records[] = [
                'id' => Row::string($row, 'id'),
                'domain_id' => Row::string($row, 'domain_id'),
                'account_id' => Row::string($row, 'account_id'),
                'record' => DnsRecord::stored(Row::string($row, 'name'), Row::string($row, 'type'), Row::int($row, 'ttl'), Row::string($row, 'content')),
            ];
        }

        return $records;
    }

    public function replaceFlags(array $flags, \DateTimeImmutable $now): array
    {
        $existing = [];
        foreach ($this->repository->fetchAll('SELECT record_id FROM dns_record_flags') as $row) {
            $existing[Row::string($row, 'record_id')] = true;
        }
        foreach (array_keys($existing) as $recordId) {
            if (!isset($flags[$recordId])) {
                $this->connection->execute('DELETE FROM dns_record_flags WHERE record_id = :id', ['id' => $recordId]);
            }
        }
        $added = [];
        foreach ($flags as $recordId => $flag) {
            if (isset($existing[$recordId])) {
                continue;
            }
            $this->connection->execute(
                'INSERT IGNORE INTO dns_record_flags (record_id, domain_id, account_id, reason, flagged_at) VALUES (:id, :domain, :account, :reason, :now)',
                ['id' => $recordId, 'domain' => $flag['domain_id'], 'account' => $flag['account_id'], 'reason' => 'unused_paxofi_host', 'now' => self::time($now)],
            );
            $added[] = (string) $recordId;
        }

        return $added;
    }

    /** @param array<string, mixed> $row */
    private static function zone(array $row): DepartedZone
    {
        return new DepartedZone(
            Row::string($row, 'domain_id'),
            Row::string($row, 'account_id'),
            Row::string($row, 'name'),
            Row::int($row, 'simulated') === 1,
            new \DateTimeImmutable(Row::string($row, 'left_at'), new \DateTimeZone('UTC')),
            Row::int($row, 'still_left') === 1,
            Row::int($row, 'name_in_use') === 1,
            Row::int($row, 'name_held') === 1,
        );
    }

    private static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
