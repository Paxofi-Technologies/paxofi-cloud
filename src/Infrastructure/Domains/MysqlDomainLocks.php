<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Application\Domains\TransferOut\ClaimedLockRequest;
use PaxofiCloud\Application\Domains\TransferOut\DomainLockState;
use PaxofiCloud\Application\Domains\TransferOut\DomainLockStore;
use PaxofiCloud\Application\Domains\TransferOut\DomainTransferOut;
use PaxofiCloud\Application\Domains\TransferOut\LockRequest;
use PaxofiCloud\Application\Domains\TransferOut\LockRequestResult;
use PaxofiCloud\Application\Domains\TransferOut\NewLockRequest;
use PaxofiCloud\Application\Domains\TransferOut\ReclaimedLockRequest;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutStatus;
use PaxofiCloud\Application\Domains\TransferOut\WatchedDomain;
use PaxofiCloud\Domain\Domains\RenewalWindow;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Lock requests and transfers out in MySQL (THREAT-MODEL-PROVISIONING.md
 * PV-275 to PV-282). A customer request is checked and written under the
 * lock of the domain's own row, as name server changes are; every job
 * state change is a conditional update on the expected state and lease.
 * Nothing here ever holds a transfer code (PV-278).
 */
final readonly class MysqlDomainLocks implements DomainLockStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    public const string OPEN = "('queued', 'running', 'retry_wait')";
    private const string LOCK_KINDS = "('lock', 'unlock')";
    private const string NOT_LEFT = 'NOT EXISTS (SELECT 1 FROM domain_transfers_out x WHERE x.domain_id = d.id AND x.left_at IS NOT NULL)';
    /** The first active owner with a verified address (PV-278). */
    private const string OWNER = "LEFT JOIN identities idn ON idn.id = (
            SELECT m.identity_id FROM account_members m JOIN identities i2 ON i2.id = m.identity_id
            WHERE m.account_id = d.account_id AND m.role = 'owner' AND i2.status = 'active' AND i2.verified_at IS NOT NULL
            ORDER BY m.created_at, m.identity_id LIMIT 1)";
    /** The newest lock change that went through, for domain `d`. */
    public const string LATEST_LOCK = "SELECT r.id FROM domain_lock_requests r WHERE r.domain_id = d.id AND r.kind IN ('lock', 'unlock') AND r.state = 'succeeded'
            ORDER BY r.state_changed_at DESC, r.requested_at DESC, r.id DESC LIMIT 1";

    private const string RECENT = 'SELECT COUNT(*) AS n, MIN(requested_at) AS oldest FROM domain_lock_requests
            WHERE domain_id = :id AND actor_id IS NOT NULL AND requested_at > :since AND kind IN ';
    private const string RECENT_CODES = self::RECENT . "('auth_code')";
    private const string RECENT_LOCKS = self::RECENT . self::LOCK_KINDS;

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
        private DomainPrivacyStore $domains,
    ) {
    }

    public function state(string $accountId, string $domainId, \DateTimeImmutable $now): ?DomainLockState
    {
        $row = $this->repository->fetchAll(
            'SELECT d.id, d.account_id, d.name, d.registrar, d.simulated, u.kind AS lock_kind, u.state_changed_at AS lock_at,
                    (SELECT o.kind FROM domain_lock_requests o WHERE o.domain_id = d.id AND o.kind IN ' . self::LOCK_KINDS . ' AND o.state IN ' . self::OPEN . '
                     ORDER BY o.requested_at DESC LIMIT 1) AS open_lock,
                    (SELECT COUNT(*) FROM domain_lock_requests c WHERE c.domain_id = d.id AND c.kind = \'auth_code\' AND c.state IN ' . self::OPEN . ') AS code_open,
                    (SELECT COUNT(*) FROM domain_lock_requests c2 WHERE c2.domain_id = d.id AND c2.kind = \'auth_code\' AND c2.requested_at > :since) AS codes_today,
                    t.started_at
             FROM domains d
             LEFT JOIN domain_lock_requests u ON u.id = (' . self::LATEST_LOCK . ')
             LEFT JOIN domain_transfers_out t ON t.domain_id = d.id
             WHERE d.id = :id AND d.account_id = :account AND ' . self::NOT_LEFT,
            ['id' => $domainId, 'account' => $accountId, 'since' => self::utc($now->modify('-' . DomainTransferOut::WINDOW_SECONDS . ' seconds'))],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }
        $kind = $row['lock_kind'] ?? null;
        $open = $row['open_lock'] ?? null;

        return new DomainLockState(
            Row::string($row, 'id'),
            Row::string($row, 'account_id'),
            Row::string($row, 'name'),
            Row::string($row, 'registrar'),
            Row::int($row, 'simulated') === 1,
            match ($kind) {
                LockRequest::LOCK => DomainLockState::LOCKED,
                LockRequest::UNLOCK => DomainLockState::UNLOCKED,
                default => DomainLockState::UNKNOWN,
            },
            self::nullableTime($row, 'lock_at'),
            is_string($open) ? $open : null,
            Row::int($row, 'code_open') > 0,
            Row::int($row, 'codes_today'),
            self::nullableTime($row, 'started_at'),
        );
    }

    public function add(NewLockRequest $request, array $available, int $limit, int $windowSeconds): LockRequestResult
    {
        /** @var LockRequestResult */
        return $this->transactions->transaction(function () use ($request, $available, $limit, $windowSeconds): LockRequestResult {
            // PV-275: one request at a time per domain; the domain is read only after the lock is held.
            $locked = $this->repository->fetchAll(
                'SELECT d.id FROM domains d WHERE d.id = :id AND d.account_id = :account FOR UPDATE',
                ['id' => $request->domainId, 'account' => $request->accountId],
            );
            $domain = $locked === [] ? null : $this->domains->find($request->accountId, $request->domainId);
            $state = $domain === null ? null : $this->state($request->accountId, $request->domainId, $request->now);
            if ($domain === null || $state === null) {
                return new LockRequestResult(LockRequestResult::NOT_FOUND);
            }
            // PV-274: a registrar with lock calls here, and not past the grace period.
            if (!in_array(DomainTransferOut::key($domain->registrar, $domain->simulated), $available, true)
                || $request->now >= RenewalWindow::graceEnds($domain->windowExpiry(), $domain->graceDays)) {
                return new LockRequestResult(LockRequestResult::UNAVAILABLE);
            }
            // PV-306: gone at the registrar; locking stays allowed, unlock and codes wait for staff.
            if ($domain->goneAtRegistrar && $request->kind !== LockRequest::LOCK) {
                return new LockRequestResult(LockRequestResult::CONTACT_SUPPORT);
            }
            // PV-336: on abuse hold; locking stays allowed, unlock and codes do not.
            if ($domain->abuseHold !== null && $request->kind !== LockRequest::LOCK) {
                return new LockRequestResult(LockRequestResult::SUSPENDED);
            }
            // ED-12: no way out for 7 days after staff linked it, so its owner can object first.
            if ($domain->heldAfterLink($request->now) && $request->kind !== LockRequest::LOCK) {
                return new LockRequestResult(LockRequestResult::RECENTLY_LINKED);
            }
            $isCode = $request->kind === LockRequest::AUTH_CODE;
            if ($isCode ? $state->codeOpen : $state->openLockKind !== null) {
                return new LockRequestResult(LockRequestResult::PENDING);
            }
            if (($request->kind === LockRequest::LOCK && $state->lock === DomainLockState::LOCKED)
                || ($request->kind === LockRequest::UNLOCK && $state->lock === DomainLockState::UNLOCKED)) {
                return new LockRequestResult(LockRequestResult::UNCHANGED);
            }
            // PV-275: customer requests of the same family in the window; the worker's own locks do not count.
            $recent = $this->repository->fetchAll(
                $isCode ? self::RECENT_CODES : self::RECENT_LOCKS,
                ['id' => $request->domainId, 'since' => self::utc($request->now->modify('-' . $windowSeconds . ' seconds'))],
            )[0] ?? [];
            if (Row::int($recent, 'n') >= $limit) {
                $oldest = new \DateTimeImmutable(Row::string($recent, 'oldest'), new \DateTimeZone('UTC'));

                return new LockRequestResult(LockRequestResult::TOO_MANY, null, max(1, $oldest->getTimestamp() + $windowSeconds - $request->now->getTimestamp()));
            }

            return new LockRequestResult(LockRequestResult::ADDED, $this->insert($request));
        });
    }

    public function ownerOf(string $accountId): ?string
    {
        $row = $this->repository->fetchAll(
            "SELECT m.identity_id FROM account_members m JOIN identities i ON i.id = m.identity_id
             WHERE m.account_id = :account AND m.role = 'owner' AND i.status = 'active' ORDER BY m.created_at, m.identity_id LIMIT 1",
            ['account' => $accountId],
        )[0] ?? null;

        return $row === null ? null : Row::string($row, 'identity_id');
    }

    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array
    {
        /** @var list<ReclaimedLockRequest> */
        return $this->transactions->transaction(function () use ($now, $maxAttempts): array {
            $at = self::utc($now);
            $reclaimed = [];
            foreach ($this->repository->fetchAll(
                "SELECT c.id, c.attempts, d.account_id, COALESCE(d.order_id, d.id) AS order_id FROM domain_lock_requests c JOIN domains d ON d.id = c.domain_id
                 WHERE c.state = 'running' AND c.lease_expires_at < :now
                 ORDER BY c.lease_expires_at, c.id LIMIT 50 FOR UPDATE OF c SKIP LOCKED",
                ['now' => $at],
            ) as $row) {
                $state = Row::int($row, 'attempts') >= $maxAttempts ? JobState::NeedsStaff : JobState::RetryWait;
                JobState::Running->to($state);
                $this->connection->execute(
                    "UPDATE domain_lock_requests SET state = :state, last_code = 'worker_lost', next_attempt_at = :next,
                        lease_token = NULL, lease_expires_at = NULL, state_changed_at = :at
                     WHERE id = :id AND state = 'running'",
                    ['state' => $state->value, 'next' => $state === JobState::RetryWait ? $at : null, 'at' => $at, 'id' => Row::string($row, 'id')],
                );
                $reclaimed[] = new ReclaimedLockRequest(Row::string($row, 'id'), Row::string($row, 'account_id'), Row::string($row, 'order_id'), $state === JobState::NeedsStaff);
            }

            return $reclaimed;
        });
    }

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedLockRequest
    {
        /** @var ?ClaimedLockRequest */
        return $this->transactions->transaction(function () use ($now, $leaseSeconds): ?ClaimedLockRequest {
            $at = self::utc($now);
            $row = $this->repository->fetchAll(
                "SELECT c.id, c.kind, c.domain_id, c.state, c.attempts, d.account_id, COALESCE(d.order_id, d.id) AS order_id, d.name, d.registrar, d.simulated
                 FROM domain_lock_requests c JOIN domains d ON d.id = c.domain_id
                 WHERE c.state IN ('queued', 'retry_wait') AND c.next_attempt_at <= :now
                 ORDER BY c.next_attempt_at, c.id LIMIT 1 FOR UPDATE OF c SKIP LOCKED",
                ['now' => $at],
            )[0] ?? null;
            if ($row === null) {
                return null;
            }
            JobState::from(Row::string($row, 'state'))->to(JobState::Running);
            $token = bin2hex(random_bytes(16));
            $attempt = Row::int($row, 'attempts') + 1;
            $this->connection->execute(
                "UPDATE domain_lock_requests SET state = 'running', attempts = :attempts, lease_token = :token, lease_expires_at = :until,
                    next_attempt_at = NULL, state_changed_at = :at
                 WHERE id = :id AND state IN ('queued', 'retry_wait')",
                [
                    'attempts' => $attempt,
                    'token' => $token,
                    'until' => self::utc($now->modify('+' . max(1, $leaseSeconds) . ' seconds')),
                    'at' => $at,
                    'id' => Row::string($row, 'id'),
                ],
            );
            $owner = Row::string($row, 'kind') === LockRequest::AUTH_CODE ? $this->ownerContact(Row::string($row, 'account_id')) : null;

            return new ClaimedLockRequest(
                Row::string($row, 'id'),
                Row::string($row, 'kind'),
                Row::string($row, 'domain_id'),
                Row::string($row, 'account_id'),
                Row::string($row, 'order_id'),
                Row::string($row, 'name'),
                Row::string($row, 'registrar'),
                Row::int($row, 'simulated') === 1,
                $attempt,
                $token,
                $owner['email'] ?? null,
                $owner['name'] ?? null,
            );
        });
    }

    public function finish(ClaimedLockRequest $request, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool
    {
        JobState::Running->to($state);
        if (($state === JobState::RetryWait) !== ($nextAttemptAt !== null)) {
            throw new \InvalidArgumentException('A retry needs its next attempt time, and only a retry has one.');
        }

        return $this->connection->execute(
            "UPDATE domain_lock_requests SET state = :state, last_code = :code, next_attempt_at = :next,
                lease_token = NULL, lease_expires_at = NULL, state_changed_at = :at
             WHERE id = :id AND state = 'running' AND lease_token = :token",
            [
                'state' => $state->value,
                'code' => $code,
                'next' => $nextAttemptAt === null ? null : self::utc($nextAttemptAt),
                'at' => self::utc($now),
                'id' => $request->id,
                'token' => $request->leaseToken,
            ],
        ) === 1;
    }

    public function neverLocked(array $available, int $limit): array
    {
        $keys = [];
        $params = [];
        foreach ($available as $i => $key) {
            [$registrar, $kind] = array_pad(explode(':', $key, 2), 2, '');
            $keys[] = "(d.registrar = :r{$i} AND d.simulated = :s{$i})";
            $params['r' . $i] = $registrar;
            $params['s' . $i] = $kind === 'simulated' ? 1 : 0;
        }
        if ($keys === []) {
            return [];
        }

        return $this->watched(
            'SELECT d.id, d.account_id, d.name, d.registrar, d.simulated, NULL AS unlocked_at, NULL AS started_at, idn.email, idn.full_name
             FROM domains d ' . self::OWNER . '
             WHERE (' . implode(' OR ', $keys) . ') AND ' . self::NOT_LEFT . '
               -- ED-13: linking a domain we already held changes nothing at the registrar, so only domains bought here are locked by themselves.
               AND d.source = \'order\'
               AND NOT EXISTS (SELECT 1 FROM domain_lock_requests r WHERE r.domain_id = d.id AND r.kind IN ' . self::LOCK_KINDS . ')
             ORDER BY d.registered_at, d.id LIMIT ' . max(1, min(100, $limit)),
            $params,
        );
    }

    public function unlockedDue(\DateTimeImmutable $checkedBefore, int $limit): array
    {
        return $this->watched(
            "SELECT d.id, d.account_id, d.name, d.registrar, d.simulated, u.state_changed_at AS unlocked_at, t.started_at, idn.email, idn.full_name
             FROM domains d
             JOIN domain_lock_requests u ON u.id = (" . self::LATEST_LOCK . ")
             LEFT JOIN domain_transfers_out t ON t.domain_id = d.id
             " . self::OWNER . "
             WHERE u.kind = 'unlock' AND t.left_at IS NULL AND (t.checked_at IS NULL OR t.checked_at < :before)
             ORDER BY COALESCE(t.checked_at, u.state_changed_at), d.id LIMIT " . max(1, min(100, $limit)),
            ['before' => self::utc($checkedBefore)],
        );
    }

    public function queueLock(string $domainId, string $accountId, \DateTimeImmutable $now): bool
    {
        /** @var bool */
        return $this->transactions->transaction(function () use ($domainId, $accountId, $now): bool {
            $this->repository->fetchAll(
                'SELECT d.id FROM domains d WHERE d.id = :id FOR UPDATE',
                ['id' => $domainId],
            );
            $open = $this->repository->fetchAll(
                'SELECT 1 AS open FROM domain_lock_requests WHERE domain_id = :id AND kind IN ' . self::LOCK_KINDS . ' AND state IN ' . self::OPEN . ' LIMIT 1',
                ['id' => $domainId],
            );
            if ($open !== []) {
                return false;
            }
            $this->insert(new NewLockRequest($domainId, $accountId, LockRequest::LOCK, null, $now));

            return true;
        });
    }

    public function checked(string $domainId, string $accountId, string $status, \DateTimeImmutable $now): bool
    {
        /** @var bool */
        return $this->transactions->transaction(function () use ($domainId, $accountId, $status, $now): bool {
            $at = self::utc($now);
            $this->connection->execute(
                'INSERT INTO domain_transfers_out (domain_id, account_id, checked_at) VALUES (:id, :account, :at)
                 ON DUPLICATE KEY UPDATE checked_at = :at2',
                ['id' => $domainId, 'account' => $accountId, 'at' => $at, 'at2' => $at],
            );
            return match ($status) {
                TransferOutStatus::PENDING => $this->connection->execute(
                    'UPDATE domain_transfers_out SET started_at = :at WHERE domain_id = :id AND started_at IS NULL AND left_at IS NULL',
                    ['at' => $at, 'id' => $domainId],
                ) === 1,
                TransferOutStatus::GONE => $this->connection->execute(
                    'UPDATE domain_transfers_out SET left_at = :at WHERE domain_id = :id AND left_at IS NULL',
                    ['at' => $at, 'id' => $domainId],
                ) === 1,
                // PV-281: a transfer that is no longer pending while the domain is still ours is cleared.
                TransferOutStatus::NONE => $this->connection->execute(
                    'UPDATE domain_transfers_out SET started_at = NULL WHERE domain_id = :id AND started_at IS NOT NULL AND left_at IS NULL',
                    ['id' => $domainId],
                ) === 1,
                default => false,
            };
        });
    }

    private function insert(NewLockRequest $request): string
    {
        $id = bin2hex(random_bytes(16));
        $at = self::utc($request->now);
        $this->connection->execute(
            'INSERT INTO domain_lock_requests (id, domain_id, account_id, kind, actor_id, requested_at, state, attempts, next_attempt_at, state_changed_at)
             VALUES (:id, :domain, :account, :kind, :actor, :at, :state, 0, :next, :changed)',
            [
                'id' => $id,
                'domain' => $request->domainId,
                'account' => $request->accountId,
                'kind' => $request->kind,
                'actor' => $request->actorId,
                'at' => $at,
                'state' => JobState::Queued->value,
                'next' => $at,
                'changed' => $at,
            ],
        );

        return $id;
    }

    /** @return array{email: string, name: string}|null */
    private function ownerContact(string $accountId): ?array
    {
        $row = $this->repository->fetchAll(
            "SELECT i.email, i.full_name FROM account_members m JOIN identities i ON i.id = m.identity_id
             WHERE m.account_id = :account AND m.role = 'owner' AND i.status = 'active' AND i.verified_at IS NOT NULL
             ORDER BY m.created_at, m.identity_id LIMIT 1",
            ['account' => $accountId],
        )[0] ?? null;

        return $row === null ? null : ['email' => Row::string($row, 'email'), 'name' => Row::string($row, 'full_name')];
    }

    /**
     * @param array<string, mixed> $params
     * @return list<WatchedDomain>
     */
    private function watched(string $sql, array $params): array
    {
        $domains = [];
        foreach ($this->repository->fetchAll($sql, $params) as $row) {
            $email = $row['email'] ?? null;
            $name = $row['full_name'] ?? null;
            $domains[] = new WatchedDomain(
                Row::string($row, 'id'),
                Row::string($row, 'account_id'),
                Row::string($row, 'name'),
                Row::string($row, 'registrar'),
                Row::int($row, 'simulated') === 1,
                self::nullableTime($row, 'unlocked_at'),
                self::nullableTime($row, 'started_at'),
                is_string($email) && $email !== '' ? $email : null,
                is_string($name) && $name !== '' ? $name : null,
            );
        }

        return $domains;
    }

    /** @param array<string, mixed> $row */
    private static function nullableTime(array $row, string $column): ?\DateTimeImmutable
    {
        $value = $row[$column] ?? null;

        return is_string($value) && $value !== '' ? new \DateTimeImmutable($value, new \DateTimeZone('UTC')) : null;
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
