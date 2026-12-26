<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Existing\ApprovedLink;
use PaxofiCloud\Application\Domains\Existing\AssignmentResult;
use PaxofiCloud\Application\Domains\Existing\DomainAssignmentStore;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainRefused;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Staff assignments in MySQL (migration 0078; THREAT-MODEL-EXISTING-DOMAINS.md
 * ED-11, ED-16, ED-18, ED-22). The registrar entry is always locked first,
 * then the proposal, then the customer's domain.
 */
final readonly class MysqlDomainAssignmentStore implements DomainAssignmentStore
{
    /** Any customer here has the name and it has not left, at whichever registrar: a name exists once. */
    private const string HERE = 'EXISTS (SELECT 1 FROM domains d WHERE d.name = r.name
        AND NOT EXISTS (SELECT 1 FROM domain_transfers_out x WHERE x.domain_id = d.id AND x.left_at IS NOT NULL))';
    /** The entry's own linked domain, still with its customer. */
    private const string LINKED = 'JOIN domains ld ON ld.id = r.linked_domain_id
        AND NOT EXISTS (SELECT 1 FROM domain_transfers_out lx WHERE lx.domain_id = ld.id AND lx.left_at IS NOT NULL)';
    /** The account's first active owner with a confirmed email. */
    private const string OWNER = "SELECT m.identity_id FROM account_members m JOIN identities i2 ON i2.id = m.identity_id
        WHERE m.account_id = a.id AND m.role = 'owner' AND i2.status = 'active' AND i2.verified_at IS NOT NULL
        ORDER BY m.created_at, m.identity_id LIMIT 1";
    private const string OPEN_JOB = "state IN ('queued', 'running', 'retry_wait')";

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function customers(string $text, int $limit): array
    {
        $like = '%' . addcslashes($text, '\\%_') . '%';

        return array_map(static fn (array $row): array => [
            'account_id' => Row::string($row, 'account_id'),
            'account_name' => Row::string($row, 'account_name'),
            'owner_name' => Row::string($row, 'full_name'),
            'owner_email' => Row::string($row, 'email'),
            'ready' => Row::int($row, 'ready') === 1,
        ], $this->repository->fetchAll(
            "SELECT a.id AS account_id, a.name AS account_name, i.full_name, i.email,
                    (i.status = 'active' AND i.verified_at IS NOT NULL) AS ready
             FROM accounts a
             JOIN account_members m ON m.account_id = a.id AND m.role = 'owner'
             JOIN identities i ON i.id = m.identity_id
             WHERE a.id = :id OR i.email_lookup = :lookup OR a.name LIKE :account_name OR i.full_name LIKE :full_name
             ORDER BY i.email_lookup = :first DESC, i.full_name, a.id LIMIT " . max(1, min(50, $limit)),
            [
                'id' => preg_match('/^[a-f0-9]{32}$/D', $text) === 1 ? $text : '',
                'lookup' => hash('sha256', strtolower($text)),
                'first' => hash('sha256', strtolower($text)),
                'account_name' => $like,
                'full_name' => $like,
            ],
        ));
    }

    public function propose(string $kind, string $entryId, ?string $accountId, string $proof, string $staffId, \DateTimeImmutable $now): AssignmentResult
    {
        return $this->transactions->transaction(function () use ($kind, $entryId, $accountId, $proof, $staffId, $now): AssignmentResult {
            $entry = $this->lockEntry($entryId);
            if ($entry === null) {
                return new AssignmentResult(ExistingDomainRefused::NOT_FOUND);
            }
            if ($this->repository->fetchAll("SELECT id FROM domain_assignments WHERE registrar_domain_id = :id AND state IN ('proposed', 'approved')", ['id' => $entryId]) !== []) {
                return new AssignmentResult(ExistingDomainRefused::PENDING);
            }
            $domainId = null;
            if ($kind === self::UNLINK) {
                $domain = $this->linkedDomain($entryId);
                if ($domain === null) {
                    return new AssignmentResult(ExistingDomainRefused::UNAVAILABLE);
                }
                [$domainId, $accountId] = [Row::string($domain, 'id'), Row::string($domain, 'account_id')];
                if ($this->busy($domainId)) {
                    return new AssignmentResult(ExistingDomainRefused::BUSY);
                }
            } else {
                $refusal = self::notLinkable($entry);
                if ($refusal !== null) {
                    return new AssignmentResult($refusal);
                }
                if ($accountId === null || $this->owner($accountId) === null) {
                    return new AssignmentResult(ExistingDomainRefused::CUSTOMER_NOT_READY);
                }
            }
            $id = bin2hex(random_bytes(16));
            $this->connection->execute(
                "INSERT INTO domain_assignments (id, kind, registrar_domain_id, account_id, domain_id, proof, state, proposed_by, proposed_at)
                 VALUES (:id, :kind, :entry, :account, :domain, :proof, 'proposed', :staff, :at)",
                ['id' => $id, 'kind' => $kind, 'entry' => $entryId, 'account' => $accountId, 'domain' => $domainId, 'proof' => $proof, 'staff' => $staffId, 'at' => self::utc($now)],
            );

            return new AssignmentResult(AssignmentResult::DONE, $id, $kind, $accountId, $domainId, Row::string($entry, 'name'));
        });
    }

    public function decide(string $proposalId, bool $approve, string $staffId, \DateTimeImmutable $now, \Closure $emails): AssignmentResult
    {
        return $this->transactions->transaction(function () use ($proposalId, $approve, $staffId, $now, $emails): AssignmentResult {
            $found = $this->repository->fetchAll('SELECT registrar_domain_id FROM domain_assignments WHERE id = :id', ['id' => $proposalId])[0] ?? null;
            $entry = $found === null ? null : $this->lockEntry(Row::string($found, 'registrar_domain_id'));
            $proposal = $this->repository->fetchAll(
                "SELECT id, kind, account_id, domain_id, proposed_by FROM domain_assignments WHERE id = :id AND state = 'proposed' FOR UPDATE",
                ['id' => $proposalId],
            )[0] ?? null;
            if ($entry === null || $proposal === null) {
                return new AssignmentResult(ExistingDomainRefused::NOT_FOUND);
            }
            $kind = Row::string($proposal, 'kind');
            $accountId = Row::string($proposal, 'account_id');
            $domainId = is_string($proposal['domain_id'] ?? null) ? $proposal['domain_id'] : null;
            $about = new AssignmentResult(AssignmentResult::DONE, $proposalId, $kind, $accountId, $domainId, Row::string($entry, 'name'));
            // E-05: a second person; the table checks it too. The proposer may still take it back.
            if ($approve && hash_equals(Row::string($proposal, 'proposed_by'), $staffId)) {
                return $about->refused(ExistingDomainRefused::SAME_STAFF);
            }
            $at = self::utc($now);
            if (!$approve) {
                self::moved($this->connection->execute("UPDATE domain_assignments SET state = 'declined', decided_by = :staff, decided_at = :at, finished_at = :finished WHERE id = :id AND state = 'proposed'", ['id' => $proposalId, 'staff' => $staffId, 'at' => $at, 'finished' => $at]));

                return $about;
            }
            $owner = $this->owner($accountId);
            if ($kind === self::LINK) {
                $refusal = $owner === null ? ExistingDomainRefused::CUSTOMER_NOT_READY : self::notLinkable($entry);
                if ($refusal !== null) {
                    return $about->refused($refusal);
                }
                self::moved($this->connection->execute("UPDATE domain_assignments SET state = 'approved', decided_by = :staff, decided_at = :at, next_attempt_at = :next WHERE id = :id AND state = 'proposed'", ['id' => $proposalId, 'staff' => $staffId, 'at' => $at, 'next' => $at]));

                return $about;
            }
            if ($domainId === null || ($this->linkedDomain(Row::string($entry, 'id'))['id'] ?? null) !== $domainId) {
                return $about->refused(ExistingDomainRefused::UNAVAILABLE);
            }
            // The lock every change to a domain takes, so none can start while it is taken out.
            $this->repository->fetchAll('SELECT d.id FROM domains d WHERE d.id = :id FOR UPDATE', ['id' => $domainId]);
            if ($this->busy($domainId)) {
                return $about->refused(ExistingDomainRefused::BUSY);
            }
            // PV-282: a domain that has left is gone from every customer page, reminder and renewal.
            $this->connection->execute(
                'INSERT INTO domain_transfers_out (domain_id, account_id, checked_at, left_at) VALUES (:id, :account, :checked, :left)
                 ON DUPLICATE KEY UPDATE left_at = VALUES(left_at)',
                ['id' => $domainId, 'account' => $accountId, 'checked' => $at, 'left' => $at],
            );
            $this->connection->execute('UPDATE registrar_domains SET linked_domain_id = NULL WHERE id = :id', ['id' => Row::string($entry, 'id')]);
            self::moved($this->connection->execute("UPDATE domain_assignments SET state = 'done', decided_by = :staff, decided_at = :at, finished_at = :finished WHERE id = :id AND state = 'proposed'", ['id' => $proposalId, 'staff' => $staffId, 'at' => $at, 'finished' => $at]));
            $result = new AssignmentResult(AssignmentResult::DONE, $proposalId, $kind, $accountId, $domainId, Row::string($entry, 'name'), $owner['email'] ?? null, $owner['name'] ?? null);
            $emails($result);

            return $result;
        });
    }

    public function open(\DateTimeImmutable $failedSince, int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'id' => Row::string($row, 'id'),
            'kind' => Row::string($row, 'kind'),
            'state' => Row::string($row, 'state'),
            'domain' => Row::string($row, 'name'),
            'registrar' => Row::string($row, 'registrar'),
            'expires_at' => self::time($row, 'expires_at'),
            'owner_hint' => self::text($row, 'owner_hint'),
            'account_id' => Row::string($row, 'account_id'),
            'customer_name' => self::text($row, 'full_name'),
            'customer_email' => self::text($row, 'email'),
            'proof' => Row::string($row, 'proof'),
            'proposed_by' => Row::string($row, 'proposed_by'),
            'proposed_by_name' => self::text($row, 'staff_name'),
            'proposed_at' => new \DateTimeImmutable(Row::string($row, 'proposed_at'), new \DateTimeZone('UTC')),
            'code' => self::text($row, 'last_code'),
        ], $this->repository->fetchAll(
            "SELECT p.id, p.kind, p.state, p.account_id, p.proof, p.proposed_by, p.proposed_at, p.last_code, r.name, r.registrar, r.expires_at, r.owner_hint,
                    i.full_name, i.email, s.full_name AS staff_name
             FROM domain_assignments p
             JOIN registrar_domains r ON r.id = p.registrar_domain_id
             JOIN accounts a ON a.id = p.account_id
             LEFT JOIN identities i ON i.id = (" . self::OWNER . ")
             LEFT JOIN staff_members s ON s.id = p.proposed_by
             WHERE p.state IN ('proposed', 'approved') OR (p.state = 'failed' AND p.finished_at > :since)
             ORDER BY p.state = 'failed', p.proposed_at, p.id LIMIT " . max(1, min(200, $limit)),
            ['since' => self::utc($failedSince)],
        ));
    }

    public function assigned(?string $registrar, string $text, int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'id' => Row::string($row, 'id'),
            'registrar' => Row::string($row, 'registrar'),
            'name' => Row::string($row, 'name'),
            'active' => Row::int($row, 'active') === 1,
            'expires_at' => self::time($row, 'expires_at'),
            'owner_hint' => self::text($row, 'owner_hint'),
            'owner_read' => ($row['owner_read_at'] ?? null) !== null,
            'account_id' => Row::string($row, 'account_id'),
            'customer_name' => self::text($row, 'full_name'),
            'customer_email' => self::text($row, 'email'),
            'linked_at' => self::time($row, 'linked_at'),
        ], $this->repository->fetchAll(
            'SELECT r.id, r.registrar, r.name, r.active, r.expires_at, r.owner_hint, r.owner_read_at, ld.account_id, i.full_name, i.email,
                    (SELECT MAX(p.finished_at) FROM domain_assignments p WHERE p.domain_id = ld.id AND p.kind = \'link\' AND p.state = \'done\') AS linked_at
             FROM registrar_domains r ' . self::LINKED . '
             JOIN accounts a ON a.id = ld.account_id
             LEFT JOIN identities i ON i.id = (' . self::OWNER . ')
             WHERE (:any = 1 OR r.registrar = :registrar) AND r.name LIKE :text
             ORDER BY r.name, r.registrar LIMIT ' . max(1, min(500, $limit)),
            // The caller lets only letters, digits, dots and dashes through, so there is no wildcard to escape.
            ['any' => $registrar === null ? 1 : 0, 'registrar' => $registrar ?? '', 'text' => '%' . $text . '%'],
        ));
    }

    public function countAssigned(): int
    {
        return Row::int($this->repository->fetchAll('SELECT COUNT(*) AS n FROM registrar_domains r ' . self::LINKED)[0] ?? [], 'n');
    }

    public function requestCheck(string $registrar, string $name, string $staffId, \DateTimeImmutable $now): bool
    {
        if ($this->repository->fetchAll('SELECT 1 AS here FROM (SELECT :name AS name) r WHERE ' . self::HERE, ['name' => $name]) !== []) {
            return false;
        }
        $this->connection->execute(
            'INSERT INTO registrar_domain_checks (registrar, name, requested_by, requested_at) VALUES (:registrar, :name, :staff, :at)
             ON DUPLICATE KEY UPDATE requested_by = VALUES(requested_by), requested_at = VALUES(requested_at), checked_at = NULL, result = NULL',
            ['registrar' => $registrar, 'name' => $name, 'staff' => $staffId, 'at' => self::utc($now)],
        );

        return true;
    }

    public function checks(\DateTimeImmutable $since, int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'registrar' => Row::string($row, 'registrar'),
            'name' => Row::string($row, 'name'),
            'requested_at' => new \DateTimeImmutable(Row::string($row, 'requested_at'), new \DateTimeZone('UTC')),
            'result' => self::text($row, 'result'),
        ], $this->repository->fetchAll(
            'SELECT registrar, name, requested_at, result FROM registrar_domain_checks WHERE requested_at > :since OR checked_at IS NULL
             ORDER BY requested_at DESC, name LIMIT ' . max(1, min(50, $limit)),
            ['since' => self::utc($since)],
        ));
    }

    public function dueCheck(array $registrars): ?array
    {
        foreach ($registrars as $registrar) {
            $row = $this->repository->fetchAll(
                'SELECT name FROM registrar_domain_checks WHERE registrar = :registrar AND checked_at IS NULL ORDER BY requested_at, name LIMIT 1',
                ['registrar' => $registrar],
            )[0] ?? null;
            if ($row !== null) {
                return ['registrar' => $registrar, 'name' => Row::string($row, 'name')];
            }
        }

        return null;
    }

    public function saveCheck(string $registrar, string $name, string $result, ?\DateTimeImmutable $expiry, \DateTimeImmutable $now): void
    {
        $this->transactions->transaction(function () use ($registrar, $name, $result, $expiry, $now): void {
            $at = self::utc($now);
            $this->connection->execute(
                'UPDATE registrar_domain_checks SET checked_at = :at, result = :result WHERE registrar = :registrar AND name = :name AND checked_at IS NULL',
                ['at' => $at, 'result' => $result, 'registrar' => $registrar, 'name' => $name],
            );
            if ($expiry !== null) {
                $this->connection->execute(
                    'INSERT INTO registrar_domains (id, registrar, name, active, expires_at, owner_due_at, first_seen_at, last_seen_at)
                     VALUES (:id, :registrar, :name, :active, :expires, :due, :first, :last)
                     ON DUPLICATE KEY UPDATE active = VALUES(active), expires_at = VALUES(expires_at), owner_due_at = VALUES(owner_due_at),
                        last_seen_at = VALUES(last_seen_at), missing_since = NULL, gone_at = NULL',
                    ['id' => bin2hex(random_bytes(16)), 'registrar' => $registrar, 'name' => $name, 'active' => $expiry > $now ? 1 : 0, 'expires' => self::utc($expiry), 'due' => $at, 'first' => $at, 'last' => $at],
                );
            } elseif ($result === DomainReading::NOT_AT_REGISTRAR) {
                // PV-306: gone only after a second answer at least 12 hours later.
                $this->connection->execute(
                    'UPDATE registrar_domains SET gone_at = CASE WHEN gone_at IS NULL AND missing_since <= :before THEN :gone ELSE gone_at END, missing_since = COALESCE(missing_since, :missing)
                     WHERE registrar = :registrar AND name = :name',
                    ['before' => self::utc($now->modify('-12 hours')), 'gone' => $at, 'missing' => $at, 'registrar' => $registrar, 'name' => $name],
                );
            }
        });
    }

    public function dueLink(array $registrars, \DateTimeImmutable $now): ?ApprovedLink
    {
        foreach ($registrars as $registrar) {
            $row = $this->repository->fetchAll(
                "SELECT p.id, p.account_id, p.attempts, r.name, r.owner_hint, r.expires_at FROM domain_assignments p JOIN registrar_domains r ON r.id = p.registrar_domain_id
                 WHERE p.state = 'approved' AND p.next_attempt_at <= :now AND r.registrar = :registrar ORDER BY p.next_attempt_at, p.id LIMIT 1",
                ['now' => self::utc($now), 'registrar' => $registrar],
            )[0] ?? null;
            if ($row !== null) {
                return new ApprovedLink(
                    Row::string($row, 'id'),
                    $registrar,
                    Row::string($row, 'name'),
                    Row::string($row, 'account_id'),
                    self::text($row, 'owner_hint'),
                    Row::int($row, 'attempts'),
                    self::time($row, 'expires_at') ?? $now->modify('+1 year'),
                );
            }
        }

        return null;
    }

    public function linkNotDone(ApprovedLink $link, ?string $code, ?\DateTimeImmutable $again, \DateTimeImmutable $now): void
    {
        if ($again !== null) {
            self::moved($this->connection->execute("UPDATE domain_assignments SET attempts = attempts + 1, last_code = :code, next_attempt_at = :next WHERE id = :id AND state = 'approved'", ['id' => $link->id, 'code' => $code, 'next' => self::utc($again)]));
        } else {
            self::moved($this->connection->execute("UPDATE domain_assignments SET state = 'failed', attempts = attempts + 1, last_code = :code, finished_at = :at WHERE id = :id AND state = 'approved'", ['id' => $link->id, 'code' => $code, 'at' => self::utc($now)]));
        }
    }

    public function link(ApprovedLink $link, \DateTimeImmutable $expiry, bool $simulated, \DateTimeImmutable $now, \Closure $emails): AssignmentResult
    {
        return $this->transactions->transaction(function () use ($link, $expiry, $simulated, $now, $emails): AssignmentResult {
            $found = $this->repository->fetchAll('SELECT registrar_domain_id FROM domain_assignments WHERE id = :id', ['id' => $link->id])[0] ?? null;
            $entry = $found === null ? null : $this->lockEntry(Row::string($found, 'registrar_domain_id'));
            if ($entry === null || $this->repository->fetchAll("SELECT id FROM domain_assignments WHERE id = :id AND state = 'approved' FOR UPDATE", ['id' => $link->id]) === []) {
                return new AssignmentResult(ExistingDomainRefused::NOT_FOUND);
            }
            $owner = $this->owner($link->accountId);
            if ($owner === null) {
                return new AssignmentResult(ExistingDomainRefused::CUSTOMER_NOT_READY);
            }
            $refusal = self::notLinkable($entry);
            if ($refusal !== null) {
                return new AssignmentResult($refusal);
            }
            $id = bin2hex(random_bytes(16));
            $at = self::utc($now);
            $registered = self::time($entry, 'registered_at');
            $this->connection->execute(
                "INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, source, registered_at, expires_at)
                 VALUES (:id, :account, NULL, NULL, :name, :registrar, NULL, :simulated, 'existing', :registered, :expires)",
                [
                    'id' => $id, 'account' => $link->accountId, 'name' => $link->name, 'registrar' => $link->registrar, 'simulated' => $simulated ? 1 : 0,
                    // Not every registrar gives the date; then it is the day it came here.
                    'registered' => $registered === null || $registered > $now ? $at : self::utc($registered),
                    'expires' => self::utc($expiry),
                ],
            );
            // ED-14: the registrar has just confirmed the date, so the domain can be renewed from now.
            $this->connection->execute(
                'INSERT INTO domain_registry_reads (domain_id, read_at, code, registry_expiry) VALUES (:id, :at, :code, :expiry)',
                ['id' => $id, 'at' => $at, 'code' => DomainReading::FOUND, 'expiry' => $expiry->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d')],
            );
            $this->connection->execute(
                'UPDATE registrar_domains SET linked_domain_id = :domain, expires_at = :expires, active = 1 WHERE id = :id',
                ['domain' => $id, 'expires' => self::utc($expiry), 'id' => Row::string($entry, 'id')],
            );
            self::moved($this->connection->execute("UPDATE domain_assignments SET state = 'done', domain_id = :domain, attempts = attempts + 1, last_code = NULL, finished_at = :at WHERE id = :id AND state = 'approved'", ['id' => $link->id, 'domain' => $id, 'at' => $at]));
            $result = new AssignmentResult(AssignmentResult::DONE, $link->id, self::LINK, $link->accountId, $id, $link->name, $owner['email'], $owner['name']);
            $emails($result);

            return $result;
        });
    }

    /** @return array<string, mixed>|null */
    private function lockEntry(string $id): ?array
    {
        if ($this->repository->fetchAll('SELECT r.id FROM registrar_domains r WHERE r.id = :id FOR UPDATE', ['id' => $id]) === []) {
            return null;
        }

        return $this->repository->fetchAll(
            'SELECT r.id, r.name, r.registrar, r.active, r.registered_at, r.gone_at, r.hidden_at, ' . self::HERE . ' AS here FROM registrar_domains r WHERE r.id = :id',
            ['id' => $id],
        )[0] ?? null;
    }

    /**
     * @param array<string, mixed> $entry
     * @return ExistingDomainRefused::ALREADY_HERE|ExistingDomainRefused::UNAVAILABLE|null
     */
    private static function notLinkable(array $entry): ?string
    {
        return match (true) {
            Row::int($entry, 'here') === 1 => ExistingDomainRefused::ALREADY_HERE,
            // ED-11, ED-18: only an active domain, and never one Paxofi keeps for itself.
            ($entry['hidden_at'] ?? null) !== null, ($entry['gone_at'] ?? null) !== null, Row::int($entry, 'active') !== 1 => ExistingDomainRefused::UNAVAILABLE,
            default => null,
        };
    }

    /** @return array<string, mixed>|null */
    private function linkedDomain(string $entryId): ?array
    {
        return $this->repository->fetchAll('SELECT ld.id, ld.account_id FROM registrar_domains r ' . self::LINKED . ' WHERE r.id = :id', ['id' => $entryId])[0] ?? null;
    }

    /** ED-18: an order or change is open, a transfer has started, or it is on abuse hold, which unlinking would lose. */
    private function busy(string $domainId): bool
    {
        foreach ([
            'SELECT 1 AS busy FROM domain_privacy_changes WHERE domain_id = :id AND ' . self::OPEN_JOB . ' LIMIT 1',
            'SELECT 1 AS busy FROM domain_nameserver_changes WHERE domain_id = :id AND ' . self::OPEN_JOB . ' LIMIT 1',
            'SELECT 1 AS busy FROM domain_contact_changes WHERE domain_id = :id AND ' . self::OPEN_JOB . ' LIMIT 1',
            'SELECT 1 AS busy FROM domain_lock_requests WHERE domain_id = :id AND ' . self::OPEN_JOB . ' LIMIT 1',
            'SELECT 1 AS busy FROM dns_changes WHERE domain_id = :id AND ' . self::OPEN_JOB . ' LIMIT 1',
            'SELECT 1 AS busy FROM domain_abuse_holds WHERE open_domain_id = :id',
            'SELECT 1 AS busy FROM domain_transfers_out WHERE domain_id = :id AND started_at IS NOT NULL',
            "SELECT 1 AS busy FROM order_lines l JOIN orders o ON o.id = l.order_id
             WHERE l.renews_domain_id = :id AND o.status IN ('pending_payment', 'paid', 'fraud_review', 'fulfilling') LIMIT 1",
        ] as $sql) {
            if ($this->repository->fetchAll($sql, ['id' => $domainId]) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @return array{email: string, name: string}|null */
    private function owner(string $accountId): ?array
    {
        $row = $this->repository->fetchAll(
            'SELECT i.email, i.full_name FROM accounts a JOIN identities i ON i.id = (' . self::OWNER . ') WHERE a.id = :id',
            ['id' => $accountId],
        )[0] ?? null;

        return $row === null ? null : ['email' => Row::string($row, 'email'), 'name' => Row::string($row, 'full_name')];
    }

    /** Always one row: it was read under the entry's lock, or belongs to the one worker. */
    private static function moved(int $rows): void
    {
        if ($rows !== 1) {
            throw new \UnexpectedValueException('The proposal changed meanwhile.');
        }
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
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
