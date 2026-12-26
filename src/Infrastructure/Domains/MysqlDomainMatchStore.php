<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Existing\AssignmentResult;
use PaxofiCloud\Application\Domains\Existing\DomainAssignmentStore;
use PaxofiCloud\Application\Domains\Existing\DomainMatchStore;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainRefused;
use PaxofiCloud\Application\Domains\Existing\OwnerEmailHash;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** migration 0079; THREAT-MODEL-EXISTING-DOMAINS.md ED-8, ED-9. */
final readonly class MysqlDomainMatchStore implements DomainMatchStore
{
    private ExistingDomainRows $rows;

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
        $this->rows = new ExistingDomainRows($connection, $repository);
    }

    public function compareNewEmails(OwnerEmailHash $hash, int $limit, \DateTimeImmutable $now): int
    {
        $rows = $this->repository->fetchAll(
            "SELECT i.id, i.email, i.email_lookup FROM identities i
             LEFT JOIN existing_domain_email_checks c ON c.identity_id = i.id AND c.email_lookup = i.email_lookup
             WHERE i.status = 'active' AND i.verified_at IS NOT NULL AND c.identity_id IS NULL
             ORDER BY i.created_at, i.id LIMIT " . max(1, min(500, $limit)),
            [],
        );
        foreach ($rows as $row) {
            // The mark comes last: after a crash the email is only compared again.
            $this->connection->execute(
                'UPDATE registrar_domains SET match_due_at = :now WHERE owner_hash = :hash AND match_due_at IS NULL AND linked_domain_id IS NULL',
                ['now' => self::utc($now), 'hash' => $hash->of(Row::string($row, 'email'))],
            );
            $this->connection->execute(
                'INSERT INTO existing_domain_email_checks (identity_id, email_lookup, checked_at) VALUES (:id, :lookup, :at)
                 ON DUPLICATE KEY UPDATE email_lookup = VALUES(email_lookup), checked_at = VALUES(checked_at)',
                ['id' => Row::string($row, 'id'), 'lookup' => Row::string($row, 'email_lookup'), 'at' => self::utc($now)],
            );
        }

        return count($rows);
    }

    public function due(array $registrars, \DateTimeImmutable $now): ?array
    {
        foreach ($registrars as $registrar) {
            $row = $this->repository->fetchAll(
                'SELECT r.id, r.name, r.expires_at FROM registrar_domains r
                 WHERE r.registrar = :registrar AND r.match_due_at <= :now AND ' . ExistingDomainRows::WITHOUT_STAFF . ' ORDER BY r.match_due_at, r.id LIMIT 1',
                ['registrar' => $registrar, 'now' => self::utc($now)],
            )[0] ?? null;
            if ($row !== null) {
                return [
                    'id' => Row::string($row, 'id'),
                    'registrar' => $registrar,
                    'name' => Row::string($row, 'name'),
                    'expires_at' => is_string($row['expires_at'] ?? null) ? new \DateTimeImmutable($row['expires_at'], new \DateTimeZone('UTC')) : null,
                ];
            }
        }

        return null;
    }

    public function ownersUnread(array $registrars, string $keyId, \DateTimeImmutable $newSince): bool
    {
        foreach ($registrars as $registrar) {
            // One owner that can never be read must not stop the rest for ever: only the first day counts.
            $rows = $this->repository->fetchAll(
                'SELECT r.id FROM registrar_domains r WHERE r.registrar = :registrar AND r.gone_at IS NULL AND NOT ' . ExistingDomainRows::HERE . '
                 AND ((r.owner_read_at IS NULL AND r.first_seen_at > :new) OR (r.owner_read_at IS NOT NULL AND (r.owner_key IS NULL OR r.owner_key <> :key))) LIMIT 1',
                ['registrar' => $registrar, 'new' => self::utc($newSince), 'key' => $keyId],
            );
            if ($rows !== []) {
                return true;
            }
        }

        return false;
    }

    public function domainsOf(string $ownerHash): int
    {
        return Row::int($this->repository->fetchAll('SELECT COUNT(*) AS n FROM registrar_domains WHERE owner_hash = :hash AND gone_at IS NULL', ['hash' => $ownerHash])[0] ?? [], 'n');
    }

    public function onlyAccountOf(#[\SensitiveParameter] string $email): ?string
    {
        $rows = $this->repository->fetchAll(
            "SELECT m.account_id FROM identities i JOIN account_members m ON m.identity_id = i.id AND m.role = 'owner'
             WHERE i.email_lookup = :lookup AND i.status = 'active' AND i.verified_at IS NOT NULL LIMIT 2",
            ['lookup' => hash('sha256', strtolower($email))],
        );
        $account = count($rows) === 1 ? Row::string($rows[0], 'account_id') : null;

        // The account's owner is who gets the emails; a second owner's address does not count.
        return $account !== null && strcasecmp($this->rows->owner($account)['email'] ?? '', $email) === 0 ? $account : null;
    }

    public function lookAgain(string $entryId, ?\DateTimeImmutable $at): void
    {
        $this->connection->execute('UPDATE registrar_domains SET match_due_at = :at WHERE id = :id', ['at' => $at === null ? null : self::utc($at), 'id' => $entryId]);
    }

    public function link(string $entryId, string $accountId, \DateTimeImmutable $expiry, bool $simulated, \DateTimeImmutable $now, \Closure $emails): AssignmentResult
    {
        return $this->transactions->transaction(function () use ($entryId, $accountId, $expiry, $simulated, $now, $emails): AssignmentResult {
            $entry = $this->rows->lock($entryId);
            if ($entry === null || !$this->rows->freeWithoutStaff($entryId)) {
                return new AssignmentResult(ExistingDomainRefused::UNAVAILABLE);
            }
            $owner = $this->rows->owner($accountId);
            if ($owner === null) {
                return new AssignmentResult(ExistingDomainRefused::CUSTOMER_NOT_READY);
            }
            $id = $this->rows->give($entry, $accountId, $expiry, $simulated, $now);
            $result = new AssignmentResult(AssignmentResult::DONE, null, DomainAssignmentStore::LINK, $accountId, $id, Row::string($entry, 'name'), $owner['email'], $owner['name']);
            $emails($result);

            return $result;
        });
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
