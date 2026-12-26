<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Existing\AssignmentResult;
use PaxofiCloud\Application\Domains\Existing\DomainAssignmentStore;
use PaxofiCloud\Application\Domains\Existing\DomainClaim;
use PaxofiCloud\Application\Domains\Existing\DomainClaimStore;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainRefused;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** migration 0079; THREAT-MODEL-EXISTING-DOMAINS.md ED-10. */
final readonly class MysqlDomainClaimStore implements DomainClaimStore
{
    private ExistingDomainRows $rows;

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
        $this->rows = new ExistingDomainRows($connection, $repository);
    }

    public function add(string $id, string $accountId, string $name, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            "INSERT INTO domain_claims (id, account_id, name, state, requested_at, next_attempt_at) VALUES (:id, :account, :name, 'requested', :at, :next)",
            ['id' => $id, 'account' => $accountId, 'name' => $name, 'at' => self::utc($now), 'next' => self::utc($now)],
        );
    }

    public function confirm(string $accountId, string $claimId, \Closure $verify, int $maxTries, \DateTimeImmutable $sentAfter, \DateTimeImmutable $now): bool
    {
        return $this->transactions->transaction(function () use ($accountId, $claimId, $verify, $maxTries, $sentAfter, $now): bool {
            $row = $this->repository->fetchAll(
                "SELECT code_hash FROM domain_claims WHERE id = :id AND account_id = :account AND state = 'sent' AND tries < :most AND sent_at > :after FOR UPDATE",
                ['id' => $claimId, 'account' => $accountId, 'most' => $maxTries, 'after' => self::utc($sentAfter)],
            )[0] ?? null;
            $right = $verify($row === null ? null : Row::string($row, 'code_hash'));
            if ($row === null) {
                return false;
            }
            $this->connection->execute(
                "UPDATE domain_claims SET tries = tries + 1, state = CASE WHEN :right_code = 1 THEN 'confirmed' ELSE state END, next_attempt_at = :next WHERE id = :id",
                ['right_code' => $right ? 1 : 0, 'next' => self::utc($now), 'id' => $claimId],
            );

            return $right;
        });
    }

    public function due(array $resting, \DateTimeImmutable $now): ?DomainClaim
    {
        $rows = $this->repository->fetchAll(
            "SELECT c.id, c.account_id, c.name, c.state, c.attempts, c.owner_hash, r.id AS entry_id, r.registrar, r.expires_at
             FROM domain_claims c LEFT JOIN registrar_domains r ON r.name = c.name AND " . ExistingDomainRows::WITHOUT_STAFF . "
             WHERE c.state IN ('requested', 'confirmed') AND c.next_attempt_at <= :now ORDER BY c.next_attempt_at, c.id, r.id LIMIT 20",
            ['now' => self::utc($now)],
        );
        foreach ($rows as $row) {
            $registrar = is_string($row['registrar'] ?? null) ? $row['registrar'] : null;
            if ($registrar === null || !in_array($registrar, $resting, true)) {
                return new DomainClaim(
                    Row::string($row, 'id'),
                    Row::string($row, 'account_id'),
                    Row::string($row, 'name'),
                    Row::string($row, 'state') === 'confirmed',
                    Row::int($row, 'attempts'),
                    is_string($row['owner_hash'] ?? null) ? $row['owner_hash'] : null,
                    is_string($row['entry_id'] ?? null) ? $row['entry_id'] : null,
                    $registrar,
                    is_string($row['expires_at'] ?? null) ? new \DateTimeImmutable($row['expires_at'], new \DateTimeZone('UTC')) : null,
                );
            }
        }

        return null;
    }

    public function codesSent(string $entryId, \DateTimeImmutable $since): int
    {
        return Row::int($this->repository->fetchAll(
            'SELECT COUNT(*) AS n FROM domain_claims WHERE registrar_domain_id = :id AND sent_at > :since',
            ['id' => $entryId, 'since' => self::utc($since)],
        )[0] ?? [], 'n');
    }

    public function codeSent(DomainClaim $claim, string $ownerHash, #[\SensitiveParameter] string $codeHash, \DateTimeImmutable $now, \Closure $email): void
    {
        $this->transactions->transaction(function () use ($claim, $ownerHash, $codeHash, $now, $email): void {
            $this->connection->execute(
                "UPDATE domain_claims SET state = 'sent', registrar_domain_id = :entry, owner_hash = :owner, code_hash = :code, sent_at = :at, attempts = 0, last_code = NULL WHERE id = :id AND state = 'requested'",
                ['entry' => $claim->entryId, 'owner' => $ownerHash, 'code' => $codeHash, 'at' => self::utc($now), 'id' => $claim->id],
            );
            $email();
        });
    }

    public function notDone(DomainClaim $claim, string $code, ?\DateTimeImmutable $again, \DateTimeImmutable $now): void
    {
        if ($again !== null) {
            $this->connection->execute(
                "UPDATE domain_claims SET attempts = attempts + 1, last_code = :code, next_attempt_at = :next WHERE id = :id AND state IN ('requested', 'confirmed')",
                ['code' => $code, 'next' => self::utc($again), 'id' => $claim->id],
            );

            return;
        }
        $this->connection->execute(
            "UPDATE domain_claims SET state = :state, last_code = :code, finished_at = :at WHERE id = :id AND state IN ('requested', 'confirmed')",
            ['state' => $claim->confirmed ? 'failed' : 'refused', 'code' => $code, 'at' => self::utc($now), 'id' => $claim->id],
        );
    }

    public function link(DomainClaim $claim, \DateTimeImmutable $expiry, bool $simulated, \DateTimeImmutable $now, \Closure $emails): AssignmentResult
    {
        return $this->transactions->transaction(function () use ($claim, $expiry, $simulated, $now, $emails): AssignmentResult {
            $entry = $claim->entryId === null ? null : $this->rows->lock($claim->entryId);
            if ($entry === null || !$this->rows->freeWithoutStaff(Row::string($entry, 'id'))
                // The code was for this entry, not for another registrar's of the same name.
                || $this->repository->fetchAll("SELECT id FROM domain_claims WHERE id = :id AND state = 'confirmed' AND registrar_domain_id = :entry FOR UPDATE", ['id' => $claim->id, 'entry' => Row::string($entry, 'id')]) === []) {
                return new AssignmentResult(ExistingDomainRefused::UNAVAILABLE);
            }
            $owner = $this->rows->owner($claim->accountId);
            if ($owner === null) {
                return new AssignmentResult(ExistingDomainRefused::CUSTOMER_NOT_READY);
            }
            $id = $this->rows->give($entry, $claim->accountId, $expiry, $simulated, $now);
            $this->connection->execute("UPDATE domain_claims SET state = 'done', last_code = NULL, finished_at = :at WHERE id = :id AND state = 'confirmed'", ['at' => self::utc($now), 'id' => $claim->id]);
            $result = new AssignmentResult(AssignmentResult::DONE, null, DomainAssignmentStore::LINK, $claim->accountId, $id, Row::string($entry, 'name'), $owner['email'], $owner['name']);
            $emails($result);

            return $result;
        });
    }

    public function ownerEmail(string $accountId): ?string
    {
        return $this->rows->owner($accountId)['email'] ?? null;
    }

    public function forget(\DateTimeImmutable $before): void
    {
        $this->connection->execute('DELETE FROM domain_claims WHERE requested_at < :before', ['before' => self::utc($before)]);
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
