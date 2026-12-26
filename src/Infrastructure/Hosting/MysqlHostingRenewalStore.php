<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\HostingRenewalStore;
use PaxofiCloud\Application\Hosting\HostingRenewal;
use PaxofiCloud\Application\Hosting\HostingRenewalDue;
use PaxofiCloud\Application\Hosting\UnpaidHostingRenewal;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\RenewalReminder;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL hosting renewals (migration 0083; THREAT-MODEL-HOSTING.md HO-44 to HO-49, HO-57). */
final readonly class MysqlHostingRenewalStore implements HostingRenewalStore
{
    /** An order that ended without being delivered. */
    private const string DEAD = "('cancelled', 'expired', 'failed')";
    /** Refunded in full; when it was completed is in the outer query. */
    public const string REFUNDED = "(SELECT COALESCE(SUM(f.amount_minor), 0) FROM refunds f JOIN invoices fi ON fi.id = f.invoice_id WHERE fi.order_id = r.order_id AND f.state = 'completed')
        >= (SELECT fi.total_minor FROM invoices fi WHERE fi.order_id = r.order_id)";
    private const string RENEWAL = 'SELECT r.id, r.service_id, s.account_id, r.state, r.order_id, r.term_start, s.cycle, s.activated_at FROM hosting_renewals r JOIN hosting_services s ON s.id = r.service_id';
    private const string OWNER = "FROM account_members m JOIN identities i2 ON i2.id = m.identity_id
        WHERE m.account_id = s.account_id AND m.role = 'owner' AND i2.status = 'active' ORDER BY m.created_at, m.identity_id LIMIT 1";
    /** The latest stage whose time has passed, as RenewalReminder::dueStage. */
    private const string STAGE = 'CASE
        WHEN :s_last >= DATE_ADD(r.term_start, INTERVAL 23 + ' . HostingTermRow::EXTRA . " DAY) THEN 'last'
        WHEN :s_late >= DATE_ADD(r.term_start, INTERVAL 2 + " . HostingTermRow::EXTRA . " DAY) THEN 'late'
        WHEN :s_due >= r.term_start THEN 'due'
        WHEN :s_d1 >= DATE_SUB(r.term_start, INTERVAL 1 DAY) THEN 'd1'
        WHEN :s_d7 >= DATE_SUB(r.term_start, INTERVAL 7 DAY) THEN 'd7'
        ELSE 'invoice' END";

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function due(\DateTimeImmutable $now, int $limit, ?string $serviceId = null): array
    {
        return array_map(static fn (array $row): HostingRenewalDue => new HostingRenewalDue(
            HostingTermRow::map($row),
            is_string($row['identity_id'] ?? null) ? $row['identity_id'] : null,
            is_string($row['renewal_id'] ?? null) ? $row['renewal_id'] : null,
        ), $this->repository->fetchAll(
            'SELECT ' . HostingTermRow::COLUMNS . ", mk.id AS renewal_id,
                COALESCE((SELECT b.placed_by FROM orders b JOIN account_members bm ON bm.account_id = s.account_id AND bm.identity_id = b.placed_by
                    JOIN identities bi ON bi.id = b.placed_by AND bi.status = 'active' WHERE b.id = s.order_id LIMIT 1),
                    (SELECT m.identity_id " . self::OWNER . ')) AS identity_id
             FROM hosting_services s LEFT JOIN hosting_renewals mk ON mk.live_service = s.id AND mk.term_start = s.paid_until AND mk.state = \'making\'
             WHERE ' . HostingTermRow::LIVE . ' AND s.renew = 1 AND s.paid_until <= :from AND DATE_ADD(s.paid_until, INTERVAL ' . HostingTermRow::EXTRA . ' DAY) > :until AND (:any = 1 OR s.id = :service)
               AND NOT EXISTS (SELECT 1 FROM hosting_renewals r JOIN orders o ON o.id = r.order_id
                    WHERE r.live_service = s.id AND r.term_start = s.paid_until AND (r.state <> \'invoiced\' OR o.status NOT IN ' . self::DEAD . '))
               AND NOT EXISTS (SELECT 1 FROM hosting_plan_changes c LEFT JOIN orders co ON co.id = c.order_id
                    WHERE c.live_service = s.id AND (c.state = \'applying\' OR (c.state = \'ordered\' AND co.status NOT IN ' . self::DEAD . ')))
             ORDER BY s.paid_until, s.id LIMIT ' . max(1, min(1000, $limit)),
            [
                'from' => self::utc($now->modify('+' . RenewalReminder::INVOICE_DAYS . ' days')),
                'until' => self::utc($now->modify('-' . RenewalReminder::END_DAYS . ' days')),
                'any' => $serviceId === null ? 1 : 0,
                'service' => $serviceId ?? '',
            ],
        ));
    }

    public function reserve(string $serviceId, \DateTimeImmutable $termStart, \DateTimeImmutable $now): ?string
    {
        $id = bin2hex(random_bytes(16));
        try {
            $this->transactions->transaction(function () use ($id, $serviceId, $termStart, $now): void {
                $this->connection->execute(
                    "UPDATE hosting_renewals r JOIN orders o ON o.id = r.order_id SET r.state = 'cancelled'
                     WHERE r.live_service = :service AND r.term_start = :start AND r.state = 'invoiced' AND o.status IN " . self::DEAD,
                    ['service' => $serviceId, 'start' => self::utc($termStart)],
                );
                $this->connection->execute(
                    "INSERT INTO hosting_renewals (id, service_id, term_start, state, created_at) VALUES (:id, :service, :start, 'making', :at)",
                    ['id' => $id, 'service' => $serviceId, 'start' => self::utc($termStart), 'at' => self::utc($now)],
                );
            });
        } catch (\RuntimeException $e) {
            if (self::duplicate($e)) {
                return null;
            }
            throw $e;
        }

        return $id;
    }

    public function invoiced(string $renewalId, string $orderId, int $lineNo, int $priceMinor): bool
    {
        return $this->connection->execute(
            "UPDATE hosting_renewals SET state = 'invoiced', order_id = :order, line_no = :line, price_minor = :price WHERE id = :id AND state = 'making'",
            ['order' => $orderId, 'line' => $lineNo, 'price' => $priceMinor, 'id' => $renewalId],
        ) === 1;
    }

    public function open(string $serviceId): ?HostingRenewal
    {
        return self::map($this->repository->fetchAll(
            self::RENEWAL . " LEFT JOIN orders o ON o.id = r.order_id
             WHERE r.live_service = :service AND r.term_start = s.paid_until AND (r.state = 'making' OR (r.state = 'invoiced' AND o.status NOT IN " . self::DEAD . '))',
            ['service' => $serviceId],
        )[0] ?? null);
    }

    public function forLine(string $orderId, int $lineNo): ?HostingRenewal
    {
        return self::map($this->repository->fetchAll(self::RENEWAL . ' WHERE r.order_id = :order AND r.line_no = :line', ['order' => $orderId, 'line' => $lineNo])[0] ?? null);
    }

    public function book(HostingRenewal $renewal, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        /** @var \DateTimeImmutable|null */
        return $this->transactions->transaction(function () use ($renewal, $now): ?\DateTimeImmutable {
            // The service row is locked first; its present term is kept for HO-57.
            $service = $this->repository->fetchAll(
                'SELECT s.term_started_at, s.term_price_minor FROM hosting_services s WHERE s.id = :id AND ' . HostingTermRow::LIVE . ' AND s.paid_until = :start FOR UPDATE',
                ['id' => $renewal->serviceId, 'start' => self::utc($renewal->termStart)],
            )[0] ?? null;
            $stop = $this->repository->fetchAll(
                "SELECT x.id, x.suspended_at, (SELECT COUNT(*) FROM hosting_suspensions y WHERE y.service_id = x.service_id AND y.reason <> 'billing' AND (y.closed_at IS NULL OR y.closed_at > x.suspended_at)) AS others
                 FROM hosting_suspensions x WHERE x.service_id = :id AND x.reason = 'billing' AND x.closed_at IS NULL FOR UPDATE",
                ['id' => $renewal->serviceId],
            )[0] ?? null;
            $end = $renewal->termEnd();
            if ($stop !== null && is_string($stop['suspended_at'] ?? null) && Row::int($stop, 'others') === 0) {
                // HO-47: the time it was suspended for this invoice is given back.
                $end = $end->modify('+' . max(0, $now->getTimestamp() - HostingTermRow::time($stop, 'suspended_at')->getTimestamp()) . ' seconds');
            }
            // HO-72: so is the time before staff gave more days, unless staff had stopped it as well.
            $end = $end->modify('+' . Row::int($this->repository->fetchAll(
                "SELECT COALESCE(SUM(GREATEST(0, TIMESTAMPDIFF(SECOND, x.suspended_at, x.closed_at))), 0) AS n FROM hosting_suspensions x
                 WHERE x.service_id = :id AND x.reason = 'billing' AND x.close_code = 'withdrawn' AND x.suspended_at IS NOT NULL AND x.opened_at >= :start
                   AND NOT EXISTS (SELECT 1 FROM hosting_suspensions y WHERE y.service_id = x.service_id AND y.reason <> 'billing' AND y.opened_at < x.closed_at AND (y.closed_at IS NULL OR y.closed_at > x.suspended_at))",
                ['id' => $renewal->serviceId, 'start' => self::utc($renewal->termStart)],
            )[0] ?? [], 'n') . ' seconds');
            if ($service === null || $this->connection->execute(
                "UPDATE hosting_renewals SET state = 'paid', booked_at = :at, term_end = :end, prior_started_at = :started, prior_price_minor = :price WHERE id = :id AND state = 'invoiced'",
                ['at' => self::utc($now), 'end' => self::utc($end), 'started' => Row::string($service, 'term_started_at'), 'price' => Row::int($service, 'term_price_minor'), 'id' => $renewal->id],
            ) !== 1) {
                return null;
            }
            $this->connection->execute(
                'UPDATE hosting_services s JOIN hosting_renewals r ON r.service_id = s.id
                 SET s.paid_until = r.term_end, s.term_started_at = r.term_start, s.term_price_minor = r.price_minor WHERE r.id = :id',
                ['id' => $renewal->id],
            ) === 1 ?: throw new \RuntimeException('A renewal did not find its service.');
            if ($stop !== null) {
                // HO-52: the worker brings it back when no other reason is open.
                $this->connection->execute("UPDATE hosting_suspensions SET closed_at = :at, close_code = 'paid' WHERE id = :id", ['at' => self::utc($now), 'id' => Row::string($stop, 'id')]);
                $this->connection->execute('UPDATE hosting_services SET sync_at = :at, sync_tries = 0, sync_code = NULL WHERE id = :id', ['at' => self::utc($now), 'id' => $renewal->serviceId]);
            }

            return $end;
        });
    }

    public function takeBackRefunded(): array
    {
        $taken = [];
        foreach ($this->repository->fetchAll(
            self::RENEWAL . " WHERE r.state = 'paid' AND s.term_started_at = r.term_start AND s.paid_until = r.term_end AND " . self::REFUNDED . "
               AND (SELECT MAX(f.completed_at) FROM refunds f JOIN invoices fi ON fi.id = f.invoice_id WHERE fi.order_id = r.order_id AND f.state = 'completed') < r.term_start
             ORDER BY r.term_start, r.id LIMIT 50",
        ) as $row) {
            $renewal = self::map($row);
            $done = $this->transactions->transaction(function () use ($renewal): bool {
                if ($this->connection->execute(
                    "UPDATE hosting_services s JOIN hosting_renewals r ON r.service_id = s.id
                     SET s.paid_until = r.term_start, s.term_started_at = r.prior_started_at, s.term_price_minor = r.prior_price_minor
                     WHERE r.id = :id AND r.state = 'paid' AND s.term_started_at = r.term_start AND s.paid_until = r.term_end",
                    ['id' => $renewal->id],
                ) !== 1) {
                    return false;
                }

                return $this->connection->execute("UPDATE hosting_renewals SET state = 'taken_back' WHERE id = :id AND state = 'paid'", ['id' => $renewal->id]) === 1;
            });
            if ($done === true) {
                $taken[] = $renewal;
            }
        }

        return $taken;
    }

    public function toRemind(\DateTimeImmutable $now, int $limit): array
    {
        $at = self::utc($now);

        return array_map(static fn (array $row): UnpaidHostingRenewal => new UnpaidHostingRenewal(
            Row::string($row, 'id'),
            Row::string($row, 'domain'),
            Row::string($row, 'plan_name'),
            Row::string($row, 'number'),
            Row::int($row, 'total_minor'),
            Row::int($row, 'price_minor'),
            Row::int($row, 'term_price_minor'),
            Currency::from(Row::string($row, 'currency')),
            HostingTermRow::time($row, 'term_start'),
            is_string($row['email'] ?? null) ? $row['email'] : null,
            is_string($row['full_name'] ?? null) ? $row['full_name'] : '',
            Row::int($row, 'extra_days'),
            Row::int($row, 'from_credit') === 1,
        ), $this->repository->fetchAll(
            'SELECT r.id, s.domain, s.plan_name, i.number, i.total_minor, r.price_minor, s.term_price_minor, i.currency, r.term_start, idn.email, idn.full_name, ' . HostingTermRow::EXTRA . ' AS extra_days, ' . MysqlHostingCreditRenewalStore::ON . ' AS from_credit
             FROM hosting_renewals r JOIN hosting_services s ON s.id = r.service_id JOIN invoices i ON i.order_id = r.order_id
             LEFT JOIN identities idn ON idn.id = (SELECT m.identity_id ' . self::OWNER . ")
             WHERE r.state = 'invoiced' AND i.status = 'unpaid' AND " . HostingTermRow::LIVE . ' AND s.paid_until = r.term_start AND DATE_ADD(r.term_start, INTERVAL ' . HostingTermRow::EXTRA . ' DAY) > :until
               AND NOT EXISTS (SELECT 1 FROM payment_attempts a WHERE a.invoice_id = i.id AND a.state IN (\'initiated\', \'pending\', \'unknown\'))
               AND NOT EXISTS (SELECT 1 FROM hosting_renewal_reminders m WHERE m.renewal_id = r.id AND m.stage = ' . self::STAGE . ')
             ORDER BY r.term_start, r.id LIMIT ' . max(1, min(500, $limit)),
            ['until' => self::utc($now->modify('-' . RenewalReminder::END_DAYS . ' days')), 's_last' => $at, 's_late' => $at, 's_due' => $at, 's_d1' => $at, 's_d7' => $at],
        ));
    }

    public function reminded(string $renewalId, string $stage, \DateTimeImmutable $now, ?\Closure $email): bool
    {
        try {
            $this->transactions->transaction(function () use ($renewalId, $stage, $now, $email): void {
                $this->connection->execute(
                    'INSERT INTO hosting_renewal_reminders (renewal_id, stage, emailed, sent_at) VALUES (:id, :stage, :emailed, :at)',
                    ['id' => $renewalId, 'stage' => $stage, 'emailed' => $email === null ? 0 : 1, 'at' => self::utc($now)],
                );
                if ($email !== null) {
                    $email();
                }
            });
        } catch (\RuntimeException $e) {
            if (self::duplicate($e)) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * @param array<string, mixed>|null $row
     * @return ($row is null ? null : HostingRenewal)
     */
    private static function map(?array $row): ?HostingRenewal
    {
        return $row === null ? null : new HostingRenewal(
            Row::string($row, 'id'),
            Row::string($row, 'service_id'),
            Row::string($row, 'account_id'),
            Row::string($row, 'state'),
            is_string($row['order_id'] ?? null) ? $row['order_id'] : null,
            HostingTermRow::time($row, 'term_start'),
            BillingCycle::from(Row::string($row, 'cycle')),
            HostingTermRow::time($row, 'activated_at'),
        );
    }

    private static function duplicate(\RuntimeException $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && preg_match('/uq_hosting_renewals_term|hosting_renewal_reminders\.PRIMARY/', $cause->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
