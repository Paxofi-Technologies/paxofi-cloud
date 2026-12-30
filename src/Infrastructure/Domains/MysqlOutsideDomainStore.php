<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomain;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainStore;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Domains registered elsewhere in MySQL (migration 0098; THREAT-MODEL-PROVISIONING.md §4.51). Customer reads filter by account in SQL. */
final readonly class MysqlOutsideDomainStore implements OutsideDomainStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    /** A live registered domain of the same name, in any account; `o` is that domain and `x` the outside one. */
    private const string REGISTERED = 'EXISTS (SELECT 1 FROM domains o' . MysqlZoneCleanupStore::JOIN_O
        . ' WHERE o.name = x.name AND NOT ' . MysqlZoneCleanupStore::TRANSFERRED_O . ' AND ' . MysqlZoneCleanupStore::END_O . ' >= UTC_TIMESTAMP(6))';
    /** PV-410: `o` is a live registered domain without records, `x` the same account's outside one. */
    private const string ARRIVAL = ' FROM domains o' . MysqlZoneCleanupStore::JOIN_O . ' JOIN outside_domains x ON x.active_name = o.name AND x.account_id = o.account_id AND x.simulated = o.simulated
        WHERE x.suspended_at IS NULL AND NOT ' . MysqlZoneCleanupStore::TRANSFERRED_O . ' AND ' . MysqlZoneCleanupStore::END_O . ' >= UTC_TIMESTAMP(6)
          AND NOT EXISTS (SELECT 1 FROM dns_records r WHERE r.domain_id = o.id)';
    private const string SELECT = 'SELECT x.id, x.account_id, x.name, x.simulated, x.token, x.added_by, x.added_at, x.check_requested_at, x.last_code, x.verified_at,
            x.uses_ours, x.used_ours_at, x.suspended_at, x.suspended_by, ' . self::REGISTERED . ' AS registered_here FROM outside_domains x';

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function find(?string $accountId, string $id): ?OutsideDomain
    {
        return $this->list(self::SELECT . ' WHERE x.id = :id AND (:any IS NULL OR x.account_id = :account) AND x.removed_at IS NULL', ['id' => $id, 'any' => $accountId, 'account' => $accountId])[0] ?? null;
    }

    public function named(string $name): ?OutsideDomain
    {
        return $this->list(self::SELECT . ' WHERE x.active_name = :name', ['name' => $name])[0] ?? null;
    }

    public function all(string $accountId): array
    {
        return $this->list(self::SELECT . ' WHERE x.account_id = :account AND x.removed_at IS NULL ORDER BY x.name LIMIT 100', ['account' => $accountId]);
    }

    public function add(OutsideDomain $domain, int $max): string
    {
        /** @var string */
        return $this->transactions->transaction(function () use ($domain, $max): string {
            // Two adds side by side are counted one after the other.
            $this->repository->fetchAll('SELECT id FROM accounts WHERE id = :id FOR UPDATE', ['id' => $domain->accountId]);
            $open = array_map(static fn (OutsideDomain $x): string => $x->name, $this->all($domain->accountId));
            if (in_array($domain->name, $open, true)) {
                return self::EXISTS;
            }
            if (count($open) >= $max) {
                return self::FULL;
            }
            $own = $this->repository->fetchAll(
                'SELECT 1 AS own FROM domains o' . MysqlZoneCleanupStore::JOIN_O . ' WHERE o.name = :name AND o.account_id = :account AND NOT '
                    . MysqlZoneCleanupStore::TRANSFERRED_O . ' AND ' . MysqlZoneCleanupStore::END_O . ' >= UTC_TIMESTAMP(6) LIMIT 1',
                ['name' => $domain->name, 'account' => $domain->accountId],
            );
            if ($own !== []) {
                return self::OWN;
            }
            $this->connection->execute(
                'INSERT INTO outside_domains (id, account_id, name, simulated, token, added_by, added_at) VALUES (:id, :account, :name, :simulated, :token, :by, :at)',
                ['id' => $domain->id, 'account' => $domain->accountId, 'name' => $domain->name, 'simulated' => $domain->simulated ? 1 : 0, 'token' => $domain->token,
                    'by' => $domain->addedBy, 'at' => self::utc($domain->addedAt)],
            );

            return self::ADDED;
        });
    }

    public function requestCheck(string $id, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            'UPDATE outside_domains SET check_requested_at = IF(verified_at IS NULL, :at, NULL), ns_checked_at = NULL WHERE id = :id AND removed_at IS NULL',
            ['at' => self::utc($now), 'id' => $id],
        );
    }

    public function proofsDue(int $limit): array
    {
        return array_slice($this->list(self::SELECT . ' WHERE x.check_requested_at IS NOT NULL AND x.removed_at IS NULL ORDER BY x.check_requested_at, x.id LIMIT 50', []), 0, max(1, $limit));
    }

    public function proofRead(string $id, string $code, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            'UPDATE outside_domains SET check_requested_at = NULL, checked_at = :at, last_code = :code WHERE id = :id AND verified_at IS NULL',
            ['at' => self::utc($now), 'code' => $code, 'id' => $id],
        );
    }

    public function verify(string $id, \DateTimeImmutable $now): bool
    {
        /** @var bool */
        return $this->transactions->transaction(function () use ($id, $now): bool {
            $domain = $this->locked($id);
            if ($domain === null || $domain->verifiedAt !== null) {
                return $domain !== null;
            }
            $holder = $this->named($domain->name);
            if ($domain->registeredHere || $holder?->suspendedAt !== null) {
                $this->proofRead($id, OutsideDomain::HELD, $now);

                return false;
            }
            if ($holder !== null) {
                // The newest proof is of who controls the domain now.
                $this->drop($holder->id, 'proved_again', $now);
            }
            $at = self::utc($now);

            return $this->connection->execute(
                "UPDATE outside_domains SET verified_at = :at, checked_at = :checked, check_requested_at = NULL, last_code = 'verified' WHERE id = :id AND verified_at IS NULL AND removed_at IS NULL",
                ['at' => $at, 'checked' => $at, 'id' => $id],
            ) === 1;
        });
    }

    public function nameServersDue(\DateTimeImmutable $now, int $limit): array
    {
        return array_slice($this->list(
            self::SELECT . ' WHERE x.verified_at IS NOT NULL AND x.removed_at IS NULL AND x.suspended_at IS NULL
                AND (x.ns_checked_at IS NULL OR x.ns_checked_at < :day
                    OR (COALESCE(x.uses_ours, 0) = 0 AND x.verified_at > :week AND x.ns_checked_at < :hour))
              ORDER BY x.ns_checked_at, x.id LIMIT 50',
            ['day' => self::utc($now->modify('-1 day')), 'week' => self::utc($now->modify('-7 days')), 'hour' => self::utc($now->modify('-1 hour'))],
        ), 0, max(1, $limit));
    }

    public function nameServersRead(string $id, ?bool $ours, \DateTimeImmutable $now): void
    {
        $at = self::utc($now);
        $value = $ours === null ? null : (int) $ours;
        $this->connection->execute(
            'UPDATE outside_domains SET ns_checked_at = :at, uses_ours = COALESCE(:ours, uses_ours), used_ours_at = IF(:seen = 1, :used, used_ours_at) WHERE id = :id AND removed_at IS NULL',
            ['at' => $at, 'ours' => $value, 'seen' => $value, 'used' => $at, 'id' => $id],
        );
    }

    public function remove(string $id, string $reason, \DateTimeImmutable $now): bool
    {
        /** @var bool */
        return $this->transactions->transaction(fn (): bool => $this->locked($id) !== null && $this->drop($id, $reason, $now));
    }

    public function leftovers(int $limit, ?string $name = null, bool $simulated = false, ?string $exceptId = null): array
    {
        $rows = $name === null
            ? $this->list(self::SELECT . ' WHERE x.verified_at IS NOT NULL AND x.zone_gone_at IS NULL AND (x.removed_at IS NOT NULL OR x.suspended_at IS NOT NULL) ORDER BY x.id LIMIT 50', [])
            : $this->list(
                self::SELECT . ' WHERE x.name = :name AND x.simulated = :simulated AND x.verified_at IS NOT NULL AND x.zone_gone_at IS NULL AND x.id <> :id ORDER BY x.id LIMIT 50',
                ['name' => $name, 'simulated' => $simulated ? 1 : 0, 'id' => $exceptId ?? ''],
            );

        return array_slice($rows, 0, max(1, $limit));
    }

    public function zoneGone(string $id, \DateTimeImmutable $now): void
    {
        $this->connection->execute('UPDATE outside_domains SET zone_gone_at = :at WHERE id = :id AND zone_gone_at IS NULL', ['at' => self::utc($now), 'id' => $id]);
    }

    public function arrivals(int $limit): array
    {
        $rows = $this->repository->fetchAll('SELECT o.id' . self::ARRIVAL . ' ORDER BY o.id LIMIT 50', []);

        return array_map(static fn (array $row): string => Row::string($row, 'id'), array_slice($rows, 0, max(1, $limit)));
    }

    public function moveTo(string $domainId, \DateTimeImmutable $now): ?string
    {
        /** @var ?string */
        return $this->transactions->transaction(function () use ($domainId, $now): ?string {
            $row = $this->repository->fetchAll(
                'SELECT x.id, x.account_id, x.added_by' . self::ARRIVAL . ' AND o.id = :id FOR UPDATE OF o, x',
                ['id' => $domainId],
            )[0] ?? null;
            if ($row === null) {
                return null;
            }
            $id = Row::string($row, 'id');
            $at = self::utc($now);
            foreach ($this->repository->fetchAll('SELECT name, type, ttl, content FROM dns_records WHERE domain_id = :id ORDER BY created_at, id', ['id' => $id]) as $record) {
                $this->connection->execute(
                    'INSERT INTO dns_records (id, account_id, domain_id, name, type, ttl, content, created_at, updated_at) VALUES (:id, :account, :domain, :name, :type, :ttl, :content, :at, :at2)',
                    ['id' => bin2hex(random_bytes(16)), 'account' => Row::string($row, 'account_id'), 'domain' => $domainId, 'name' => Row::string($record, 'name'), 'type' => Row::string($record, 'type'),
                        'ttl' => Row::int($record, 'ttl'), 'content' => Row::string($record, 'content'), 'at' => $at, 'at2' => $at],
                );
            }
            $this->sendAll($domainId, Row::string($row, 'account_id'), Row::string($row, 'added_by'), $now);
            $this->drop($id, 'moved_here', $now);
            // The zone stays: it is the registered domain's now.
            $this->zoneGone($id, $now);

            return $id;
        });
    }

    public function suspend(string $id, string $staffId, string $reason, \DateTimeImmutable $now): bool
    {
        /** @var bool */
        return $this->transactions->transaction(function () use ($id, $staffId, $reason, $now): bool {
            $domain = $this->locked($id);
            if ($domain?->verifiedAt === null || $domain->suspendedAt !== null) {
                return false;
            }
            $this->stopChanges($id, $now);
            $this->connection->execute(
                'UPDATE outside_domains SET suspended_at = :at, suspended_by = :staff, suspend_reason = :reason WHERE id = :id',
                ['at' => self::utc($now), 'staff' => $staffId, 'reason' => $reason, 'id' => $id],
            );

            return true;
        });
    }

    public function restore(string $id, string $staffId, \DateTimeImmutable $now): bool
    {
        /** @var bool */
        return $this->transactions->transaction(function () use ($id, $staffId, $now): bool {
            $domain = $this->locked($id);
            if ($domain?->suspendedAt === null || $domain->suspendedBy === $staffId) {
                return false;
            }
            // Its 30 days start again (PV-408): nothing was read while it was suspended.
            $this->connection->execute(
                'UPDATE outside_domains SET suspended_at = NULL, suspended_by = NULL, suspend_reason = NULL, zone_gone_at = NULL, uses_ours = NULL, ns_checked_at = NULL, used_ours_at = :at WHERE id = :id',
                ['at' => self::utc($now), 'id' => $id],
            );
            $this->sendAll($id, $domain->accountId, $staffId, $now);

            return true;
        });
    }

    /** Inside a transaction that holds its lock. */
    private function drop(string $id, string $reason, \DateTimeImmutable $now): bool
    {
        $this->connection->execute('DELETE FROM dns_records WHERE domain_id = :id', ['id' => $id]);
        $this->stopChanges($id, $now);

        return $this->connection->execute(
            'UPDATE outside_domains SET removed_at = :at, removed_reason = :reason, check_requested_at = NULL WHERE id = :id AND removed_at IS NULL',
            ['at' => self::utc($now), 'reason' => $reason, 'id' => $id],
        ) === 1;
    }

    private function locked(string $id): ?OutsideDomain
    {
        return $this->repository->fetchAll('SELECT id FROM outside_domains WHERE id = :id AND removed_at IS NULL FOR UPDATE', ['id' => $id]) === [] ? null : $this->find(null, $id);
    }

    /** Changes that have not run are ended, so none runs later. */
    private function stopChanges(string $id, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            "UPDATE dns_changes SET state = 'failed', last_code = 'domain_removed', next_attempt_at = NULL, state_changed_at = :at WHERE domain_id = :id AND state IN ('queued', 'retry_wait')",
            ['at' => self::utc($now), 'id' => $id],
        );
    }

    /** One change for every record set, as an edit of each would queue. */
    private function sendAll(string $domainId, string $accountId, string $actorId, \DateTimeImmutable $now): void
    {
        $at = self::utc($now);
        foreach ($this->repository->fetchAll('SELECT DISTINCT name, type FROM dns_records WHERE domain_id = :id ORDER BY name, type', ['id' => $domainId]) as $set) {
            $this->connection->execute(
                "INSERT INTO dns_changes (id, account_id, domain_id, name, type, actor_id, requested_at, state, attempts, next_attempt_at, state_changed_at)
                 VALUES (:id, :account, :domain, :name, :type, :actor, :at, 'queued', 0, :next, :changed)",
                ['id' => bin2hex(random_bytes(16)), 'account' => $accountId, 'domain' => $domainId, 'name' => Row::string($set, 'name'), 'type' => Row::string($set, 'type'),
                    'actor' => $actorId, 'at' => $at, 'next' => $at, 'changed' => $at],
            );
        }
    }

    /**
     * @param array<string, scalar|null> $params
     * @return list<OutsideDomain>
     */
    private function list(string $sql, array $params): array
    {
        return array_map(self::map(...), $this->repository->fetchAll($sql, $params));
    }

    /** @param array<string, mixed> $row */
    private static function map(array $row): OutsideDomain
    {
        $time = static fn (string $key): ?\DateTimeImmutable => is_string($row[$key] ?? null) ? new \DateTimeImmutable($row[$key], new \DateTimeZone('UTC')) : null;

        return new OutsideDomain(
            Row::string($row, 'id'),
            Row::string($row, 'account_id'),
            Row::string($row, 'name'),
            Row::int($row, 'simulated') === 1,
            Row::string($row, 'token'),
            Row::string($row, 'added_by'),
            new \DateTimeImmutable(Row::string($row, 'added_at'), new \DateTimeZone('UTC')),
            $time('check_requested_at'),
            is_string($row['last_code'] ?? null) ? $row['last_code'] : null,
            $time('verified_at'),
            ($row['uses_ours'] ?? null) === null ? null : Row::int($row, 'uses_ours') === 1,
            $time('used_ours_at'),
            $time('suspended_at'),
            is_string($row['suspended_by'] ?? null) ? $row['suspended_by'] : null,
            Row::int($row, 'registered_here') === 1,
        );
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
