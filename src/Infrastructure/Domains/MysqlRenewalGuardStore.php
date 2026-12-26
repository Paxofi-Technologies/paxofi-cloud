<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Domains\Existing\RenewalGuardStore;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL renewal guard (migration 0080; THREAT-MODEL-EXISTING-DOMAINS.md ED-23 to ED-28). */
final readonly class MysqlRenewalGuardStore implements RenewalGuardStore
{
    /** ED-25: with a customer here, at this registrar. */
    private const string HERE = 'EXISTS (SELECT 1 FROM domains d WHERE d.name = r.name AND d.registrar = r.registrar
        AND NOT EXISTS (SELECT 1 FROM domain_transfers_out x WHERE x.domain_id = d.id AND x.left_at IS NOT NULL))';
    /** What was paid for here. The date of a domain that came as it was says nothing about who paid. */
    private const string PAID = "EXISTS (SELECT 1 FROM domains d WHERE d.name = r.name AND d.registrar = r.registrar
        AND COALESCE((SELECT MAX(p.expires_at) FROM domain_renewals p WHERE p.domain_id = d.id), CASE WHEN d.source <> 'existing' THEN d.expires_at END) >= DATE_SUB(s.expires_at, INTERVAL 4 DAY))";
    /** E-14: a renewal the customer ordered is still on its way. */
    private const string RUNNING = "EXISTS (SELECT 1 FROM domains d JOIN order_lines l ON l.renews_domain_id = d.id JOIN orders o ON o.id = l.order_id
        WHERE d.name = r.name AND d.registrar = r.registrar AND o.status IN ('paid', 'fraud_review', 'fulfilling'))";

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function due(array $registrars, \DateTimeImmutable $now): ?array
    {
        foreach ($registrars as $registrar) {
            $row = $this->repository->fetchAll(
                'SELECT r.id, r.registrar, r.name, r.renewal_off_by FROM registrar_domains r
                 WHERE r.registrar = :registrar AND r.renews_itself = 1 AND r.gone_at IS NULL AND (r.renewal_off_after IS NULL OR r.renewal_off_after <= :now)
                   AND (r.renewal_off_by IS NOT NULL OR ' . self::HERE . ')
                 ORDER BY r.expires_at, r.id LIMIT 1',
                ['registrar' => $registrar, 'now' => self::utc($now)],
            )[0] ?? null;
            if ($row !== null) {
                return [
                    'id' => Row::string($row, 'id'), 'registrar' => Row::string($row, 'registrar'), 'name' => Row::string($row, 'name'),
                    'asked_by' => is_string($row['renewal_off_by'] ?? null) ? $row['renewal_off_by'] : null,
                ];
            }
        }

        return null;
    }

    public function turnedOff(string $id): void
    {
        $this->connection->execute('UPDATE registrar_domains SET renews_itself = 0, renewal_off_by = NULL, renewal_off_after = NULL, renewal_off_code = NULL WHERE id = :id', ['id' => $id]);
    }

    public function notTurnedOff(string $id, string $code, \DateTimeImmutable $again): void
    {
        $this->connection->execute('UPDATE registrar_domains SET renewal_off_after = :again, renewal_off_code = :code WHERE id = :id', ['again' => self::utc($again), 'code' => $code, 'id' => $id]);
    }

    public function ask(string $id, string $staffId, \DateTimeImmutable $now): bool
    {
        // Asking again after a failure tries at once.
        return $this->connection->execute(
            'UPDATE registrar_domains SET renewal_off_by = :by, renewal_off_after = :now, renewal_off_code = NULL
             WHERE id = :id AND renews_itself = 1 AND gone_at IS NULL AND (renewal_off_by IS NULL OR renewal_off_code IS NOT NULL)',
            ['by' => $staffId, 'now' => self::utc($now), 'id' => $id],
        ) === 1;
    }

    public function decide(\DateTimeImmutable $now): array
    {
        $at = self::utc($now);
        $this->connection->execute(
            "UPDATE registrar_renewals_seen s JOIN registrar_domains r ON r.id = s.registrar_domain_id SET s.state = 'paid' WHERE s.state = 'seen' AND s.decide_at <= :now AND " . self::PAID,
            ['now' => $at],
        );
        $rows = $this->repository->fetchAll(
            "SELECT s.id, r.registrar, r.name, s.expires_before, s.expires_at FROM registrar_renewals_seen s JOIN registrar_domains r ON r.id = s.registrar_domain_id
             WHERE s.state = 'seen' AND s.decide_at <= :now AND NOT " . self::RUNNING . ' ORDER BY s.seen_at, s.id LIMIT 50',
            ['now' => $at],
        );
        $unpaid = [];
        foreach ($rows as $row) {
            // Two workers never tell staff twice.
            if ($this->connection->execute("UPDATE registrar_renewals_seen SET state = 'unpaid' WHERE id = :id AND state = 'seen'", ['id' => Row::string($row, 'id')]) === 1) {
                $unpaid[] = [
                    'id' => Row::string($row, 'id'), 'registrar' => Row::string($row, 'registrar'), 'name' => Row::string($row, 'name'),
                    'expires_before' => self::time(Row::string($row, 'expires_before')), 'expires_at' => self::time(Row::string($row, 'expires_at')),
                ];
            }
        }

        return $unpaid;
    }

    public function closeUnpaid(string $id, string $staffId, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            "UPDATE registrar_renewals_seen SET state = 'closed', closed_at = :at, closed_by = :by WHERE id = :id AND state = 'unpaid'",
            ['at' => self::utc($now), 'by' => $staffId, 'id' => $id],
        ) === 1;
    }

    public function recordCheck(string $registrar, string $staffId, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            'INSERT INTO registrar_domain_syncs (registrar, renewal_checked_at, renewal_checked_by) VALUES (:registrar, :at, :by)
             ON DUPLICATE KEY UPDATE renewal_checked_at = VALUES(renewal_checked_at), renewal_checked_by = VALUES(renewal_checked_by)',
            ['registrar' => $registrar, 'at' => self::utc($now), 'by' => $staffId],
        );
    }

    public function summary(): array
    {
        $summary = [];
        foreach ($this->repository->fetchAll('SELECT registrar, renewal_checked_at FROM registrar_domain_syncs') as $row) {
            $summary[Row::string($row, 'registrar')] = ['on' => 0, 'off' => 0, 'unknown' => 0, 'checked_at' => is_string($row['renewal_checked_at'] ?? null) ? self::time($row['renewal_checked_at']) : null];
        }
        $rows = $this->repository->fetchAll(
            'SELECT registrar, COUNT(*) AS n, COUNT(renews_itself) AS known, COALESCE(SUM(renews_itself), 0) AS renews FROM registrar_domains WHERE gone_at IS NULL GROUP BY registrar',
        );
        foreach ($rows as $row) {
            $registrar = Row::string($row, 'registrar');
            $on = Row::int($row, 'renews');
            $known = Row::int($row, 'known');
            $summary[$registrar] = ['on' => $on, 'off' => $known - $on, 'unknown' => Row::int($row, 'n') - $known, 'checked_at' => $summary[$registrar]['checked_at'] ?? null];
        }

        return $summary;
    }

    public function renewing(int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'id' => Row::string($row, 'id'), 'registrar' => Row::string($row, 'registrar'), 'name' => Row::string($row, 'name'),
            'expires_at' => is_string($row['expires_at'] ?? null) ? self::time($row['expires_at']) : null,
            'with_customer' => Row::int($row, 'here') === 1,
            'turning_off' => ($row['renewal_off_by'] ?? null) !== null || Row::int($row, 'here') === 1,
            'code' => is_string($row['renewal_off_code'] ?? null) ? $row['renewal_off_code'] : null,
        ], $this->repository->fetchAll(
            'SELECT r.id, r.registrar, r.name, r.expires_at, r.renewal_off_by, r.renewal_off_code, ' . self::HERE . ' AS here FROM registrar_domains r
             WHERE r.renews_itself = 1 AND r.gone_at IS NULL ORDER BY r.expires_at, r.name LIMIT ' . max(1, min(500, $limit)),
        ));
    }

    public function unpaid(int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'id' => Row::string($row, 'id'), 'registrar' => Row::string($row, 'registrar'), 'name' => Row::string($row, 'name'),
            'expires_before' => self::time(Row::string($row, 'expires_before')), 'expires_at' => self::time(Row::string($row, 'expires_at')),
            'with_customer' => Row::int($row, 'here') === 1,
        ], $this->repository->fetchAll(
            'SELECT s.id, r.registrar, r.name, s.expires_before, s.expires_at, ' . self::HERE . " AS here
             FROM registrar_renewals_seen s JOIN registrar_domains r ON r.id = s.registrar_domain_id WHERE s.state = 'unpaid' ORDER BY s.seen_at DESC, r.name LIMIT " . max(1, min(500, $limit)),
        ));
    }

    private static function time(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
