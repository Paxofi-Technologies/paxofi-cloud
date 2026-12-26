<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Existing\DomainListSync;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainStore;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainList;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL domains found at the registrars (migration 0077; THREAT-MODEL-EXISTING-DOMAINS.md ED-3, ED-4). */
final readonly class MysqlExistingDomainStore implements ExistingDomainStore
{
    /** A domain a customer has here already, at that registrar, that has not left. */
    private const string HERE = 'EXISTS (SELECT 1 FROM domains d WHERE d.name = r.name AND d.registrar = r.registrar
        AND NOT EXISTS (SELECT 1 FROM domain_transfers_out x WHERE x.domain_id = d.id AND x.left_at IS NOT NULL))';
    private const string STATE = "CASE WHEN r.gone_at IS NOT NULL THEN 'gone' WHEN r.hidden_at IS NOT NULL THEN 'hidden' ELSE 'waiting' END";

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function sync(string $registrar): DomainListSync
    {
        $row = $this->repository->fetchAll(
            'SELECT requested_at, tried_at, completed_at, last_code, found, unreadable FROM registrar_domain_syncs WHERE registrar = :registrar',
            ['registrar' => $registrar],
        )[0] ?? null;

        return $row === null ? new DomainListSync($registrar) : new DomainListSync(
            $registrar,
            self::time($row, 'requested_at'),
            self::time($row, 'tried_at'),
            self::time($row, 'completed_at'),
            is_string($row['last_code'] ?? null) ? $row['last_code'] : null,
            Row::int($row, 'found'),
            Row::int($row, 'unreadable'),
        );
    }

    public function request(string $registrar, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'INSERT INTO registrar_domain_syncs (registrar, requested_at) VALUES (:registrar, :at) ON DUPLICATE KEY UPDATE requested_at = VALUES(requested_at)',
            ['registrar' => $registrar, 'at' => self::utc($at)],
        );
    }

    public function saveList(DomainListSync $sync, RegistrarDomainList $list, \DateTimeImmutable $goneBefore, \DateTimeImmutable $at): array
    {
        return $this->transactions->transaction(function () use ($sync, $list, $goneBefore, $at): array {
            $known = [];
            foreach ($this->repository->fetchAll('SELECT id, name, expires_at, renews_itself FROM registrar_domains WHERE registrar = :registrar', ['registrar' => $sync->registrar]) as $row) {
                $known[Row::string($row, 'name')] = $row;
            }
            $seen = new ExistingDomainRows($this->connection, $this->repository);
            $renewals = [];
            foreach ($list->domains as $domain) {
                $before = $known[$domain->name] ?? null;
                $id = $before === null ? bin2hex(random_bytes(16)) : Row::string($before, 'id');
                $was = ($before['renews_itself'] ?? null) === null ? null : Row::int($before, 'renews_itself') === 1;
                // A first reading that is off is what we want, so it is not news.
                if ($was !== $domain->renewsItself && !($was === null && $domain->renewsItself === false)) {
                    $renewals[] = ['id' => $id, 'state' => match ($domain->renewsItself) {
                        true => 'on',
                        false => 'off',
                        null => 'unknown',
                    }];
                }
                $this->connection->execute(
                    'INSERT INTO registrar_domains (id, registrar, name, active, registered_at, expires_at, renews_itself, owner_due_at, first_seen_at, last_seen_at)
                     VALUES (:id, :registrar, :name, :active, :registered, :expires, :renews, :due, :first, :last)
                     ON DUPLICATE KEY UPDATE active = VALUES(active), registered_at = VALUES(registered_at), expires_at = VALUES(expires_at),
                        renews_itself = VALUES(renews_itself), renewal_off_by = IF(VALUES(renews_itself) = 1, renewal_off_by, NULL),
                        renewal_off_after = IF(VALUES(renews_itself) = 1, renewal_off_after, NULL), renewal_off_code = IF(VALUES(renews_itself) = 1, renewal_off_code, NULL),
                        last_seen_at = VALUES(last_seen_at), missing_since = NULL, gone_at = NULL',
                    [
                        'id' => $id, 'registrar' => $sync->registrar, 'name' => $domain->name, 'active' => $domain->active ? 1 : 0,
                        'registered' => $domain->registeredAt === null ? null : self::utc($domain->registeredAt),
                        'expires' => $domain->expiresAt === null ? null : self::utc($domain->expiresAt),
                        'renews' => $domain->renewsItself === null ? null : (int) $domain->renewsItself,
                        'due' => self::utc($at), 'first' => self::utc($at), 'last' => self::utc($at),
                    ],
                );
                $seen->renewalSeen($id, $before, $domain->expiresAt, $at);
            }
            $gone = $this->connection->execute(
                'UPDATE registrar_domains SET gone_at = :at WHERE registrar = :registrar AND last_seen_at < :seen AND gone_at IS NULL AND missing_since <= :before',
                ['at' => self::utc($at), 'registrar' => $sync->registrar, 'seen' => self::utc($at), 'before' => self::utc($goneBefore)],
            );
            $this->connection->execute(
                'UPDATE registrar_domains SET missing_since = :at WHERE registrar = :registrar AND last_seen_at < :seen AND missing_since IS NULL',
                ['at' => self::utc($at), 'registrar' => $sync->registrar, 'seen' => self::utc($at)],
            );
            if ($sync->requestedAt !== null) {
                $this->connection->execute(
                    'UPDATE registrar_domains SET owner_due_at = :at WHERE registrar = :registrar AND gone_at IS NULL AND owner_due_at > :later',
                    ['at' => self::utc($at), 'registrar' => $sync->registrar, 'later' => self::utc($at)],
                );
            }
            $this->connection->execute(
                'INSERT INTO registrar_domain_syncs (registrar, tried_at, completed_at, found, unreadable) VALUES (:registrar, :tried, :completed, :found, :unreadable)
                 ON DUPLICATE KEY UPDATE tried_at = VALUES(tried_at), completed_at = VALUES(completed_at), last_code = NULL, found = VALUES(found), unreadable = VALUES(unreadable)',
                ['registrar' => $sync->registrar, 'tried' => self::utc($at), 'completed' => self::utc($at), 'found' => count($list->domains), 'unreadable' => $list->unreadable],
            );
            $this->answered($sync);

            return ['gone' => $gone, 'renewals' => $renewals];
        });
    }

    public function saveFailure(DomainListSync $sync, string $code, \DateTimeImmutable $at): void
    {
        $this->transactions->transaction(function () use ($sync, $code, $at): void {
            $this->connection->execute(
                'INSERT INTO registrar_domain_syncs (registrar, tried_at, last_code) VALUES (:registrar, :tried, :code)
                 ON DUPLICATE KEY UPDATE tried_at = VALUES(tried_at), last_code = VALUES(last_code)',
                ['registrar' => $sync->registrar, 'tried' => self::utc($at), 'code' => $code],
            );
            $this->answered($sync);
        });
    }

    public function ownersDue(array $registrars, \DateTimeImmutable $now, int $limit): array
    {
        $due = [];
        foreach ($registrars as $registrar) {
            $rows = $this->repository->fetchAll(
                'SELECT r.id, r.registrar, r.name FROM registrar_domains r
                 WHERE r.registrar = :registrar AND r.gone_at IS NULL AND r.owner_due_at <= :now AND NOT ' . self::HERE . '
                 ORDER BY r.owner_due_at, r.id LIMIT ' . max(1, min(50, $limit)),
                ['registrar' => $registrar, 'now' => self::utc($now)],
            );
            foreach ($rows as $row) {
                $due[] = ['id' => Row::string($row, 'id'), 'registrar' => Row::string($row, 'registrar'), 'name' => Row::string($row, 'name')];
            }
        }

        return array_slice($due, 0, max(1, $limit));
    }

    public function saveOwner(string $id, ?string $hint, ?string $hash, ?string $keyId, ?string $lookup, \DateTimeImmutable $at, \DateTimeImmutable $dueAgain): void
    {
        $this->connection->execute(
            "UPDATE registrar_domains SET owner_hint = :hint, owner_hash = :hash, owner_key = :key, owner_read_at = :at, owner_due_at = :due,
                match_due_at = CASE WHEN EXISTS (SELECT 1 FROM identities i WHERE i.email_lookup = :lookup AND i.status = 'active' AND i.verified_at IS NOT NULL) THEN :match_due END
             WHERE id = :id",
            ['hint' => $hint, 'hash' => $hash, 'key' => $keyId, 'at' => self::utc($at), 'due' => self::utc($dueAgain), 'lookup' => $lookup, 'match_due' => self::utc($at), 'id' => $id],
        );
    }

    public function ownersWithoutKey(array $registrars, string $keyId, \DateTimeImmutable $now): void
    {
        foreach ($registrars as $registrar) {
            $this->connection->execute(
                'UPDATE registrar_domains SET owner_due_at = :now WHERE registrar = :registrar AND owner_read_at IS NOT NULL AND (owner_key IS NULL OR owner_key <> :key)',
                ['now' => self::utc($now), 'registrar' => $registrar, 'key' => $keyId],
            );
        }
    }

    public function ownerFailed(string $id, \DateTimeImmutable $dueAgain): void
    {
        $this->connection->execute('UPDATE registrar_domains SET owner_due_at = :due WHERE id = :id', ['due' => self::utc($dueAgain), 'id' => $id]);
    }

    public function counts(): array
    {
        $counts = ['waiting' => 0, 'hidden' => 0, 'gone' => 0, 'with_email' => 0, 'already_here' => 0, 'matched' => 0];
        $rows = $this->repository->fetchAll(
            'SELECT ' . self::STATE . ' AS state, ' . self::HERE . ' AS here, COUNT(*) AS n, COUNT(r.owner_hint) AS emails, COUNT(r.match_due_at) AS matched FROM registrar_domains r GROUP BY state, here',
        );
        foreach ($rows as $row) {
            $state = Row::string($row, 'state');
            if (Row::int($row, 'here') === 1) {
                $counts['already_here'] += Row::int($row, 'n');
            } elseif ($state === 'waiting') {
                $counts['waiting'] = Row::int($row, 'n');
                $counts['with_email'] = Row::int($row, 'emails');
                $counts['matched'] = Row::int($row, 'matched');
            } elseif ($state === 'hidden' || $state === 'gone') {
                $counts[$state] = Row::int($row, 'n');
            }
        }

        return $counts;
    }

    public function search(string $state, ?string $registrar, string $text, int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'id' => Row::string($row, 'id'),
            'registrar' => Row::string($row, 'registrar'),
            'name' => Row::string($row, 'name'),
            'active' => Row::int($row, 'active') === 1,
            'expires_at' => self::time($row, 'expires_at'),
            'owner_hint' => is_string($row['owner_hint'] ?? null) ? $row['owner_hint'] : null,
            'owner_read' => ($row['owner_read_at'] ?? null) !== null,
            'renews_itself' => ($row['renews_itself'] ?? null) === null ? null : Row::int($row, 'renews_itself') === 1,
            'matched' => ($row['match_due_at'] ?? null) !== null,
        ], $this->repository->fetchAll(
            'SELECT r.id, r.registrar, r.name, r.active, r.expires_at, r.owner_hint, r.owner_read_at, r.match_due_at, r.renews_itself FROM registrar_domains r
             WHERE ' . self::STATE . ' = :state AND (:any = 1 OR r.registrar = :registrar) AND r.name LIKE :text AND NOT ' . self::HERE . '
             ORDER BY r.name, r.registrar LIMIT ' . max(1, min(500, $limit)),
            // The caller lets only letters, digits, dots and dashes through, so there is no wildcard to escape.
            ['state' => $state, 'any' => $registrar === null ? 1 : 0, 'registrar' => $registrar ?? '', 'text' => '%' . $text . '%'],
        ));
    }

    public function hide(string $id, bool $hidden, string $staffId, \DateTimeImmutable $at): bool
    {
        if ($hidden) {
            return $this->connection->execute(
                'UPDATE registrar_domains SET hidden_at = :at, hidden_by = :by WHERE id = :id AND hidden_at IS NULL',
                ['at' => self::utc($at), 'by' => $staffId, 'id' => $id],
            ) === 1;
        }

        return $this->connection->execute('UPDATE registrar_domains SET hidden_at = NULL, hidden_by = NULL WHERE id = :id AND hidden_at IS NOT NULL', ['id' => $id]) === 1;
    }

    /** Clears the request this sync answered; one left while it ran stays. */
    private function answered(DomainListSync $sync): void
    {
        if ($sync->requestedAt !== null) {
            $this->connection->execute(
                'UPDATE registrar_domain_syncs SET requested_at = NULL WHERE registrar = :registrar AND requested_at = :requested',
                ['registrar' => $sync->registrar, 'requested' => self::utc($sync->requestedAt)],
            );
        }
    }

    /** @param array<string, mixed> $row */
    private static function time(array $row, string $key): ?\DateTimeImmutable
    {
        return is_string($row[$key] ?? null) ? new \DateTimeImmutable($row[$key], new \DateTimeZone('UTC')) : null;
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
