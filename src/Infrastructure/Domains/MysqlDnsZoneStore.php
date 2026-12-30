<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Dns\ClaimedDnsChange;
use PaxofiCloud\Application\Domains\Dns\DnsChangeStatus;
use PaxofiCloud\Application\Domains\Dns\DnsEdit;
use PaxofiCloud\Application\Domains\Dns\DnsEditPlan;
use PaxofiCloud\Application\Domains\Dns\DnsEditResult;
use PaxofiCloud\Application\Domains\Dns\DnsZoneStore;
use PaxofiCloud\Application\Domains\Dns\EmailSetupEdit;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainStore;
use PaxofiCloud\Application\Domains\Dns\ReclaimedDnsChange;
use PaxofiCloud\Application\Domains\Dns\ZoneHolder;
use PaxofiCloud\Application\Domains\Dns\ZoneRecord;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Customer DNS records and their change requests in MySQL (domain
 * management threat model DM-1, DM-2, DM-14 to DM-16). An edit is checked
 * and written under the lock of the domain's own row, as name server
 * changes are (the runtime user cannot lock `domains`), so two edits to one
 * zone never pass the rules side by side. Every job state change is a
 * conditional update on the expected state and, for the worker, its lease.
 */
final readonly class MysqlDnsZoneStore implements DnsZoneStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    private const string LOCK_OWN_DOMAIN = 'SELECT d.id FROM domains d WHERE d.id = :id AND d.account_id = :account FOR UPDATE';
    private const string LOCK_OWN_OUTSIDE = 'SELECT x.id FROM outside_domains x WHERE x.id = :id AND x.account_id = :account AND x.removed_at IS NULL FOR UPDATE';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
        private DomainPrivacyStore $domains,
        private ?OutsideDomainStore $outside = null,
    ) {
    }

    /** DM-2, PV-405: the account's own domain only, registered here or elsewhere, read after its row is locked. */
    private function lockOwn(string $domainId, string $accountId): ?ZoneHolder
    {
        if ($this->repository->fetchAll(self::LOCK_OWN_DOMAIN, ['id' => $domainId, 'account' => $accountId]) !== []) {
            return $this->domains->find($accountId, $domainId);
        }
        $locked = $this->outside === null ? [] : $this->repository->fetchAll(self::LOCK_OWN_OUTSIDE, ['id' => $domainId, 'account' => $accountId]);

        return $locked === [] ? null : $this->outside->find($accountId, $domainId);
    }

    public function records(string $domainId): array
    {
        $records = [];
        foreach ($this->repository->fetchAll(
            'SELECT r.id, r.name, r.type, r.ttl, r.content, r.updated_at, (f.record_id IS NOT NULL) AS flagged FROM dns_records r
             LEFT JOIN dns_record_flags f ON f.record_id = r.id
             WHERE r.domain_id = :id ORDER BY r.created_at, r.id',
            ['id' => $domainId],
        ) as $row) {
            $records[] = new ZoneRecord(Row::string($row, 'id'), self::record($row), Row::int($row, 'flagged') === 1, self::time(Row::string($row, 'updated_at')));
        }

        return $records;
    }

    public function status(string $domainId): DnsChangeStatus
    {
        $pending = Row::int($this->repository->fetchAll(
            "SELECT COUNT(*) AS n FROM dns_changes WHERE domain_id = :id AND state IN ('queued', 'running', 'retry_wait')",
            ['id' => $domainId],
        )[0] ?? [], 'n');
        // A record set whose newest finished change did not go through, and no later one did.
        $problem = $this->repository->fetchAll(
            "SELECT c.state FROM dns_changes c
             WHERE c.domain_id = :id AND c.state IN ('failed', 'needs_staff')
               AND NOT EXISTS (SELECT 1 FROM dns_changes s WHERE s.domain_id = c.domain_id AND s.name = c.name AND s.type = c.type
                   AND s.state = 'succeeded' AND (s.requested_at > c.requested_at OR (s.requested_at = c.requested_at AND s.id > c.id)))
             ORDER BY c.requested_at DESC, c.id DESC LIMIT 1",
            ['id' => $domainId],
        )[0] ?? null;
        $state = $problem === null ? null : Row::string($problem, 'state');

        return new DnsChangeStatus($pending > 0, $state === DnsChangeStatus::FAILED || $state === DnsChangeStatus::NEEDS_STAFF ? $state : null);
    }

    public function apply(DnsEdit $edit, int $maxRecords, int $limit, int $windowSeconds): DnsEditResult
    {
        /** @var DnsEditResult */
        return $this->transactions->transaction(function () use ($edit, $maxRecords, $limit, $windowSeconds): DnsEditResult {
            $domain = $this->lockOwn($edit->domainId, $edit->accountId);
            if ($domain === null) {
                return new DnsEditResult(DnsEditResult::NOT_FOUND);
            }
            $plan = DnsEditPlan::decide($domain, $this->records($domain->id), $edit, $maxRecords);
            if ($plan->refusal !== null) {
                return new DnsEditResult($plan->refusal);
            }
            $wait = $this->throttled($domain->accountId, count($plan->sets), $limit, $windowSeconds, $edit->now);
            if ($wait > 0) {
                return new DnsEditResult(DnsEditResult::TOO_MANY, retryAfter: $wait);
            }
            $written = $plan->written;
            if ($written === null) {
                $recordId = $plan->replaced === null ? '' : $plan->replaced->id;
                $this->remove($domain, $recordId);
            } elseif ($plan->replaced === null) {
                $recordId = $this->insert($domain, $written, $edit->now);
            } else {
                $recordId = $plan->replaced->id;
                $this->rewrite($domain, $recordId, $written, $edit->now);
            }
            if ($written !== null) {
                $this->shareTtl($domain, $written, $edit->now);
            }

            return new DnsEditResult(DnsEditResult::APPLIED, $recordId, $this->queue($domain, $edit->actorId, $plan->sets, $edit->now));
        });
    }

    public function applyEmailSetup(EmailSetupEdit $edit, int $maxRecords, int $limit, int $windowSeconds): DnsEditResult
    {
        /** @var DnsEditResult */
        return $this->transactions->transaction(function () use ($edit, $maxRecords, $limit, $windowSeconds): DnsEditResult {
            $domain = $this->lockOwn($edit->domainId, $edit->accountId);
            if ($domain === null) {
                return new DnsEditResult(DnsEditResult::NOT_FOUND);
            }
            $plan = $edit->planFor($domain, $this->records($domain->id), $maxRecords);
            $refusal = $edit->refusal($plan);
            if ($refusal !== null) {
                return new DnsEditResult($refusal);
            }
            $sets = $plan->sets();
            $wait = $this->throttled($domain->accountId, count($sets), $limit, $windowSeconds, $edit->now);
            if ($wait > 0) {
                return new DnsEditResult(DnsEditResult::TOO_MANY, retryAfter: $wait);
            }
            foreach ($plan->removed as $record) {
                $this->remove($domain, $record->id);
            }
            if ($plan->changed !== null) {
                $this->rewrite($domain, $plan->changed[0]->id, $plan->changed[1], $edit->now);
            }
            foreach ($plan->added as $record) {
                $this->insert($domain, $record, $edit->now);
                $this->shareTtl($domain, $record, $edit->now);
            }

            return new DnsEditResult(DnsEditResult::APPLIED, changeIds: $this->queue($domain, $edit->actorId, $sets, $edit->now), emailPlan: $plan);
        });
    }

    /** DM-15: record set changes per account in the window, counted before anything is queued. The seconds to wait, or 0. */
    private function throttled(string $accountId, int $sets, int $limit, int $windowSeconds, \DateTimeImmutable $now): int
    {
        $recent = $this->repository->fetchAll(
            'SELECT COUNT(*) AS n, MIN(requested_at) AS oldest FROM dns_changes WHERE account_id = :account AND requested_at > :since',
            ['account' => $accountId, 'since' => self::utc($now->modify('-' . $windowSeconds . ' seconds'))],
        )[0] ?? [];
        $count = Row::int($recent, 'n');
        if ($count + $sets <= $limit) {
            return 0;
        }

        return max(1, $count === 0 ? $windowSeconds : self::time(Row::string($recent, 'oldest'))->getTimestamp() + $windowSeconds - $now->getTimestamp());
    }

    private function remove(ZoneHolder $domain, string $recordId): void
    {
        $this->connection->execute('DELETE FROM dns_records WHERE id = :id AND domain_id = :domain', ['id' => $recordId, 'domain' => $domain->id]);
    }

    private function insert(ZoneHolder $domain, DnsRecord $record, \DateTimeImmutable $now): string
    {
        $id = bin2hex(random_bytes(16));
        $this->connection->execute(
            'INSERT INTO dns_records (id, account_id, domain_id, name, type, ttl, content, created_at, updated_at)
             VALUES (:id, :account, :domain, :name, :type, :ttl, :content, :at, :at2)',
            [
                'id' => $id,
                'account' => $domain->accountId,
                'domain' => $domain->id,
                'name' => $record->name,
                'type' => $record->type->value,
                'ttl' => $record->ttl,
                'content' => $record->content,
                'at' => self::utc($now),
                'at2' => self::utc($now),
            ],
        );

        return $id;
    }

    private function rewrite(ZoneHolder $domain, string $recordId, DnsRecord $record, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            'UPDATE dns_records SET name = :name, type = :type, ttl = :ttl, content = :content, updated_at = :at
             WHERE id = :id AND domain_id = :domain',
            [
                'name' => $record->name,
                'type' => $record->type->value,
                'ttl' => $record->ttl,
                'content' => $record->content,
                'at' => self::utc($now),
                'id' => $recordId,
                'domain' => $domain->id,
            ],
        );
    }

    /** A record set has one TTL: the newest one typed applies to all its records. */
    private function shareTtl(ZoneHolder $domain, DnsRecord $record, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            'UPDATE dns_records SET ttl = :ttl, updated_at = :at WHERE domain_id = :domain AND name = :name AND type = :type AND ttl <> :ttl2',
            ['ttl' => $record->ttl, 'at' => self::utc($now), 'domain' => $domain->id, 'name' => $record->name, 'type' => $record->type->value, 'ttl2' => $record->ttl],
        );
    }

    /**
     * One change per record set, sent in this order (PV-372): each is asked
     * for a microsecond after the one before, and claim() takes the oldest.
     *
     * @param list<array{0: string, 1: RecordType}> $sets
     * @return list<string>
     */
    private function queue(ZoneHolder $domain, string $actorId, array $sets, \DateTimeImmutable $now): array
    {
        $at = self::utc($now);
        $changeIds = [];
        foreach ($sets as $i => [$name, $type]) {
            $changeId = bin2hex(random_bytes(16));
            $this->connection->execute(
                'INSERT INTO dns_changes (id, account_id, domain_id, name, type, actor_id, requested_at, state, attempts, next_attempt_at, state_changed_at)
                 VALUES (:id, :account, :domain, :name, :type, :actor, :at, :state, 0, :next, :changed)',
                [
                    'id' => $changeId,
                    'account' => $domain->accountId,
                    'domain' => $domain->id,
                    'name' => $name,
                    'type' => $type->value,
                    'actor' => $actorId,
                    'at' => self::utc($now->modify('+' . $i . ' microseconds')),
                    'state' => JobState::Queued->value,
                    'next' => $at,
                    'changed' => $at,
                ],
            );
            $changeIds[] = $changeId;
        }

        return $changeIds;
    }

    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array
    {
        /** @var list<ReclaimedDnsChange> */
        return $this->transactions->transaction(function () use ($now, $maxAttempts): array {
            $at = self::utc($now);
            $reclaimed = [];
            foreach ($this->repository->fetchAll(
                "SELECT c.id, c.domain_id, c.attempts, c.account_id, COALESCE(d.order_id, c.domain_id) AS order_id FROM dns_changes c LEFT JOIN domains d ON d.id = c.domain_id
                 WHERE c.state = 'running' AND c.lease_expires_at < :now
                 ORDER BY c.lease_expires_at, c.id LIMIT 50 FOR UPDATE OF c SKIP LOCKED",
                ['now' => $at],
            ) as $row) {
                // A lost lease is retried; with no attempt left a person decides.
                $state = Row::int($row, 'attempts') >= $maxAttempts ? JobState::NeedsStaff : JobState::RetryWait;
                JobState::Running->to($state);
                $this->connection->execute(
                    "UPDATE dns_changes SET state = :state, last_code = 'worker_lost', next_attempt_at = :next,
                        lease_token = NULL, lease_expires_at = NULL, state_changed_at = :at
                     WHERE id = :id AND state = 'running'",
                    ['state' => $state->value, 'next' => $state === JobState::RetryWait ? $at : null, 'at' => $at, 'id' => Row::string($row, 'id')],
                );
                $reclaimed[] = new ReclaimedDnsChange(
                    Row::string($row, 'id'),
                    Row::string($row, 'domain_id'),
                    Row::string($row, 'account_id'),
                    Row::string($row, 'order_id'),
                    $state === JobState::NeedsStaff,
                );
            }

            return $reclaimed;
        });
    }

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedDnsChange
    {
        /** @var ?ClaimedDnsChange */
        return $this->transactions->transaction(function () use ($now, $leaseSeconds): ?ClaimedDnsChange {
            $at = self::utc($now);
            // One change per record set at a time, so an older run can never overwrite a newer one.
            $row = $this->repository->fetchAll(
                "SELECT c.id, c.domain_id, c.name, c.type, c.state, c.attempts, c.account_id, COALESCE(d.order_id, c.domain_id) AS order_id,
                        COALESCE(d.name, x.name) AS zone, COALESCE(d.simulated, x.simulated) AS simulated
                 FROM dns_changes c LEFT JOIN domains d ON d.id = c.domain_id
                 LEFT JOIN outside_domains x ON x.id = c.domain_id AND x.removed_at IS NULL AND x.suspended_at IS NULL
                 WHERE c.state IN ('queued', 'retry_wait') AND c.next_attempt_at <= :now
                   AND (d.id IS NOT NULL OR x.id IS NOT NULL)
                   AND NOT EXISTS (SELECT 1 FROM dns_changes r WHERE r.domain_id = c.domain_id AND r.name = c.name AND r.type = c.type AND r.state = 'running')
                 ORDER BY c.next_attempt_at, c.requested_at, c.id LIMIT 1 FOR UPDATE OF c SKIP LOCKED",
                ['now' => $at],
            )[0] ?? null;
            if ($row === null) {
                return null;
            }
            JobState::from(Row::string($row, 'state'))->to(JobState::Running);
            $token = bin2hex(random_bytes(16));
            $attempt = Row::int($row, 'attempts') + 1;
            $this->connection->execute(
                "UPDATE dns_changes SET state = 'running', attempts = :attempts, lease_token = :token, lease_expires_at = :until,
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

            return new ClaimedDnsChange(
                Row::string($row, 'id'),
                Row::string($row, 'domain_id'),
                Row::string($row, 'account_id'),
                Row::string($row, 'order_id'),
                Row::string($row, 'zone'),
                Row::int($row, 'simulated') === 1,
                Row::string($row, 'name'),
                RecordType::from(Row::string($row, 'type')),
                $attempt,
                $token,
            );
        });
    }

    public function recordSet(string $domainId, string $name, RecordType $type): array
    {
        $records = [];
        foreach ($this->repository->fetchAll(
            'SELECT name, type, ttl, content FROM dns_records WHERE domain_id = :id AND name = :name AND type = :type ORDER BY content',
            ['id' => $domainId, 'name' => $name, 'type' => $type->value],
        ) as $row) {
            $records[] = self::record($row);
        }

        return $records;
    }

    public function finish(ClaimedDnsChange $change, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool
    {
        JobState::Running->to($state);
        if (($state === JobState::RetryWait) !== ($nextAttemptAt !== null)) {
            throw new \InvalidArgumentException('A retry needs its next attempt time, and only a retry has one.');
        }

        return $this->connection->execute(
            "UPDATE dns_changes SET state = :state, last_code = :code, next_attempt_at = :next,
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

    /** @param array<string, mixed> $row */
    private static function record(array $row): DnsRecord
    {
        return DnsRecord::stored(Row::string($row, 'name'), Row::string($row, 'type'), Row::int($row, 'ttl'), Row::string($row, 'content'));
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
