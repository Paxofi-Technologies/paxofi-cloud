<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\HostingDomainStore;
use PaxofiCloud\Application\Hosting\HostingDomainProof;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL domains and proofs for hosting orders (migration 0075; THREAT-MODEL-HOSTING.md HO-7 to HO-9). Reads filter by account in SQL. */
final readonly class MysqlHostingDomainStore implements HostingDomainStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    private const string PROOF = 'SELECT id, account_id, domain, token, check_requested_at, checked_at, last_code, verified_at FROM hosting_domain_proofs';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function owned(string $accountId, \DateTimeImmutable $now): array
    {
        return array_map(static fn (array $row): string => Row::string($row, 'name'), $this->repository->fetchAll(
            'SELECT DISTINCT d.name FROM domains d
             WHERE d.account_id = :account
               AND GREATEST(d.expires_at, COALESCE((SELECT MAX(r.expires_at) FROM domain_renewals r WHERE r.domain_id = d.id), d.expires_at)) > :now
               AND NOT EXISTS (SELECT 1 FROM domain_transfers_out t WHERE t.domain_id = d.id AND t.left_at IS NOT NULL)
               AND NOT EXISTS (SELECT 1 FROM domain_registry_reads g WHERE g.domain_id = d.id AND g.gone_at IS NOT NULL)
               AND NOT EXISTS (SELECT 1 FROM domain_abuse_holds h WHERE h.domain_id = d.id AND h.released_at IS NULL)
             ORDER BY d.name LIMIT 500',
            ['account' => $accountId, 'now' => self::utc($now)],
        ));
    }

    public function hosted(string $domain, string $accountId): bool
    {
        return $this->repository->fetchAll(
            "SELECT 1 AS hosted FROM order_lines l JOIN orders o ON o.id = l.order_id
             WHERE l.domain = :domain AND l.kind = 'hosting_create'
               AND (o.status IN ('paid', 'fraud_review', 'fulfilling', 'fulfilled', 'partially_fulfilled') OR (o.status = 'pending_payment' AND o.account_id = :account))
               AND NOT EXISTS (SELECT 1 FROM provisioning_jobs j WHERE j.order_id = l.order_id AND j.line_no = l.line_no AND j.state = 'failed')
               AND NOT EXISTS (SELECT 1 FROM hosting_services s WHERE s.order_id = l.order_id AND s.line_no = l.line_no AND s.state = 'terminated')
             LIMIT 1",
            ['domain' => $domain, 'account' => $accountId],
        ) !== [];
    }

    public function proof(string $accountId, string $domain): ?HostingDomainProof
    {
        $row = $this->repository->fetchAll(self::PROOF . ' WHERE account_id = :account AND domain = :domain', ['account' => $accountId, 'domain' => $domain])[0] ?? null;

        return $row === null ? null : self::map($row);
    }

    public function countProofs(string $accountId): int
    {
        return Row::int($this->repository->fetchAll('SELECT COUNT(*) AS n FROM hosting_domain_proofs WHERE account_id = :account', ['account' => $accountId])[0] ?? [], 'n');
    }

    public function addProof(HostingDomainProof $proof, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'INSERT INTO hosting_domain_proofs (id, account_id, domain, token, created_at) VALUES (:id, :account, :domain, :token, :at) ON DUPLICATE KEY UPDATE last_code = last_code',
            ['id' => $proof->id, 'account' => $proof->accountId, 'domain' => $proof->domain, 'token' => $proof->token, 'at' => self::utc($at)],
        );
    }

    public function requestCheck(string $proofId, \DateTimeImmutable $at): void
    {
        $this->connection->execute('UPDATE hosting_domain_proofs SET check_requested_at = :at WHERE id = :id', ['at' => self::utc($at), 'id' => $proofId]);
    }

    public function dueProofs(int $limit): array
    {
        return array_map(self::map(...), $this->repository->fetchAll(
            self::PROOF . ' WHERE check_requested_at IS NOT NULL ORDER BY check_requested_at, id LIMIT ' . max(1, min(50, $limit)),
        ));
    }

    public function recordCheck(string $proofId, string $code, \DateTimeImmutable $at): void
    {
        $time = self::utc($at);
        $this->connection->execute(
            "UPDATE hosting_domain_proofs SET check_requested_at = NULL, checked_at = :checked, last_code = :code,
                verified_at = CASE :kind WHEN 'verified' THEN :verified WHEN 'record_missing' THEN NULL ELSE verified_at END
             WHERE id = :id",
            ['checked' => $time, 'code' => $code, 'kind' => $code, 'verified' => $time, 'id' => $proofId],
        );
    }

    /** @param array<string, mixed> $row */
    private static function map(array $row): HostingDomainProof
    {
        $time = static fn (string $key): ?\DateTimeImmutable => is_string($row[$key] ?? null) ? new \DateTimeImmutable($row[$key], new \DateTimeZone('UTC')) : null;

        return new HostingDomainProof(
            Row::string($row, 'id'),
            Row::string($row, 'account_id'),
            Row::string($row, 'domain'),
            Row::string($row, 'token'),
            $time('check_requested_at'),
            $time('checked_at'),
            is_string($row['last_code'] ?? null) ? $row['last_code'] : null,
            $time('verified_at'),
        );
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
