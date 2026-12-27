<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\HostingSuspensionStore;
use PaxofiCloud\Application\Hosting\HostingStateFacts;
use PaxofiCloud\Application\Hosting\HostingSuspender;
use PaxofiCloud\Application\Hosting\HostingSync;
use PaxofiCloud\Domain\Hosting\EndedHosting;
use PaxofiCloud\Domain\Hosting\RenewalReminder;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Hosting\StopCause;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL suspensions of hosting services (migration 0084; THREAT-MODEL-HOSTING.md HO-50 to HO-56, HO-64). */
final readonly class MysqlHostingSuspensionStore implements HostingSuspensionStore
{
    private const string UNPAID = " FROM hosting_renewals r JOIN invoices i ON i.order_id = r.order_id
        WHERE r.live_service = s.id AND r.term_start = s.paid_until AND r.state = 'invoiced' AND i.status = 'unpaid'";
    /** HO-50, HO-56: due to be stopped. */
    private const string DUE = "((s.renew = 0 AND s.paid_until <= :over) OR (s.renew = 1 AND DATE_ADD(s.paid_until, INTERVAL " . HostingTermRow::EXTRA . " DAY) <= :late AND EXISTS (
        SELECT 1 FROM hosting_renewals r JOIN invoices i ON i.order_id = r.order_id
        WHERE r.live_service = s.id AND r.term_start = s.paid_until AND r.state = 'invoiced' AND i.status = 'unpaid'
          AND NOT EXISTS (SELECT 1 FROM payment_attempts a WHERE a.invoice_id = i.id AND a.state IN ('initiated', 'pending', 'unknown'))
          AND EXISTS (SELECT 1 FROM hosting_renewal_reminders m WHERE m.renewal_id = r.id AND m.stage IN ('due', 'late', 'last') AND m.emailed = 1 AND m.sent_at <= :told))))";
    private const string OPEN = "EXISTS (SELECT 1 FROM hosting_suspensions x WHERE x.service_id = s.id AND x.closed_at IS NULL AND x.reason = 'billing')";
    /** HO-55, HO-56: nothing is left that could still be paid. */
    private const string OVER = "s.state = 'suspended' AND ((s.renew = 0 AND s.paid_until <= :over) OR (s.renew = 1 AND DATE_ADD(s.paid_until, INTERVAL " . HostingTermRow::EXTRA . " DAY) <= :ended))
        AND EXISTS (SELECT 1 FROM hosting_suspensions x WHERE x.service_id = s.id AND x.closed_at IS NULL AND x.suspended_at IS NOT NULL)
        AND NOT EXISTS (SELECT 1 FROM hosting_renewals r LEFT JOIN orders o ON o.id = r.order_id
            WHERE r.live_service = s.id AND r.term_start = s.paid_until AND (r.state = 'making' OR (r.state = 'invoiced' AND o.status NOT IN ('cancelled', 'expired', 'failed'))))";
    private const int TOLD_DAYS = 2;

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function due(\DateTimeImmutable $now): array
    {
        return self::ids($this->repository->fetchAll(
            "SELECT s.id FROM hosting_services s WHERE s.state = 'active' AND " . self::DUE . ' AND NOT ' . self::OPEN . ' ORDER BY s.paid_until, s.id LIMIT 5000',
            self::dueAt($now),
        ));
    }

    public function open(string $serviceId, \DateTimeImmutable $now): bool
    {
        return $this->transactions->transaction(function () use ($serviceId, $now): bool {
            $row = $this->repository->fetchAll(
                'SELECT s.renew, (SELECT i.number' . self::UNPAID . " LIMIT 1) AS invoice FROM hosting_services s
                 WHERE s.id = :id AND s.state = 'active' AND " . self::DUE . ' AND NOT ' . self::OPEN . ' FOR UPDATE',
                ['id' => $serviceId] + self::dueAt($now),
            )[0] ?? null;
            if ($row === null) {
                return false;
            }
            $this->connection->execute(
                "INSERT INTO hosting_suspensions (id, service_id, reason, server_reason, opened_at) VALUES (:id, :service, 'billing', :text, :at)",
                [
                    'id' => bin2hex(random_bytes(16)),
                    'service' => $serviceId,
                    'text' => Row::int($row, 'renew') === 0 ? HostingSuspender::NOT_RENEWED : HostingSuspender::OVERDUE . Row::string($row, 'invoice'),
                    'at' => self::utc($now),
                ],
            );
            $this->sync($serviceId, $now);

            return true;
        }) === true;
    }

    public function stillDue(string $serviceId, \DateTimeImmutable $now): bool
    {
        return $this->transactions->transaction(function () use ($serviceId, $now): bool {
            if ($this->repository->fetchAll('SELECT s.id FROM hosting_services s WHERE s.id = :id AND ' . self::DUE . ' FOR UPDATE', ['id' => $serviceId] + self::dueAt($now)) !== []) {
                return true;
            }
            $this->connection->execute(
                "UPDATE hosting_suspensions SET closed_at = :at, close_code = 'withdrawn' WHERE service_id = :id AND reason = 'billing' AND closed_at IS NULL",
                ['at' => self::utc($now), 'id' => $serviceId],
            );
            // The next pass looks at the server once more: an earlier call may have got through.
            $this->sync($serviceId, $now);

            return false;
        }) === true;
    }

    public function countsSince(\DateTimeImmutable $since): array
    {
        $row = $this->repository->fetchAll(
            "SELECT (SELECT COUNT(*) FROM hosting_suspensions x WHERE x.reason = 'billing' AND x.opened_at >= :a AND COALESCE(x.close_code, '') <> 'withdrawn'
                    AND NOT EXISTS (SELECT 1 FROM hosting_suspension_hold_services l JOIN hosting_suspension_holds h ON h.day = l.day
                        WHERE l.service_id = x.service_id AND h.released_at IS NOT NULL AND h.released_at <= x.opened_at)) AS stopped,
                (SELECT COUNT(*) FROM hosting_services s WHERE s.state = 'active' OR (s.state = 'suspended'
                    AND EXISTS (SELECT 1 FROM hosting_suspensions x WHERE x.service_id = s.id AND x.reason = 'billing' AND x.opened_at >= :b))) AS running",
            ['a' => self::utc($since), 'b' => self::utc($since)],
        )[0] ?? [];

        return ['stopped' => Row::int($row, 'stopped'), 'running' => Row::int($row, 'running')];
    }

    public function releasedSince(\DateTimeImmutable $since): array
    {
        return self::ids($this->repository->fetchAll(
            'SELECT DISTINCT l.service_id AS id FROM hosting_suspension_hold_services l JOIN hosting_suspension_holds h ON h.day = l.day WHERE h.released_at >= :since',
            ['since' => self::utc($since)],
        ));
    }

    public function heldOn(string $day): bool
    {
        return $this->repository->fetchAll('SELECT day FROM hosting_suspension_holds WHERE day = :day', ['day' => $day]) !== [];
    }

    public function hold(string $day, array $serviceIds, int $wanted, int $running, \DateTimeImmutable $now): void
    {
        $this->transactions->transaction(function () use ($day, $serviceIds, $wanted, $running, $now): void {
            $this->connection->execute(
                'INSERT INTO hosting_suspension_holds (day, wanted, active, held_at) VALUES (:day, :wanted, :active, :at)',
                ['day' => $day, 'wanted' => $wanted, 'active' => $running, 'at' => self::utc($now)],
            );
            foreach ($serviceIds as $id) {
                $this->connection->execute('INSERT INTO hosting_suspension_hold_services (day, service_id) VALUES (:day, :id)', ['day' => $day, 'id' => $id]);
            }
        });
    }

    public function waitingHold(string $sinceDay): ?array
    {
        $hold = $this->repository->fetchAll('SELECT day, wanted, active, released_at FROM hosting_suspension_holds WHERE day >= :day ORDER BY day DESC LIMIT 1', ['day' => $sinceDay])[0] ?? null;
        if ($hold === null || ($hold['released_at'] ?? null) !== null) {
            return null;
        }
        $day = Row::string($hold, 'day');

        return [
            'day' => $day,
            'wanted' => Row::int($hold, 'wanted'),
            'running' => Row::int($hold, 'active'),
            'services' => array_map(static fn (array $row): array => ['domain' => Row::string($row, 'domain'), 'paid_until' => HostingTermRow::time($row, 'paid_until')], $this->repository->fetchAll(
                'SELECT s.domain, s.paid_until FROM hosting_suspension_hold_services l JOIN hosting_services s ON s.id = l.service_id WHERE l.day = :day ORDER BY s.paid_until, s.domain LIMIT 500',
                ['day' => $day],
            )),
        ];
    }

    public function release(string $day, string $staffId, \DateTimeImmutable $now): ?int
    {
        if ($this->connection->execute(
            'UPDATE hosting_suspension_holds SET released_at = :at, released_by = :staff WHERE day = :day AND released_at IS NULL',
            ['at' => self::utc($now), 'staff' => $staffId, 'day' => $day],
        ) !== 1) {
            return null;
        }

        return Row::int($this->repository->fetchAll('SELECT COUNT(*) AS n FROM hosting_suspension_hold_services WHERE day = :day', ['day' => $day])[0] ?? [], 'n');
    }

    public function nextSync(\DateTimeImmutable $now): ?HostingSync
    {
        $row = $this->repository->fetchAll(
            'SELECT ' . HostingTermRow::COLUMNS . ", s.sync_tries, w.reasons, w.server_reason, w.unsaid
             FROM hosting_services s LEFT JOIN (
                SELECT x.service_id, GROUP_CONCAT(x.reason ORDER BY x.reason) AS reasons, MIN(x.server_reason) AS server_reason,
                    MAX(x.reason <> 'billing') AS by_staff, MAX(x.reason <> 'billing' AND x.suspended_at IS NULL) AS unsaid
                FROM hosting_suspensions x WHERE x.closed_at IS NULL GROUP BY x.service_id) w ON w.service_id = s.id
             WHERE s.sync_at <= :now AND " . HostingTermRow::LIVE . ' ORDER BY COALESCE(w.by_staff, 0) DESC, w.reasons IS NOT NULL, s.sync_at, s.id LIMIT 1',
            ['now' => self::utc($now)],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }
        $reasons = is_string($row['reasons'] ?? null) ? explode(',', $row['reasons']) : [];

        return new HostingSync(HostingTermRow::map($row)->service, $reasons, $reasons === [] ? null : Row::string($row, 'server_reason'), Row::int($row, 'sync_tries'), $reasons !== [] && Row::int($row, 'unsaid') === 1);
    }

    public function settled(string $serviceId, bool $suspended, \DateTimeImmutable $now, ?\Closure $email, bool $tellsStop = false): bool
    {
        return $this->transactions->transaction(function () use ($serviceId, $suspended, $now, $email, $tellsStop): bool {
            $state = $this->repository->fetchAll('SELECT s.state FROM hosting_services s WHERE s.id = :id AND ' . HostingTermRow::LIVE . ' FOR UPDATE', ['id' => $serviceId])[0]['state'] ?? null;
            if ($state === null) {
                return false;
            }
            $open = $this->repository->fetchAll("SELECT reason <> 'billing' AND suspended_at IS NULL AS unsaid FROM hosting_suspensions WHERE service_id = :id AND closed_at IS NULL FOR UPDATE", ['id' => $serviceId]);
            $wanted = $open !== [];
            $stopped = array_filter($open, static fn (array $row): bool => Row::int($row, 'unsaid') === 1) !== [];
            $new = $suspended ? ServiceState::Suspended->value : ServiceState::Active->value;
            if ($state !== $new) {
                $this->connection->execute('UPDATE hosting_services SET state = :state, state_changed_at = :at WHERE id = :id', ['state' => $new, 'at' => self::utc($now), 'id' => $serviceId]);
            }
            if ($wanted !== $suspended || $stopped !== $tellsStop) {
                // Paid, lifted, or stopped by staff, while the server was being told: look again.
                $this->sync($serviceId, $now);

                return false;
            }
            if ($suspended) {
                $this->connection->execute('UPDATE hosting_suspensions SET suspended_at = :at WHERE service_id = :id AND closed_at IS NULL AND suspended_at IS NULL', ['at' => self::utc($now), 'id' => $serviceId]);
            }
            $this->connection->execute('UPDATE hosting_services SET sync_at = NULL, sync_tries = 0, sync_code = NULL WHERE id = :id', ['id' => $serviceId]);
            if (($state !== $new || $tellsStop) && $email !== null) {
                $email();
            }

            return $state !== $new;
        }) === true;
    }

    public function postpone(string $serviceId, \DateTimeImmutable $until, ?string $code, bool $counts): void
    {
        $this->connection->execute(
            'UPDATE hosting_services SET sync_at = :until, sync_code = :code, sync_tries = LEAST(sync_tries + :more, 1000) WHERE id = :id AND sync_at IS NOT NULL',
            ['until' => self::utc($until), 'code' => $code, 'more' => $counts ? 1 : 0, 'id' => $serviceId],
        );
    }

    public function toEnd(\DateTimeImmutable $now, int $limit): array
    {
        return self::ids($this->repository->fetchAll(
            'SELECT s.id FROM hosting_services s WHERE ' . self::OVER . ' ORDER BY s.paid_until, s.id LIMIT ' . max(1, min(500, $limit)),
            self::overAt($now),
        ));
    }

    public function end(string $serviceId, \DateTimeImmutable $now, ?\Closure $email): bool
    {
        return $this->transactions->transaction(function () use ($serviceId, $now, $email): bool {
            // The reason stays open: the account is still suspended on the server.
            $ended = $this->connection->execute(
                "UPDATE hosting_services s SET s.state = 'terminated', s.state_changed_at = :at, s.sync_at = NULL WHERE s.id = :id AND " . self::OVER,
                ['at' => self::utc($now), 'id' => $serviceId] + self::overAt($now),
            ) === 1;
            if ($ended) {
                $this->connection->execute(
                    'INSERT INTO hosting_closures (id, service_id, ended_at, kept_until) VALUES (:id, :service, :at, :kept)',
                    ['id' => bin2hex(random_bytes(16)), 'service' => $serviceId, 'at' => self::utc($now), 'kept' => self::utc($now->modify('+' . EndedHosting::KEEP_DAYS . ' days'))],
                );
            }
            if ($ended && $email !== null) {
                $email();
            }

            return $ended;
        }) === true;
    }

    public function toWarn(\DateTimeImmutable $now, int $limit): array
    {
        return self::ids($this->repository->fetchAll(
            'SELECT s.id FROM hosting_services s WHERE ' . HostingTermRow::LIVE . ' AND s.renew = 0 AND s.paid_until > :now AND s.paid_until <= :soon
               AND NOT EXISTS (SELECT 1 FROM hosting_ending_notices n WHERE n.service_id = s.id AND n.term_end = s.paid_until)
             ORDER BY s.paid_until, s.id LIMIT ' . max(1, min(500, $limit)),
            ['now' => self::utc($now), 'soon' => self::utc($now->modify('+7 days'))],
        ));
    }

    public function warned(string $serviceId, \DateTimeImmutable $termEnd, \DateTimeImmutable $now, ?\Closure $email): bool
    {
        return $this->transactions->transaction(function () use ($serviceId, $termEnd, $now, $email): bool {
            if ($this->connection->execute(
                'INSERT INTO hosting_ending_notices (service_id, term_end, emailed, sent_at)
                 SELECT s.id, s.paid_until, :emailed, :at FROM hosting_services s WHERE s.id = :id AND s.renew = 0 AND s.paid_until = :end
                   AND NOT EXISTS (SELECT 1 FROM hosting_ending_notices n WHERE n.service_id = s.id AND n.term_end = s.paid_until)',
                ['emailed' => $email === null ? 0 : 1, 'at' => self::utc($now), 'id' => $serviceId, 'end' => self::utc($termEnd)],
            ) !== 1) {
                return false;
            }
            if ($email !== null) {
                $email();
            }

            return true;
        }) === true;
    }

    public function facts(string $serviceId): ?HostingStateFacts
    {
        $row = $this->repository->fetchAll(
            'SELECT s.id, s.account_id, s.domain, s.plan_name, s.paid_until, s.renew, (SELECT i.number' . self::UNPAID . ' LIMIT 1) AS invoice,
                (SELECT i.total_minor' . self::UNPAID . ' LIMIT 1) AS total, (SELECT i.currency' . self::UNPAID . " LIMIT 1) AS currency, idn.email, idn.full_name, " . HostingTermRow::EXTRA . " AS extra_days,
                (SELECT x.cause FROM hosting_suspensions x WHERE x.service_id = s.id AND x.closed_at IS NULL AND x.reason <> 'billing' ORDER BY x.opened_at LIMIT 1) AS cause
             FROM hosting_services s LEFT JOIN identities idn ON idn.id = (
                SELECT m.identity_id FROM account_members m JOIN identities i2 ON i2.id = m.identity_id
                WHERE m.account_id = s.account_id AND m.role = 'owner' AND i2.status = 'active' ORDER BY m.created_at, m.identity_id LIMIT 1)
             WHERE s.id = :id AND s.paid_until IS NOT NULL",
            ['id' => $serviceId],
        )[0] ?? null;

        return $row === null ? null : new HostingStateFacts(
            Row::string($row, 'id'),
            Row::string($row, 'account_id'),
            Row::string($row, 'domain'),
            Row::string($row, 'plan_name'),
            HostingTermRow::time($row, 'paid_until'),
            Row::int($row, 'renew') === 1,
            is_string($row['invoice'] ?? null) ? $row['invoice'] : null,
            ($row['total'] ?? null) === null ? null : Row::int($row, 'total'),
            is_string($row['currency'] ?? null) ? Currency::from($row['currency']) : null,
            is_string($row['email'] ?? null) ? $row['email'] : null,
            is_string($row['full_name'] ?? null) ? $row['full_name'] : '',
            Row::int($row, 'extra_days'),
            is_string($row['cause'] ?? null) ? StopCause::from($row['cause']) : null,
        );
    }

    public function setRenew(string $accountId, string $serviceId, bool $renew, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            'UPDATE hosting_services s SET s.renew = :renew WHERE s.id = :id AND s.account_id = :account AND s.renew <> :same AND ' . HostingTermRow::LIVE . ' AND s.paid_until > :now',
            ['renew' => $renew ? 1 : 0, 'same' => $renew ? 1 : 0, 'id' => $serviceId, 'account' => $accountId, 'now' => self::utc($now)],
        ) === 1;
    }

    public function stop(string $serviceId, StopCause $cause, string $note, string $staffId, \DateTimeImmutable $now): string
    {
        /** @var self::DONE|self::NOT_FOUND|self::ALREADY */
        return $this->transactions->transaction(function () use ($serviceId, $cause, $note, $staffId, $now): string {
            if (!$this->locked($serviceId)) {
                return self::NOT_FOUND;
            }
            if ($this->repository->fetchAll("SELECT id FROM hosting_suspensions WHERE service_id = :id AND closed_at IS NULL AND reason <> 'billing' FOR UPDATE", ['id' => $serviceId]) !== []) {
                return self::ALREADY;
            }
            $this->connection->execute(
                'INSERT INTO hosting_suspensions (id, service_id, reason, server_reason, opened_at, cause, note, opened_by) VALUES (:id, :service, :reason, :text, :at, :cause, :note, :staff)',
                ['id' => bin2hex(random_bytes(16)), 'service' => $serviceId, 'reason' => $cause->reason(), 'text' => HostingSuspender::STOPPED, 'at' => self::utc($now), 'cause' => $cause->value, 'note' => $note, 'staff' => $staffId],
            );
            $this->sync($serviceId, $now);

            return self::DONE;
        });
    }

    public function lift(string $serviceId, string $note, string $staffId, \DateTimeImmutable $now): string
    {
        /** @var self::DONE|self::NOT_FOUND|self::ALREADY */
        return $this->transactions->transaction(function () use ($serviceId, $note, $staffId, $now): string {
            // Also after it ended: it can only come back once the stop is lifted (HO-85).
            if ($this->repository->fetchAll("SELECT id FROM hosting_services WHERE id = :id AND state IN ('active', 'suspended', 'terminated') FOR UPDATE", ['id' => $serviceId]) === []) {
                return self::NOT_FOUND;
            }
            if ($this->connection->execute(
                "UPDATE hosting_suspensions SET closed_at = :at, close_code = 'lifted', closed_by = :staff, close_note = :note WHERE service_id = :id AND closed_at IS NULL AND reason <> 'billing'",
                ['at' => self::utc($now), 'staff' => $staffId, 'note' => $note, 'id' => $serviceId],
            ) === 0) {
                return self::ALREADY;
            }
            $this->sync($serviceId, $now);

            return self::DONE;
        });
    }

    public function giveDays(string $serviceId, int $days, string $note, string $staffId, \DateTimeImmutable $now, \Closure $email): string
    {
        /** @var self::DONE|self::NOT_FOUND|self::ALREADY|self::NOTHING_DUE */
        return $this->transactions->transaction(function () use ($serviceId, $days, $note, $staffId, $now, $email): string {
            if (!$this->locked($serviceId)) {
                return self::NOT_FOUND;
            }
            $row = $this->repository->fetchAll(
                "SELECT s.paid_until, EXISTS (SELECT 1 FROM hosting_extra_days d WHERE d.service_id = s.id AND d.term_end = s.paid_until) AS given
                 FROM hosting_services s JOIN hosting_renewals r ON r.live_service = s.id AND r.term_start = s.paid_until AND r.state = 'invoiced'
                 JOIN invoices i ON i.order_id = r.order_id WHERE s.id = :id AND s.renew = 1 AND i.status = 'unpaid' AND " . InvoiceDeadline::INVOICE . " > :now FOR UPDATE",
                ['id' => $serviceId, 'now' => self::utc($now)],
            )[0] ?? null;
            if ($row === null) {
                return self::NOTHING_DUE;
            }
            if (Row::int($row, 'given') === 1) {
                return self::ALREADY;
            }
            $end = HostingTermRow::time($row, 'paid_until');
            $this->connection->execute(
                'INSERT INTO hosting_extra_days (service_id, term_end, days, note, given_by, given_at) VALUES (:id, :end, :days, :note, :staff, :at)',
                ['id' => $serviceId, 'end' => self::utc($end), 'days' => $days, 'note' => $note, 'staff' => $staffId, 'at' => self::utc($now)],
            );
            $runs = $end->modify('+' . (RenewalReminder::SUSPEND_DAYS + $days) . ' days') > $now;
            if ($runs && $this->connection->execute(
                "UPDATE hosting_suspensions SET closed_at = :at, close_code = 'withdrawn' WHERE service_id = :id AND reason = 'billing' AND closed_at IS NULL",
                ['at' => self::utc($now), 'id' => $serviceId],
            ) === 1) {
                $this->sync($serviceId, $now);
            }
            $email($runs);

            return self::DONE;
        });
    }

    private function locked(string $serviceId): bool
    {
        return $this->repository->fetchAll('SELECT s.id FROM hosting_services s WHERE s.id = :id AND ' . HostingTermRow::LIVE . ' FOR UPDATE', ['id' => $serviceId]) !== [];
    }

    private function sync(string $serviceId, \DateTimeImmutable $now): void
    {
        $this->connection->execute('UPDATE hosting_services SET sync_at = :at, sync_tries = 0, sync_code = NULL WHERE id = :id AND state <> \'terminated\'', ['at' => self::utc($now), 'id' => $serviceId]);
    }

    /** @return array{over: string, late: string, told: string} */
    private static function dueAt(\DateTimeImmutable $now): array
    {
        return ['over' => self::utc($now), 'late' => self::utc($now->modify('-' . RenewalReminder::SUSPEND_DAYS . ' days')), 'told' => self::utc($now->modify('-' . self::TOLD_DAYS . ' days'))];
    }

    /** @return array{over: string, ended: string} */
    private static function overAt(\DateTimeImmutable $now): array
    {
        return ['over' => self::utc($now), 'ended' => self::utc($now->modify('-' . RenewalReminder::END_DAYS . ' days'))];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private static function ids(array $rows): array
    {
        return array_map(static fn (array $row): string => Row::string($row, 'id'), $rows);
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
