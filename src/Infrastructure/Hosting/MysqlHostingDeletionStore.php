<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\HostingDeletionStore;
use PaxofiCloud\Application\Hosting\HostingDeletion;
use PaxofiCloud\Domain\Hosting\EndedHosting;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL approvals of deletions (migration 0091; THREAT-MODEL-HOSTING.md HO-83 to HO-91). */
final readonly class MysqlHostingDeletionStore implements HostingDeletionStore
{
    /** HO-82 to HO-86: over, 14 days kept, warned 3 days ago, not held, not coming back, and no renewal invoice open or being paid. */
    private const string DUE = "cl.closed_at IS NULL AND cl.kept_until <= :now AND cl.noticed_at IS NOT NULL AND cl.noticed_at <= :told AND s.state = 'terminated' AND s.removed_at IS NULL
        AND NOT " . MysqlHostingClosureStore::HELD . "
        AND (cl.comeback_renewal_id IS NULL OR " . MysqlHostingClosureStore::COMEBACK . " = 'lapsed')
        AND NOT EXISTS (SELECT 1 FROM hosting_renewals dr LEFT JOIN orders ro ON ro.id = dr.order_id WHERE dr.service_id = s.id
            AND (dr.state = 'making' OR (dr.state = 'invoiced' AND ro.status NOT IN ('cancelled', 'expired', 'failed'))))
        AND NOT EXISTS (SELECT 1 FROM hosting_renewals pr JOIN invoices pi ON pi.order_id = pr.order_id JOIN payment_attempts pa ON pa.invoice_id = pi.id
            WHERE pr.service_id = s.id AND pa.state IN ('initiated', 'pending', 'unknown'))";
    private const string READY = self::DUE . ' AND NOT EXISTS (SELECT 1 FROM hosting_deletions hd WHERE hd.open_closure = cl.id)';
    private const string DELETION = "SELECT d.id AS deletion_id, d.approved_by, d.sent_at, " . HostingTermRow::COLUMNS . ",
            (SELECT CASE WHEN COUNT(*) = COUNT(x.suspended_at) THEN MAX(x.suspended_at) END FROM hosting_suspensions x WHERE x.service_id = s.id AND x.closed_at IS NULL) AS suspended_at,
            EXISTS (SELECT 1 FROM hosting_service_readings r WHERE r.service_id = s.id AND r.dns = 'here') AS points_here
        FROM hosting_deletions d JOIN hosting_closures cl ON cl.id = d.closure_id JOIN hosting_services s ON s.id = cl.service_id";
    private const string OWN_STOP_SQL = 'EXISTS (SELECT 1 FROM hosting_suspensions x WHERE x.service_id = s.id AND x.opened_by = :staff)';

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function ready(string $staffId, \DateTimeImmutable $now, int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'service_id' => Row::string($row, 'id'),
            'domain' => Row::string($row, 'domain'),
            'plan' => Row::string($row, 'plan'),
            'server' => Row::string($row, 'server'),
            'ended_at' => HostingTermRow::time($row, 'ended_at'),
            'kept_until' => HostingTermRow::time($row, 'kept_until'),
            'noticed_at' => HostingTermRow::time($row, 'noticed_at'),
            'backup_on' => self::maybe($row, 'backup_on'),
            'last_code' => is_string($row['last_code'] ?? null) ? $row['last_code'] : null,
            'own_stop' => Row::int($row, 'own_stop') === 1,
        ], $this->repository->fetchAll(
            'SELECT s.id, s.domain, p.name AS plan, v.name AS server, cl.ended_at, cl.kept_until, cl.noticed_at, cl.backup_on, ' . self::OWN_STOP_SQL . ' AS own_stop,
                (SELECT ld.code FROM hosting_deletions ld WHERE ld.closure_id = cl.id AND ld.state = \'staff\' ORDER BY ld.state_changed_at DESC, ld.id LIMIT 1) AS last_code
             FROM hosting_closures cl JOIN hosting_services s ON s.id = cl.service_id JOIN catalogue_plans p ON p.id = s.plan_id JOIN hosting_servers v ON v.id = s.server_id
             WHERE ' . self::READY . ' ORDER BY cl.kept_until, cl.id LIMIT ' . max(1, min(500, $limit)),
            ['staff' => $staffId] + self::times($now),
        ));
    }

    public function approvedSince(\DateTimeImmutable $from): int
    {
        return Row::int($this->repository->fetchAll('SELECT COUNT(*) AS n FROM hosting_deletions WHERE approved_at >= :from', ['from' => self::utc($from)])[0] ?? [], 'n');
    }

    public function approve(array $serviceIds, string $staffId, \DateTimeImmutable $now, \DateTimeImmutable $dayStart, int $perDay): string
    {
        // Always in the same order, so two approvals at once cannot wait for each other.
        sort($serviceIds);

        /** @var self::DONE|self::CHANGED|self::OWN_STOP|self::DAILY_LIMIT */
        return $this->transactions->transaction(function () use ($serviceIds, $staffId, $now, $dayStart, $perDay): string {
            $closures = [];
            foreach ($serviceIds as $id) {
                // The same row a hold and a return lock or change.
                $row = $this->repository->fetchAll(
                    'SELECT cl.id, ' . self::OWN_STOP_SQL . ' AS own_stop FROM hosting_closures cl JOIN hosting_services s ON s.id = cl.service_id WHERE s.id = :id AND ' . self::READY . ' FOR UPDATE',
                    ['id' => $id, 'staff' => $staffId] + self::times($now),
                )[0] ?? null;
                if ($row === null || Row::int($row, 'own_stop') === 1) {
                    return $row === null ? self::CHANGED : self::OWN_STOP;
                }
                $closures[] = Row::string($row, 'id');
            }
            if ($this->approvedSince($dayStart) + count($closures) > $perDay) {
                return self::DAILY_LIMIT;
            }
            foreach ($closures as $closure) {
                $this->connection->execute(
                    "INSERT INTO hosting_deletions (id, closure_id, approved_at, approved_by, state, state_changed_at) VALUES (:id, :closure, :at, :staff, 'approved', :changed)",
                    ['id' => bin2hex(random_bytes(16)), 'closure' => $closure, 'at' => self::utc($now), 'staff' => $staffId, 'changed' => self::utc($now)],
                );
            }

            return self::DONE;
        });
    }

    public function recent(int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'domain' => Row::string($row, 'domain'),
            'state' => Row::string($row, 'state'),
            'approved_at' => HostingTermRow::time($row, 'approved_at'),
            'approved_by' => is_string($row['full_name'] ?? null) ? $row['full_name'] : null,
            'changed_at' => HostingTermRow::time($row, 'state_changed_at'),
        ], $this->repository->fetchAll(
            "SELECT s.domain, d.state, d.approved_at, m.full_name, d.state_changed_at FROM hosting_deletions d JOIN hosting_closures cl ON cl.id = d.closure_id JOIN hosting_services s ON s.id = cl.service_id
             LEFT JOIN staff_members m ON m.id = d.approved_by WHERE d.state IN ('approved', 'sent', 'deleted') ORDER BY d.state_changed_at DESC, d.id LIMIT " . max(1, min(100, $limit)),
        ));
    }

    public function backupsToRead(\DateTimeImmutable $now, \DateTimeImmutable $readBefore): array
    {
        return array_map(static fn (array $row): string => Row::string($row, 'server_id'), $this->repository->fetchAll(
            'SELECT DISTINCT s.server_id FROM hosting_closures cl JOIN hosting_services s ON s.id = cl.service_id
             WHERE cl.closed_at IS NULL AND cl.kept_until <= :soon AND (cl.backup_read_at IS NULL OR cl.backup_read_at <= :before) ORDER BY s.server_id',
            ['soon' => self::utc($now->modify('+' . EndedHosting::NOTICE_DAYS . ' days')), 'before' => self::utc($readBefore)],
        ));
    }

    public function backupsRead(string $serverId, ?array $byUser, \DateTimeImmutable $now): void
    {
        foreach ($this->repository->fetchAll(
            'SELECT cl.id, s.user_name FROM hosting_closures cl JOIN hosting_services s ON s.id = cl.service_id WHERE cl.closed_at IS NULL AND s.server_id = :server',
            ['server' => $serverId],
        ) as $row) {
            // Without an answer the page keeps what it knew.
            if ($byUser === null) {
                $this->connection->execute('UPDATE hosting_closures SET backup_read_at = :at WHERE id = :id', ['at' => self::utc($now), 'id' => Row::string($row, 'id')]);
                continue;
            }
            $this->connection->execute(
                'UPDATE hosting_closures SET backup_read_at = :at, backup_on = :day WHERE id = :id',
                ['at' => self::utc($now), 'day' => ($byUser[Row::string($row, 'user_name')] ?? null)?->format('Y-m-d'), 'id' => Row::string($row, 'id')],
            );
        }
    }

    public function sent(): ?HostingDeletion
    {
        return self::map($this->repository->fetchAll(self::DELETION . " WHERE d.state = 'sent' ORDER BY d.sent_at, d.id LIMIT 1")[0] ?? null);
    }

    public function stoppedSince(\DateTimeImmutable $from): bool
    {
        return $this->repository->fetchAll("SELECT id FROM hosting_deletions WHERE state = 'staff' AND state_changed_at >= :from LIMIT 1", ['from' => self::utc($from)]) !== [];
    }

    public function next(): ?HostingDeletion
    {
        return self::map($this->repository->fetchAll(self::DELETION . " WHERE d.state = 'approved' ORDER BY d.approved_at, d.id LIMIT 1")[0] ?? null);
    }

    public function stillDue(string $id, \DateTimeImmutable $now): bool
    {
        return $this->transactions->transaction(fn (): bool => $this->holds($id, $now)) === true;
    }

    public function send(string $id, \DateTimeImmutable $backupOn, \DateTimeImmutable $now): bool
    {
        return $this->transactions->transaction(fn (): bool => $this->holds($id, $now) && $this->connection->execute(
            "UPDATE hosting_deletions SET state = 'sent', state_changed_at = :changed, sent_at = :at, backup_on = :day WHERE id = :id AND state = 'approved'",
            ['changed' => self::utc($now), 'at' => self::utc($now), 'day' => $backupOn->format('Y-m-d'), 'id' => $id],
        ) === 1) === true;
    }

    public function needsStaff(string $id, string $code, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            "UPDATE hosting_deletions SET state = 'staff', state_changed_at = :at, code = :code WHERE id = :id AND state IN ('approved', 'sent')",
            ['at' => self::utc($now), 'code' => $code, 'id' => $id],
        ) === 1;
    }

    public function deleted(string $id, \DateTimeImmutable $now, ?\Closure $email): bool
    {
        return $this->transactions->transaction(function () use ($id, $now, $email): bool {
            if ($this->connection->execute("UPDATE hosting_deletions SET state = 'deleted', state_changed_at = :at WHERE id = :id AND state = 'sent'", ['at' => self::utc($now), 'id' => $id]) !== 1) {
                return false;
            }
            $row = $this->repository->fetchAll('SELECT cl.id, cl.service_id FROM hosting_deletions d JOIN hosting_closures cl ON cl.id = d.closure_id WHERE d.id = :id', ['id' => $id])[0] ?? [];
            $service = Row::string($row, 'service_id');
            $this->connection->execute("UPDATE hosting_closures SET closed_at = :at, close_code = 'deleted' WHERE id = :id", ['at' => self::utc($now), 'id' => Row::string($row, 'id')]);
            $this->connection->execute('UPDATE hosting_services SET removed_at = :at WHERE id = :id', ['at' => self::utc($now), 'id' => $service]);
            $this->connection->execute('DELETE FROM hosting_service_readings WHERE service_id = :id', ['id' => $service]);
            if ($email !== null) {
                $email();
            }

            return true;
        }) === true;
    }

    /** Inside a transaction: the row a hold and a return change stays locked until its end. */
    private function holds(string $id, \DateTimeImmutable $now): bool
    {
        $row = $this->repository->fetchAll("SELECT closure_id FROM hosting_deletions WHERE id = :id AND state = 'approved' FOR UPDATE", ['id' => $id])[0] ?? null;
        if ($row === null) {
            return false;
        }
        if ($this->repository->fetchAll(
            'SELECT cl.id FROM hosting_closures cl JOIN hosting_services s ON s.id = cl.service_id JOIN hosting_deletions d ON d.closure_id = cl.id AND d.id = :deletion
             WHERE cl.id = :id AND ' . self::DUE . " AND NOT EXISTS (SELECT 1 FROM hosting_suspensions x WHERE x.service_id = s.id AND x.reason <> 'billing' AND x.opened_at > d.approved_at) FOR UPDATE",
            ['id' => Row::string($row, 'closure_id'), 'deletion' => $id] + self::times($now),
        ) !== []) {
            return true;
        }
        $this->connection->execute("UPDATE hosting_deletions SET state = 'void', state_changed_at = :at WHERE id = :id", ['at' => self::utc($now), 'id' => $id]);

        return false;
    }

    /** @param array<string, mixed>|null $row */
    private static function map(?array $row): ?HostingDeletion
    {
        return $row === null ? null : new HostingDeletion(
            Row::string($row, 'deletion_id'),
            HostingTermRow::map($row)->service,
            Row::string($row, 'approved_by'),
            self::maybe($row, 'suspended_at'),
            self::maybe($row, 'sent_at'),
            Row::int($row, 'points_here') === 1,
        );
    }

    /** @param array<string, mixed> $row */
    private static function maybe(array $row, string $key): ?\DateTimeImmutable
    {
        return ($row[$key] ?? null) === null ? null : HostingTermRow::time($row, $key);
    }

    /** @return array{now: string, told: string} */
    private static function times(\DateTimeImmutable $now): array
    {
        return ['now' => self::utc($now), 'told' => self::utc($now->modify('-' . EndedHosting::NOTICE_DAYS . ' days'))];
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
