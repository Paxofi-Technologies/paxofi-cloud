<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * What every way of giving an existing domain to a customer shares
 * (THREAT-MODEL-EXISTING-DOMAINS.md ED-13, ED-16): the lock of the registrar
 * entry, and the customer's domain made from it. Call inside a transaction.
 */
final readonly class ExistingDomainRows
{
    /** Any customer here has the name and it has not left, at whichever registrar: a name exists once. */
    public const string HERE = 'EXISTS (SELECT 1 FROM domains d WHERE d.name = r.name
        AND NOT EXISTS (SELECT 1 FROM domain_transfers_out x WHERE x.domain_id = d.id AND x.left_at IS NOT NULL))';
    /** The account's first active owner with a confirmed email. */
    public const string OWNER = "SELECT m.identity_id FROM account_members m JOIN identities i2 ON i2.id = m.identity_id
        WHERE m.account_id = a.id AND m.role = 'owner' AND i2.status = 'active' AND i2.verified_at IS NOT NULL
        ORDER BY m.created_at, m.identity_id LIMIT 1";
    /** ED-8, ED-10: may go to a customer without staff. Not when staff are deciding, or took it out of an account before. */
    public const string WITHOUT_STAFF = 'r.gone_at IS NULL AND r.hidden_at IS NULL AND r.active = 1 AND NOT ' . self::HERE . "
        AND NOT EXISTS (SELECT 1 FROM domain_assignments p WHERE p.registrar_domain_id = r.id
            AND (p.state IN ('proposed', 'approved') OR (p.kind = 'unlink' AND p.state = 'done')))";

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    /** @return array<string, mixed>|null */
    public function lock(string $id): ?array
    {
        if ($this->repository->fetchAll('SELECT r.id FROM registrar_domains r WHERE r.id = :id FOR UPDATE', ['id' => $id]) === []) {
            return null;
        }

        return $this->repository->fetchAll(
            'SELECT r.id, r.name, r.registrar, r.active, r.registered_at, r.gone_at, r.hidden_at, ' . self::HERE . ' AS here FROM registrar_domains r WHERE r.id = :id',
            ['id' => $id],
        )[0] ?? null;
    }

    public function freeWithoutStaff(string $id): bool
    {
        return $this->repository->fetchAll('SELECT r.id FROM registrar_domains r WHERE r.id = :id AND ' . self::WITHOUT_STAFF, ['id' => $id]) !== [];
    }

    /** @return array{email: string, name: string}|null */
    public function owner(string $accountId): ?array
    {
        $row = $this->repository->fetchAll(
            'SELECT i.email, i.full_name FROM accounts a JOIN identities i ON i.id = (' . self::OWNER . ') WHERE a.id = :id',
            ['id' => $accountId],
        )[0] ?? null;

        return $row === null ? null : ['email' => Row::string($row, 'email'), 'name' => Row::string($row, 'full_name')];
    }

    /**
     * ED-27: keeps a move of the expiry by a year or more, to be explained by a paid renewal or shown to staff.
     *
     * @param array<string, mixed>|null $before expires_at as it was
     */
    public function renewalSeen(string $id, ?array $before, ?\DateTimeImmutable $expiry, \DateTimeImmutable $now): void
    {
        if ($expiry === null || !is_string($before['expires_at'] ?? null)) {
            return;
        }
        $was = new \DateTimeImmutable($before['expires_at'], new \DateTimeZone('UTC'));
        // A leap day or another time of day is never the difference.
        if ($expiry < $was->modify('+360 days')) {
            return;
        }
        $this->connection->execute(
            'INSERT INTO registrar_renewals_seen (id, registrar_domain_id, expires_before, expires_at, seen_at, decide_at)
             VALUES (:id, :domain, :before, :expires, :seen, :decide) ON DUPLICATE KEY UPDATE id = id',
            [
                'id' => bin2hex(random_bytes(16)), 'domain' => $id, 'before' => self::utc($was), 'expires' => self::utc($expiry),
                // E-14: a renewal paid for here may still be on its way into our records.
                'seen' => self::utc($now), 'decide' => self::utc($now->modify('+1 day')),
            ],
        );
    }

    /**
     * @param array<string, mixed> $entry from lock()
     * @return string the customer's domain
     */
    public function give(array $entry, string $accountId, \DateTimeImmutable $expiry, bool $simulated, \DateTimeImmutable $now): string
    {
        $id = bin2hex(random_bytes(16));
        $at = self::utc($now);
        $registered = is_string($entry['registered_at'] ?? null) ? new \DateTimeImmutable($entry['registered_at'], new \DateTimeZone('UTC')) : null;
        $this->connection->execute(
            "INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, source, registered_at, expires_at)
             VALUES (:id, :account, NULL, NULL, :name, :registrar, NULL, :simulated, 'existing', :registered, :expires)",
            [
                'id' => $id, 'account' => $accountId, 'name' => Row::string($entry, 'name'), 'registrar' => Row::string($entry, 'registrar'), 'simulated' => $simulated ? 1 : 0,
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
            'UPDATE registrar_domains SET linked_domain_id = :domain, expires_at = :expires, active = 1, match_due_at = NULL WHERE id = :id',
            ['domain' => $id, 'expires' => self::utc($expiry), 'id' => Row::string($entry, 'id')],
        );

        return $id;
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
