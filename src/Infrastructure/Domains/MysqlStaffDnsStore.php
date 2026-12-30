<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Dns\DnsEditPlan;
use PaxofiCloud\Application\Domains\Dns\DnsResendResult;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomain;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainStore;
use PaxofiCloud\Application\Domains\Dns\StaffDnsChange;
use PaxofiCloud\Application\Domains\Dns\StaffDnsStore;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Staff reads of a customer's DNS and "Send again" in MySQL
 * (THREAT-MODEL-PROVISIONING.md PV-359 to PV-365). A resend holds the lock of
 * the domain's own row, the lock every customer edit takes, so a newer
 * change cannot be queued between the check and the write.
 */
final readonly class MysqlStaffDnsStore implements StaffDnsStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    /** PV-282: the domain has not been transferred away from us. */
    private const string NOT_LEFT = 'NOT EXISTS (SELECT 1 FROM domain_transfers_out tx WHERE tx.domain_id = d.id AND tx.left_at IS NOT NULL)';

    /** A newer change of the same record set, whatever its state. */
    private const string SUPERSEDED = 'EXISTS (SELECT 1 FROM dns_changes n WHERE n.domain_id = c.domain_id AND n.name = c.name AND n.type = c.type'
        . ' AND (n.requested_at > c.requested_at OR (n.requested_at = c.requested_at AND n.id > c.id)))';

    private const string CHANGE = 'SELECT c.id, c.name, c.type, c.state, c.last_code, c.requested_at, ' . self::SUPERSEDED . ' AS superseded FROM dns_changes c';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
        private DomainPrivacyStore $domains,
        private ?OutsideDomainStore $outside = null,
    ) {
    }

    public function domainNamed(string $name): ?string
    {
        $row = $this->repository->fetchAll(
            'SELECT d.id FROM domains d WHERE d.name = :name AND ' . self::NOT_LEFT . ' ORDER BY d.registered_at DESC, d.id DESC LIMIT 1',
            ['name' => $name],
        )[0] ?? null;

        return $row === null ? null : Row::string($row, 'id');
    }

    public function holder(string $domainId): array
    {
        $row = $this->repository->fetchAll(
            "SELECT o.number, idn.full_name, idn.email FROM accounts a
             LEFT JOIN domains d ON d.id = :domain
             LEFT JOIN outside_domains x ON x.id = :outside
             LEFT JOIN orders o ON o.id = d.order_id
             LEFT JOIN account_members m ON m.account_id = a.id AND m.role = 'owner'
             LEFT JOIN identities idn ON idn.id = m.identity_id
             WHERE a.id = COALESCE(d.account_id, x.account_id) ORDER BY m.created_at, idn.id LIMIT 1",
            ['domain' => $domainId, 'outside' => $domainId],
        )[0] ?? [];

        return [
            'order_number' => is_string($row['number'] ?? null) ? $row['number'] : null,
            'owner_name' => is_string($row['full_name'] ?? null) ? $row['full_name'] : null,
            'owner_email' => is_string($row['email'] ?? null) ? $row['email'] : null,
        ];
    }

    public function changes(string $domainId, int $limit): array
    {
        $changes = [];
        foreach ([
            self::CHANGE . ' WHERE c.domain_id = :id ORDER BY c.requested_at DESC, c.id DESC LIMIT 100',
            self::CHANGE . " WHERE c.domain_id = :id AND c.state = 'needs_staff' AND NOT " . self::SUPERSEDED . ' ORDER BY c.requested_at DESC, c.id DESC LIMIT 100',
        ] as $n => $sql) {
            foreach ($this->repository->fetchAll($sql, ['id' => $domainId]) as $at => $row) {
                if ($n === 0 && $at >= $limit) {
                    break;
                }
                $change = new StaffDnsChange(
                    Row::string($row, 'id'),
                    Row::string($row, 'name'),
                    Row::string($row, 'type'),
                    JobState::from(Row::string($row, 'state')),
                    is_string($row['last_code'] ?? null) ? $row['last_code'] : null,
                    new \DateTimeImmutable(Row::string($row, 'requested_at'), new \DateTimeZone('UTC')),
                    Row::int($row, 'superseded') === 1,
                );
                $changes[$change->id] = $change;
            }
        }
        // The second list only adds older ones, so the order is still newest first.
        return array_values($changes);
    }

    /** PV-405: the change is of a domain registered elsewhere; its row is locked as a customer's edit locks it. */
    private function lockOutside(string $changeId): ?OutsideDomain
    {
        $row = $this->repository->fetchAll(
            'SELECT x.id FROM outside_domains x JOIN dns_changes c ON c.domain_id = x.id WHERE c.id = :id AND x.removed_at IS NULL FOR UPDATE OF x',
            ['id' => $changeId],
        )[0] ?? null;

        return $row === null ? null : $this->outside?->find(null, Row::string($row, 'id'));
    }

    public function resend(string $changeId, \DateTimeImmutable $now): DnsResendResult
    {
        /** @var DnsResendResult */
        return $this->transactions->transaction(function () use ($changeId, $now): DnsResendResult {
            $locked = $this->repository->fetchAll(
                'SELECT d.id, ' . self::NOT_LEFT . ' AS held FROM domains d JOIN dns_changes c ON c.domain_id = d.id
                 WHERE c.id = :id FOR UPDATE OF d',
                ['id' => $changeId],
            )[0] ?? null;
            $domain = $locked === null ? $this->lockOutside($changeId) : $this->domains->find(null, Row::string($locked, 'id'));
            if ($domain === null) {
                return new DnsResendResult(DnsResendResult::NOT_FOUND);
            }
            $result = static fn (string $r): DnsResendResult => new DnsResendResult($r, $domain->accountId, $domain->id);
            if (($locked !== null && Row::int($locked, 'held') !== 1) || DnsEditPlan::unavailable($domain, $now) !== null) {
                return $result(DnsResendResult::UNAVAILABLE);
            }
            if ($domain instanceof OwnedDomain && $domain->abuseHold !== null) {
                return $result(DnsResendResult::SUSPENDED);
            }
            // Read only now that the lock is held.
            $change = $this->repository->fetchAll(self::CHANGE . ' WHERE c.id = :id FOR UPDATE OF c', ['id' => $changeId])[0] ?? [];
            $state = JobState::from(Row::string($change, 'state'));
            if ($state !== JobState::NeedsStaff) {
                return $result(DnsResendResult::NOT_WAITING);
            }
            if (Row::int($change, 'superseded') === 1) {
                return $result(DnsResendResult::SUPERSEDED);
            }
            $state->to(JobState::Queued);
            $at = $now->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
            $this->connection->execute(
                "UPDATE dns_changes SET state = 'queued', attempts = 0, last_code = NULL, next_attempt_at = :next, state_changed_at = :at
                 WHERE id = :id AND state = 'needs_staff'",
                ['next' => $at, 'at' => $at, 'id' => $changeId],
            );

            return $result(DnsResendResult::QUEUED);
        });
    }
}
