<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Abuse\AbuseHoldResult;
use PaxofiCloud\Application\Domains\Abuse\AbuseHoldView;
use PaxofiCloud\Application\Domains\Abuse\DomainAbuseHoldStore;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Abuse holds in MySQL (THREAT-MODEL-PROVISIONING.md PV-336 to PV-340).
 * Every action runs under the lock of the domain's order row, the same lock
 * customer lock, name-server and privacy requests take, so no new request can
 * slip in between a hold and the stopping of the waiting ones.
 */
final readonly class MysqlDomainAbuseHoldStore implements DomainAbuseHoldStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    /** The code a waiting change stops with when its domain is put on hold. */
    public const string STOPPED_CODE = 'abuse_hold';
    private const string LOCK_ORDER = 'SELECT o.id FROM orders o JOIN domains d ON d.order_id = o.id WHERE d.id = :id FOR UPDATE OF o';
    private const string DOMAIN = "SELECT d.id, d.account_id, d.name, idn.email, idn.full_name FROM domains d
        LEFT JOIN identities idn ON idn.id = (
            SELECT m.identity_id FROM account_members m JOIN identities i2 ON i2.id = m.identity_id
            WHERE m.account_id = d.account_id AND m.role = 'owner' AND i2.status = 'active' AND i2.verified_at IS NOT NULL
            ORDER BY m.created_at, m.identity_id LIMIT 1)
        WHERE d.id = :id AND NOT EXISTS (SELECT 1 FROM domain_transfers_out x WHERE x.domain_id = d.id AND x.left_at IS NOT NULL)";
    private const string OPEN = 'SELECT id, category, reason, placed_by, placed_at, registrar_hold_by, registrar_hold_at
        FROM domain_abuse_holds WHERE open_domain_id = :id';
    private const string WAITING = "state = 'failed', last_code = '" . self::STOPPED_CODE . "', state_changed_at = :at
        WHERE domain_id = :id AND state IN ('queued', 'retry_wait')";

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
    ) {
    }

    public function place(string $domainId, string $category, string $reason, string $staffId, \DateTimeImmutable $now): AbuseHoldResult
    {
        /** @var AbuseHoldResult */
        return $this->transactions->transaction(function () use ($domainId, $category, $reason, $staffId, $now): AbuseHoldResult {
            $domain = $this->lockDomain($domainId);
            if ($domain === null) {
                return new AbuseHoldResult(AbuseHoldResult::NOT_FOUND);
            }
            if ($this->openHold($domainId) !== null) {
                return $this->result(AbuseHoldResult::ALREADY_HELD, $domain);
            }
            $id = bin2hex(random_bytes(16));
            $at = self::utc($now);
            $this->connection->execute(
                'INSERT INTO domain_abuse_holds (id, domain_id, account_id, category, reason, placed_by, placed_at)
                 VALUES (:id, :domain, :account, :category, :reason, :staff, :at)',
                ['id' => $id, 'domain' => $domainId, 'account' => Row::string($domain, 'account_id'), 'category' => $category, 'reason' => $reason, 'staff' => $staffId, 'at' => $at],
            );
            // PV-336: changes the hold forbids stop now; one already with the registrar finishes (the runbook covers it).
            $this->connection->execute("UPDATE domain_lock_requests SET " . self::WAITING . " AND kind IN ('unlock', 'auth_code')", ['id' => $domainId, 'at' => $at]);
            $this->connection->execute('UPDATE domain_nameserver_changes SET ' . self::WAITING, ['id' => $domainId, 'at' => $at]);
            $this->connection->execute('UPDATE domain_privacy_changes SET ' . self::WAITING, ['id' => $domainId, 'at' => $at]);
            $this->connection->execute('UPDATE domain_contact_changes SET ' . self::WAITING, ['id' => $domainId, 'at' => $at]);

            return $this->result(AbuseHoldResult::DONE, $domain, $id, $category);
        });
    }

    public function recordRegistrarHold(string $domainId, string $staffId, \DateTimeImmutable $now): AbuseHoldResult
    {
        /** @var AbuseHoldResult */
        return $this->transactions->transaction(function () use ($domainId, $staffId, $now): AbuseHoldResult {
            $domain = $this->lockDomain($domainId);
            if ($domain === null) {
                return new AbuseHoldResult(AbuseHoldResult::NOT_FOUND);
            }
            $hold = $this->openHold($domainId);
            if ($hold === null) {
                return $this->result(AbuseHoldResult::NOT_HELD, $domain);
            }
            if ($hold->registrarHoldAt !== null) {
                return $this->result(AbuseHoldResult::ALREADY_RECORDED, $domain, $hold->id, $hold->category);
            }
            $this->connection->execute(
                'UPDATE domain_abuse_holds SET registrar_hold_by = :staff, registrar_hold_at = :at WHERE id = :id AND registrar_hold_at IS NULL AND released_at IS NULL',
                ['staff' => $staffId, 'at' => self::utc($now), 'id' => $hold->id],
            );

            return $this->result(AbuseHoldResult::DONE, $domain, $hold->id, $hold->category);
        });
    }

    public function release(string $domainId, string $reason, string $staffId, \DateTimeImmutable $now): AbuseHoldResult
    {
        /** @var AbuseHoldResult */
        return $this->transactions->transaction(function () use ($domainId, $reason, $staffId, $now): AbuseHoldResult {
            $domain = $this->lockDomain($domainId);
            if ($domain === null) {
                return new AbuseHoldResult(AbuseHoldResult::NOT_FOUND);
            }
            $hold = $this->openHold($domainId);
            if ($hold === null) {
                return $this->result(AbuseHoldResult::NOT_HELD, $domain);
            }
            // PV-338: a second person; the table checks it too.
            if (hash_equals($hold->placedBy, $staffId)) {
                return $this->result(AbuseHoldResult::SAME_STAFF, $domain, $hold->id, $hold->category);
            }
            $this->connection->execute(
                'UPDATE domain_abuse_holds SET released_by = :staff, released_at = :at, release_reason = :reason WHERE id = :id AND released_at IS NULL',
                ['staff' => $staffId, 'at' => self::utc($now), 'reason' => $reason, 'id' => $hold->id],
            );

            return $this->result(AbuseHoldResult::DONE, $domain, $hold->id, $hold->category);
        });
    }

    public function open(string $domainId): ?AbuseHoldView
    {
        return $this->openHold($domainId);
    }

    /** @return array<string, mixed>|null */
    private function lockDomain(string $domainId): ?array
    {
        if ($this->repository->fetchAll(self::LOCK_ORDER, ['id' => $domainId]) === []) {
            return null;
        }

        return $this->repository->fetchAll(self::DOMAIN, ['id' => $domainId])[0] ?? null;
    }

    private function openHold(string $domainId): ?AbuseHoldView
    {
        $row = $this->repository->fetchAll(self::OPEN, ['id' => $domainId])[0] ?? null;

        return $row === null ? null : self::view($row);
    }

    /** @param array<string, mixed> $row */
    public static function view(array $row, string $prefix = ''): AbuseHoldView
    {
        $by = $row[$prefix . 'registrar_hold_by'] ?? null;
        $at = $row[$prefix . 'registrar_hold_at'] ?? null;

        return new AbuseHoldView(
            Row::string($row, $prefix . 'id'),
            Row::string($row, $prefix . 'category'),
            Row::string($row, $prefix . 'reason'),
            Row::string($row, $prefix . 'placed_by'),
            self::time(Row::string($row, $prefix . 'placed_at')),
            is_string($by) ? $by : null,
            is_string($at) ? self::time($at) : null,
        );
    }

    /** @param array<string, mixed> $domain */
    private function result(string $result, array $domain, ?string $holdId = null, ?string $category = null): AbuseHoldResult
    {
        $email = $domain['email'] ?? null;
        $name = $domain['full_name'] ?? null;

        return new AbuseHoldResult(
            $result,
            $holdId,
            Row::string($domain, 'account_id'),
            Row::string($domain, 'name'),
            $category,
            is_string($email) && $email !== '' ? $email : null,
            is_string($name) && $name !== '' ? $name : null,
        );
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }

    private static function time(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
}
