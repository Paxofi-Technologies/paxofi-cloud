<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\NameServers\ClaimedNameServerChange;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerStore;
use PaxofiCloud\Application\Domains\NameServers\NameServerHosts;
use PaxofiCloud\Application\Domains\NameServers\NameServerRequestResult;
use PaxofiCloud\Application\Domains\NameServers\NewNameServerChange;
use PaxofiCloud\Application\Domains\NameServers\ReclaimedNameServerChange;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Domain\Domains\RenewalWindow;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Name server change requests in MySQL (THREAT-MODEL-PROVISIONING.md PV-165,
 * PV-168 to PV-170). A request is checked and written under the lock of the
 * domain's own row, as privacy changes are. Every state change is a conditional update on the expected
 * state and, for the worker, its lease.
 */
final readonly class MysqlDomainNameServerStore implements DomainNameServerStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    private const string LOCK_OWN_DOMAIN = 'SELECT d.id FROM domains d WHERE d.id = :id AND d.account_id = :account FOR UPDATE';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
        private DomainPrivacyStore $domains,
    ) {
    }

    public function add(NewNameServerChange $change, int $limit, int $windowSeconds): NameServerRequestResult
    {
        /** @var NameServerRequestResult */
        return $this->transactions->transaction(function () use ($change, $limit, $windowSeconds): NameServerRequestResult {
            // PV-169: one request at a time per domain; the domain is read only after the lock is held.
            $locked = $this->repository->fetchAll(self::LOCK_OWN_DOMAIN, ['id' => $change->domainId, 'account' => $change->accountId]);
            $domain = $locked === [] ? null : $this->domains->find($change->accountId, $change->domainId);
            if ($domain === null) {
                return new NameServerRequestResult(NameServerRequestResult::NOT_FOUND);
            }
            $result = static fn (string $r, int $retryAfter = 0): NameServerRequestResult => new NameServerRequestResult($r, null, $domain->accountId, $retryAfter);
            // PV-336: no name server change while the domain is on abuse hold.
            if ($domain->abuseHold !== null) {
                return $result(NameServerRequestResult::SUSPENDED);
            }
            // PV-165: a registrar with a built call, and not past the grace period.
            if ($domain->nameServersUnchangeable !== null || $change->now >= RenewalWindow::graceEnds($domain->expiresAt, $domain->graceDays)) {
                return $result(NameServerRequestResult::UNAVAILABLE);
            }
            if ($domain->nameServerChangeOpen()) {
                return $result(NameServerRequestResult::PENDING);
            }
            if ($domain->nameServers !== null && NameServerHosts::same($domain->nameServers, $change->hosts)) {
                return $result(NameServerRequestResult::UNCHANGED);
            }
            $since = self::utc($change->now->modify('-' . $windowSeconds . ' seconds'));
            $recent = $this->repository->fetchAll(
                'SELECT COUNT(*) AS n, MIN(requested_at) AS oldest FROM domain_nameserver_changes WHERE domain_id = :id AND requested_at > :since',
                ['id' => $domain->id, 'since' => $since],
            )[0] ?? [];
            if (Row::int($recent, 'n') >= $limit) {
                $oldest = self::time(Row::string($recent, 'oldest'));

                return $result(NameServerRequestResult::TOO_MANY, max(1, $oldest->getTimestamp() + $windowSeconds - $change->now->getTimestamp()));
            }
            $id = bin2hex(random_bytes(16));
            $at = self::utc($change->now);
            $this->connection->execute(
                'INSERT INTO domain_nameserver_changes (id, domain_id, account_id, nameservers, actor_id, requested_at,
                    state, attempts, next_attempt_at, state_changed_at)
                 VALUES (:id, :domain, :account, :hosts, :actor, :at, :state, 0, :next, :changed)',
                [
                    'id' => $id,
                    'domain' => $domain->id,
                    'account' => $domain->accountId,
                    'hosts' => NameServerHosts::join($change->hosts),
                    'actor' => $change->actorId,
                    'at' => $at,
                    'state' => JobState::Queued->value,
                    'next' => $at,
                    'changed' => $at,
                ],
            );

            return new NameServerRequestResult(NameServerRequestResult::ADDED, $id, $domain->accountId);
        });
    }

    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array
    {
        /** @var list<ReclaimedNameServerChange> */
        return $this->transactions->transaction(function () use ($now, $maxAttempts): array {
            $at = self::utc($now);
            $reclaimed = [];
            foreach ($this->repository->fetchAll(
                "SELECT c.id, c.attempts, d.account_id, COALESCE(d.order_id, d.id) AS order_id FROM domain_nameserver_changes c JOIN domains d ON d.id = c.domain_id
                 WHERE c.state = 'running' AND c.lease_expires_at < :now
                 ORDER BY c.lease_expires_at, c.id LIMIT 50 FOR UPDATE OF c SKIP LOCKED",
                ['now' => $at],
            ) as $row) {
                // PV-170: a lost lease is retried; with no attempt left a person decides.
                $state = Row::int($row, 'attempts') >= $maxAttempts ? JobState::NeedsStaff : JobState::RetryWait;
                JobState::Running->to($state);
                $this->connection->execute(
                    "UPDATE domain_nameserver_changes SET state = :state, last_code = 'worker_lost', next_attempt_at = :next,
                        lease_token = NULL, lease_expires_at = NULL, state_changed_at = :at
                     WHERE id = :id AND state = 'running'",
                    ['state' => $state->value, 'next' => $state === JobState::RetryWait ? $at : null, 'at' => $at, 'id' => Row::string($row, 'id')],
                );
                $reclaimed[] = new ReclaimedNameServerChange(
                    Row::string($row, 'id'),
                    Row::string($row, 'account_id'),
                    Row::string($row, 'order_id'),
                    $state === JobState::NeedsStaff,
                );
            }

            return $reclaimed;
        });
    }

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedNameServerChange
    {
        /** @var ?ClaimedNameServerChange */
        return $this->transactions->transaction(function () use ($now, $leaseSeconds): ?ClaimedNameServerChange {
            $at = self::utc($now);
            $row = $this->repository->fetchAll(
                "SELECT c.id, c.domain_id, c.nameservers, c.actor_id, c.state, c.attempts, d.account_id, COALESCE(d.order_id, d.id) AS order_id, d.name, d.registrar, d.simulated
                 FROM domain_nameserver_changes c JOIN domains d ON d.id = c.domain_id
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
                "UPDATE domain_nameserver_changes SET state = 'running', attempts = :attempts, lease_token = :token, lease_expires_at = :until,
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

            return new ClaimedNameServerChange(
                Row::string($row, 'id'),
                Row::string($row, 'domain_id'),
                Row::string($row, 'account_id'),
                Row::string($row, 'order_id'),
                Row::string($row, 'name'),
                Row::string($row, 'registrar'),
                Row::int($row, 'simulated') === 1,
                NameServerHosts::split(Row::string($row, 'nameservers')),
                $attempt,
                $token,
                Row::string($row, 'actor_id') === ClaimedNameServerChange::SYSTEM,
            );
        });
    }

    public function finish(ClaimedNameServerChange $change, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool
    {
        JobState::Running->to($state);
        if (($state === JobState::RetryWait) !== ($nextAttemptAt !== null)) {
            throw new \InvalidArgumentException('A retry needs its next attempt time, and only a retry has one.');
        }

        return $this->connection->execute(
            "UPDATE domain_nameserver_changes SET state = :state, last_code = :code, next_attempt_at = :next,
                lease_token = NULL, lease_expires_at = NULL, state_changed_at = :at
             WHERE id = :id AND state = 'running' AND lease_token = :token",
            [
                'state' => $state->value,
                'code' => $code,
                'next' => $nextAttemptAt === null ? null : self::utc($nextAttemptAt),
                'at' => self::utc($now),
                'id' => $change->id,
                'token' => $change->leaseToken,
            ],
        ) === 1;
    }

    private static function time(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
