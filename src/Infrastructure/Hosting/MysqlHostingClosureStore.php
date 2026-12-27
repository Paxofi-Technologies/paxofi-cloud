<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\HostingClosureStore;
use PaxofiCloud\Application\Hosting\HostingClosure;
use PaxofiCloud\Application\Hosting\HostingRenewal;
use PaxofiCloud\Domain\Hosting\EndedHosting;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL closures of hosting services (migration 0090; THREAT-MODEL-HOSTING.md HO-82 to HO-85). */
final readonly class MysqlHostingClosureStore implements HostingClosureStore
{
    /**
     * How far the return of closure `cl` is: null when nobody asked, `making`
     * for a moment, `invoiced`, `lapsed` when it was not paid, else `paid`.
     */
    public const string COMEBACK = "(SELECT CASE WHEN cr.state = 'making' THEN 'making' WHEN co.status IN ('cancelled', 'expired', 'failed') THEN 'lapsed' WHEN co.status = 'pending_payment' THEN 'invoiced' ELSE 'paid' END
        FROM hosting_renewals cr LEFT JOIN orders co ON co.id = cr.order_id WHERE cr.id = cl.comeback_renewal_id)";
    /** Closure `cl` is on hold. */
    public const string HELD = 'EXISTS (SELECT 1 FROM hosting_closure_holds hh WHERE hh.open_closure = cl.id)';
    private const string NOTICE = "cl.closed_at IS NULL AND cl.noticed_at IS NULL AND NOT " . self::HELD . " AND cl.kept_until <= :soon AND s.state = 'terminated'
        AND (cl.comeback_renewal_id IS NULL OR " . self::COMEBACK . " = 'lapsed')";

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function find(string $accountId, string $serviceId): ?HostingClosure
    {
        $row = $this->repository->fetchAll(
            'SELECT ' . HostingTermRow::COLUMNS . ", cl.id AS closure_id, cl.kept_until, " . self::HELD . " AS held, cl.comeback_renewal_id, cb.state AS comeback_state,
                EXISTS (SELECT 1 FROM hosting_suspensions x WHERE x.service_id = s.id AND x.closed_at IS NULL AND x.reason <> 'billing') AS stopped
             FROM hosting_closures cl JOIN hosting_services s ON s.id = cl.service_id LEFT JOIN hosting_renewals cb ON cb.id = cl.comeback_renewal_id
             WHERE cl.service_id = :id AND s.account_id = :account AND cl.closed_at IS NULL AND s.state = 'terminated'",
            ['id' => $serviceId, 'account' => $accountId],
        )[0] ?? null;

        return $row === null ? null : new HostingClosure(
            Row::string($row, 'closure_id'),
            HostingTermRow::map($row),
            HostingTermRow::time($row, 'kept_until'),
            Row::int($row, 'held') === 1,
            Row::int($row, 'stopped') === 1,
            is_string($row['comeback_renewal_id'] ?? null) ? $row['comeback_renewal_id'] : null,
            is_string($row['comeback_state'] ?? null) ? $row['comeback_state'] : null,
        );
    }

    public function comebackAsked(string $closureId, string $renewalId): bool
    {
        return $this->connection->execute(
            'UPDATE hosting_closures SET comeback_renewal_id = :renewal WHERE id = :id AND comeback_renewal_id IS NULL AND closed_at IS NULL AND NOT EXISTS (SELECT 1 FROM hosting_deletions hd WHERE hd.closure_id = hosting_closures.id AND hd.state = \'sent\')',
            ['renewal' => $renewalId, 'id' => $closureId],
        ) === 1;
    }

    public function isComeback(string $renewalId): bool
    {
        return $this->repository->fetchAll('SELECT id FROM hosting_closures WHERE comeback_renewal_id = :id', ['id' => $renewalId]) !== [];
    }

    public function comeBack(HostingRenewal $renewal, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        /** @var \DateTimeImmutable|null */
        return $this->transactions->transaction(function () use ($renewal, $now): ?\DateTimeImmutable {
            $row = $this->repository->fetchAll(
                "SELECT cl.id, s.term_started_at, s.term_price_minor FROM hosting_closures cl JOIN hosting_services s ON s.id = cl.service_id
                 WHERE cl.comeback_renewal_id = :renewal AND cl.closed_at IS NULL AND s.state = 'terminated' FOR UPDATE",
                ['renewal' => $renewal->id],
            )[0] ?? null;
            $end = $renewal->cycle->endsAfter($now);
            if ($row === null || $this->connection->execute(
                "UPDATE hosting_renewals SET state = 'paid', booked_at = :at, term_end = :end, prior_started_at = :started, prior_price_minor = :price WHERE id = :id AND state = 'invoiced'",
                ['at' => self::utc($now), 'end' => self::utc($end), 'started' => Row::string($row, 'term_started_at'), 'price' => Row::int($row, 'term_price_minor'), 'id' => $renewal->id],
            ) !== 1) {
                return null;
            }
            // Suspended until its server was seen to have it back (HO-52, HO-64). Later renewals count from today's day of the month.
            $this->connection->execute(
                "UPDATE hosting_services s JOIN hosting_renewals r ON r.service_id = s.id
                 SET s.state = 'suspended', s.state_changed_at = :changed, s.activated_at = :activated, s.paid_until = r.term_end, s.term_started_at = r.term_start, s.term_price_minor = r.price_minor,
                     s.renew = 1, s.sync_at = :sync, s.sync_tries = 0, s.sync_code = NULL
                 WHERE r.id = :id",
                ['changed' => self::utc($now), 'activated' => self::utc($now), 'sync' => self::utc($now), 'id' => $renewal->id],
            ) === 1 ?: throw new \RuntimeException('A renewal did not find its service.');
            $this->connection->execute(
                "UPDATE hosting_suspensions SET closed_at = :at, close_code = 'paid' WHERE service_id = :id AND reason = 'billing' AND closed_at IS NULL",
                ['at' => self::utc($now), 'id' => $renewal->serviceId],
            );
            $this->connection->execute("UPDATE hosting_closures SET closed_at = :at, close_code = 'returned' WHERE id = :id", ['at' => self::utc($now), 'id' => Row::string($row, 'id')]);

            return $end;
        });
    }

    public function toNotice(\DateTimeImmutable $now, int $limit): array
    {
        return array_map(static fn (array $row): string => Row::string($row, 'id'), $this->repository->fetchAll(
            'SELECT s.id FROM hosting_closures cl JOIN hosting_services s ON s.id = cl.service_id WHERE ' . self::NOTICE . ' ORDER BY cl.kept_until, cl.id LIMIT ' . max(1, min(500, $limit)),
            ['soon' => self::utc($now->modify('+' . EndedHosting::NOTICE_DAYS . ' days'))],
        ));
    }

    public function noticed(string $serviceId, \DateTimeImmutable $keptUntil, \DateTimeImmutable $now, \Closure $email): bool
    {
        return $this->transactions->transaction(function () use ($serviceId, $keptUntil, $now, $email): bool {
            if ($this->connection->execute(
                'UPDATE hosting_closures cl JOIN hosting_services s ON s.id = cl.service_id SET cl.noticed_at = :at, cl.kept_until = GREATEST(cl.kept_until, :kept) WHERE cl.service_id = :id AND ' . self::NOTICE,
                ['at' => self::utc($now), 'kept' => self::utc($keptUntil), 'id' => $serviceId, 'soon' => self::utc($now->modify('+' . EndedHosting::NOTICE_DAYS . ' days'))],
            ) !== 1) {
                return false;
            }
            $email();

            return true;
        }) === true;
    }

    public function hold(string $serviceId, string $note, string $staffId, \DateTimeImmutable $now): string
    {
        /** @var self::DONE|self::NOT_FOUND|self::ALREADY */
        return $this->transactions->transaction(function () use ($serviceId, $note, $staffId, $now): string {
            $closure = $this->locked($serviceId);
            // Once the server was asked to delete it, a hold would promise what we cannot keep (HO-89).
            if ($closure === null || $closure['held'] || $this->repository->fetchAll("SELECT id FROM hosting_deletions WHERE closure_id = :closure AND state = 'sent'", ['closure' => $closure['id']]) !== []) {
                return $closure === null ? self::NOT_FOUND : self::ALREADY;
            }
            $this->connection->execute(
                'INSERT INTO hosting_closure_holds (id, closure_id, held_at, held_by, note) VALUES (:id, :closure, :at, :staff, :note)',
                ['id' => bin2hex(random_bytes(16)), 'closure' => $closure['id'], 'at' => self::utc($now), 'staff' => $staffId, 'note' => $note],
            );
            // HO-84: an approval given before no longer counts, also after the hold is lifted.
            $this->connection->execute("UPDATE hosting_deletions SET state = 'void', state_changed_at = :at WHERE closure_id = :closure AND state = 'approved'", ['at' => self::utc($now), 'closure' => $closure['id']]);

            return self::DONE;
        });
    }

    public function liftHold(string $serviceId, string $note, string $staffId, \DateTimeImmutable $now): string
    {
        /** @var self::DONE|self::NOT_FOUND|self::ALREADY */
        return $this->transactions->transaction(function () use ($serviceId, $note, $staffId, $now): string {
            $closure = $this->locked($serviceId);
            if ($closure === null || !$closure['held']) {
                return $closure === null ? self::NOT_FOUND : self::ALREADY;
            }
            $this->connection->execute(
                'UPDATE hosting_closure_holds SET lifted_at = :at, lifted_by = :staff, lift_note = :note WHERE closure_id = :closure AND lifted_at IS NULL',
                ['at' => self::utc($now), 'staff' => $staffId, 'note' => $note, 'closure' => $closure['id']],
            );

            return self::DONE;
        });
    }

    /** @return array{id: string, held: bool}|null */
    private function locked(string $serviceId): ?array
    {
        $row = $this->repository->fetchAll('SELECT cl.id, ' . self::HELD . ' AS held FROM hosting_closures cl WHERE cl.service_id = :id AND cl.closed_at IS NULL FOR UPDATE', ['id' => $serviceId])[0] ?? null;

        return $row === null ? null : ['id' => Row::string($row, 'id'), 'held' => Row::int($row, 'held') === 1];
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
