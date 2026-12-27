<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\HostingServiceStore;
use PaxofiCloud\Application\Hosting\HostingService;
use PaxofiCloud\Application\Hosting\HostingServiceLine;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL hosting services (migration 0076; THREAT-MODEL-HOSTING.md HO-9, HO-31). */
final readonly class MysqlHostingServiceStore implements HostingServiceStore
{
    private const string SERVICE = 'SELECT id, account_id, order_id, line_no, domain, plan_id, package, cycle, server_id, user_name, state, simulated FROM hosting_services';

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function line(string $orderId, int $lineNo): ?HostingServiceLine
    {
        $row = $this->repository->fetchAll(
            "SELECT o.account_id, l.domain, h.domain_source, h.plan_id, h.package, h.cycle,
                (SELECT i.email FROM account_members m JOIN identities i ON i.id = m.identity_id
                 WHERE m.account_id = o.account_id AND m.role = 'owner' AND i.status = 'active' ORDER BY m.created_at, m.identity_id LIMIT 1) AS email,
                (SELECT j.state FROM order_lines d JOIN provisioning_jobs j ON j.order_id = d.order_id AND j.line_no = d.line_no
                 WHERE d.order_id = l.order_id AND d.domain = l.domain AND d.kind = 'domain_register' LIMIT 1) AS registration
             FROM order_lines l JOIN orders o ON o.id = l.order_id JOIN order_line_hosting h ON h.order_id = l.order_id AND h.line_no = l.line_no
             WHERE l.order_id = :order AND l.line_no = :line AND l.kind = 'hosting_create'",
            ['order' => $orderId, 'line' => $lineNo],
        )[0] ?? null;

        return $row === null ? null : new HostingServiceLine(
            Row::string($row, 'account_id'),
            Row::string($row, 'domain'),
            DomainSource::from(Row::string($row, 'domain_source')),
            Row::string($row, 'plan_id'),
            Row::string($row, 'package'),
            BillingCycle::from(Row::string($row, 'cycle')),
            is_string($row['email'] ?? null) ? $row['email'] : null,
            is_string($row['registration'] ?? null) ? JobState::from($row['registration']) : null,
        );
    }

    public function forLine(string $orderId, int $lineNo): ?HostingService
    {
        return self::map($this->repository->fetchAll(self::SERVICE . " WHERE order_id = :order AND line_no = :line AND state <> 'abandoned'", ['order' => $orderId, 'line' => $lineNo])[0] ?? null);
    }

    public function reserve(HostingService $service, \DateTimeImmutable $at): string
    {
        try {
            /** @var self::RESERVED */
            return $this->transactions->transaction(function () use ($service, $at): string {
                // A job that failed created nothing (PV-7: an uncertain one goes to staff, who check first), so its name is free.
                $this->connection->execute(
                    "UPDATE hosting_services s SET s.state = 'abandoned', s.state_changed_at = :at
                     WHERE s.domain = :domain AND s.state = 'creating'
                       AND EXISTS (SELECT 1 FROM provisioning_jobs j WHERE j.order_id = s.order_id AND j.line_no = s.line_no AND j.state = 'failed')",
                    ['at' => self::utc($at), 'domain' => $service->domain],
                );
                $this->connection->execute(
                    'INSERT INTO hosting_services (id, account_id, order_id, line_no, domain, plan_id, package, cycle, server_id, user_name, state, simulated, created_at, state_changed_at)
                     VALUES (:id, :account, :order, :line, :domain, :plan, :package, :cycle, :server, :user, :state, :simulated, :created, :changed)',
                    [
                        'id' => $service->id, 'account' => $service->accountId, 'order' => $service->orderId, 'line' => $service->lineNo, 'domain' => $service->domain,
                        'plan' => $service->planId, 'package' => $service->package, 'cycle' => $service->cycle->value, 'server' => $service->serverId, 'user' => $service->userName,
                        'state' => ServiceState::Creating->value, 'simulated' => $service->simulated ? 1 : 0, 'created' => self::utc($at), 'changed' => self::utc($at),
                    ],
                );

                return self::RESERVED;
            });
        } catch (\RuntimeException $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062) {
                    return str_contains($cause->getMessage(), 'uq_hosting_services_user') ? self::USER_TAKEN : self::DOMAIN_TAKEN;
                }
            }
            throw $e;
        }
    }

    public function activate(string $id, \DateTimeImmutable $paidUntil, \DateTimeImmutable $at): bool
    {
        return $this->connection->execute(
            // HO-40: the plan and price of this term, as sold.
            "UPDATE hosting_services s JOIN orders o ON o.id = s.order_id
             JOIN order_lines l ON l.order_id = s.order_id AND l.line_no = s.line_no JOIN order_line_hosting h ON h.order_id = s.order_id AND h.line_no = s.line_no
             SET s.state = 'active', s.activated_at = :activated, s.paid_until = :until, s.state_changed_at = :at,
                 s.plan_name = h.plan_name, s.term_started_at = :started, s.term_price_minor = l.price_minor, s.currency = o.currency
             WHERE s.id = :id AND s.state = 'creating'",
            ['id' => $id, 'activated' => self::utc($at), 'until' => self::utc($paidUntil), 'at' => self::utc($at), 'started' => self::utc($at)],
        ) === 1;
    }

    public function liveCounts(): array
    {
        $counts = [];
        foreach ($this->repository->fetchAll("SELECT server_id, COUNT(*) AS n FROM hosting_services WHERE state IN ('creating', 'active', 'suspended', 'terminated') AND removed_at IS NULL GROUP BY server_id") as $row) {
            $counts[Row::string($row, 'server_id')] = Row::int($row, 'n');
        }

        return $counts;
    }

    public function find(string $accountId, string $id): ?HostingService
    {
        return self::map($this->repository->fetchAll(self::SERVICE . ' WHERE id = :id AND account_id = :account', ['id' => $id, 'account' => $accountId])[0] ?? null);
    }

    public function listFor(string $accountId): array
    {
        return array_map(static fn (array $row): array => [
            'id' => is_string($row['id'] ?? null) ? $row['id'] : null,
            'domain' => Row::string($row, 'domain'),
            'plan' => Row::string($row, 'plan'),
            'cycle' => Row::string($row, 'cycle'),
            'state' => is_string($row['state'] ?? null) ? $row['state'] : ServiceState::Creating->value,
            'paid_until' => self::time($row, 'paid_until'),
            'simulated' => ($row['simulated'] ?? null) !== null && Row::int($row, 'simulated') === 1,
            'change' => is_string($row['change_plan'] ?? null) ? ['plan' => $row['change_plan'], 'state' => Row::string($row, 'change_state')] : null,
            'renews' => ($row['renew'] ?? null) === null || Row::int($row, 'renew') === 1,
            'stopped_for' => match (true) {
                ($row['state'] ?? null) !== ServiceState::Suspended->value => null,
                Row::int($row, 'stopped_other') === 0 => 'unpaid',
                default => 'other',
            },
            'stop_cause' => is_string($row['stop_cause'] ?? null) ? $row['stop_cause'] : null,
            'closure' => is_string($row['kept_until'] ?? null) ? ['kept_until' => HostingTermRow::time($row, 'kept_until'), 'held' => Row::int($row, 'kept_longer') === 1, 'comeback' => is_string($row['comeback'] ?? null) ? $row['comeback'] : null, 'pay_until' => self::time($row, 'comeback_until')] : null,
            'removed_at' => self::time($row, 'removed_at'),
            'extra_days' => ($row['extra_days'] ?? null) === null ? 0 : Row::int($row, 'extra_days'),
            'renewal' => is_string($row['renewal_invoice'] ?? null) ? [
                'invoice_number' => $row['renewal_invoice'],
                'total' => Row::int($row, 'renewal_total'),
                'price' => Row::int($row, 'renewal_price'),
                'last_price' => Row::int($row, 'term_price_minor'),
                'currency' => Row::string($row, 'renewal_currency'),
                'paying' => Row::int($row, 'renewal_paying') === 1,
            ] : null,
        ], $this->repository->fetchAll(
            // Everything paid for that did not fail: a customer sees "being set up" from the moment they pay.
            "SELECT s.id, l.domain, COALESCE(s.plan_name, h.plan_name) AS plan, h.cycle, s.state, s.paid_until, s.removed_at, s.simulated, s.renew, c.plan_name AS change_plan, c.state AS change_state,
                EXISTS (SELECT 1 FROM hosting_suspensions x WHERE x.service_id = s.id AND x.closed_at IS NULL AND x.reason <> 'billing') AS stopped_other,
                (SELECT x.cause FROM hosting_suspensions x WHERE x.service_id = s.id AND x.closed_at IS NULL AND x.reason <> 'billing' LIMIT 1) AS stop_cause, " . HostingTermRow::EXTRA . " AS extra_days,
                s.term_price_minor, r.price_minor AS renewal_price, ri.number AS renewal_invoice, ri.total_minor AS renewal_total, ri.currency AS renewal_currency,
                EXISTS (SELECT 1 FROM payment_attempts a WHERE a.invoice_id = ri.id AND a.state IN ('initiated', 'pending', 'unknown')) AS renewal_paying,
                cl.kept_until, " . MysqlHostingClosureStore::HELD . " AS kept_longer, " . MysqlHostingClosureStore::COMEBACK . " AS comeback, ri.expires_at AS comeback_until
             FROM orders o
             JOIN order_lines l ON l.order_id = o.id AND l.kind = 'hosting_create'
             JOIN order_line_hosting h ON h.order_id = l.order_id AND h.line_no = l.line_no
             LEFT JOIN hosting_services s ON s.order_id = l.order_id AND s.line_no = l.line_no AND s.state <> 'abandoned'
             LEFT JOIN hosting_plan_changes c ON c.live_service = s.id AND c.state IN ('ordered', 'applying', 'crediting')
               AND NOT EXISTS (SELECT 1 FROM orders e WHERE e.id = c.order_id AND e.status IN ('cancelled', 'expired', 'failed'))
             LEFT JOIN hosting_closures cl ON cl.open_service = s.id AND s.state = 'terminated'
             LEFT JOIN hosting_renewals r ON r.live_service = s.id AND r.state = 'invoiced' AND (r.id = cl.comeback_renewal_id OR (s.state <> 'terminated' AND r.term_start = s.paid_until))
             LEFT JOIN invoices ri ON ri.order_id = r.order_id AND ri.status = 'unpaid'
             WHERE o.account_id = :account AND o.status IN ('paid', 'fraud_review', 'fulfilling', 'fulfilled', 'partially_fulfilled')
               AND NOT EXISTS (SELECT 1 FROM provisioning_jobs j WHERE j.order_id = l.order_id AND j.line_no = l.line_no AND j.state = 'failed')
             ORDER BY o.placed_at DESC, l.line_no LIMIT 200",
            ['account' => $accountId],
        ));
    }

    public function search(string $domain, int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'id' => Row::string($row, 'id'),
            'account_id' => Row::string($row, 'account_id'),
            'order_id' => Row::string($row, 'order_id'),
            'order_number' => Row::string($row, 'number'),
            'domain' => Row::string($row, 'domain'),
            'plan' => Row::string($row, 'plan_name'),
            'package' => Row::string($row, 'package'),
            'cycle' => Row::string($row, 'cycle'),
            'state' => Row::string($row, 'state'),
            'server' => Row::string($row, 'server'),
            'user_name' => Row::string($row, 'user_name'),
            'simulated' => Row::int($row, 'simulated') === 1,
            'created_at' => new \DateTimeImmutable(Row::string($row, 'created_at'), new \DateTimeZone('UTC')),
            'paid_until' => self::time($row, 'paid_until'),
            'change' => is_string($row['change_plan'] ?? null) ? ['plan' => $row['change_plan'], 'state' => Row::string($row, 'change_state'), 'code' => is_string($row['change_code'] ?? null) ? $row['change_code'] : null] : null,
            'credit_stuck' => Row::int($row, 'credit_stuck') === 1,
            'renewal_invoice' => is_string($row['renewal_invoice'] ?? null) ? $row['renewal_invoice'] : null,
            'renewal_refunded' => match (true) {
                Row::int($row, 'taken_back') === 1 => 'before_start',
                Row::int($row, 'refunded_later') === 1 => 'after_start',
                default => null,
            },
            'renews' => Row::int($row, 'renew') === 1,
            'stop_reasons' => is_string($row['stop_reasons'] ?? null) ? explode(',', $row['stop_reasons']) : [],
            // HO-64: the server does not match yet, and why the last try failed.
            'extra_days' => Row::int($row, 'extra_days'),
            'removed_at' => self::time($row, 'removed_at'),
            'stop' => is_string($row['stop_cause'] ?? null) ? ['cause' => $row['stop_cause'], 'note' => Row::string($row, 'stop_note'), 'by' => is_string($row['stop_by'] ?? null) ? $row['stop_by'] : null, 'at' => HostingTermRow::time($row, 'stop_at')] : null,
            'closure' => is_string($row['kept_until'] ?? null) ? [
                'kept_until' => HostingTermRow::time($row, 'kept_until'),
                'noticed_at' => self::time($row, 'noticed_at'),
                'hold' => is_string($row['held_at'] ?? null) ? ['at' => HostingTermRow::time($row, 'held_at'), 'note' => Row::string($row, 'hold_note'), 'by' => is_string($row['hold_by'] ?? null) ? $row['hold_by'] : null] : null,
                'comeback' => is_string($row['comeback'] ?? null) ? $row['comeback'] : null,
            ] : null,
            'server_waits' => Row::int($row, 'server_waits') === 1,
            'server_code' => is_string($row['sync_code'] ?? null) ? $row['sync_code'] : null,
        ], $this->repository->fetchAll(
            'SELECT s.id, s.account_id, s.order_id, o.number, s.domain, COALESCE(s.plan_name, h.plan_name) AS plan_name, s.package, s.cycle, s.state, v.name AS server, s.user_name, s.simulated, s.created_at, s.paid_until, s.removed_at, s.renew, s.sync_at IS NOT NULL AS server_waits, s.sync_code,
                (SELECT GROUP_CONCAT(x.reason ORDER BY x.reason) FROM hosting_suspensions x WHERE x.service_id = s.id AND x.closed_at IS NULL) AS stop_reasons,
                c.plan_name AS change_plan, c.state AS change_state, c.code AS change_code,
                EXISTS (SELECT 1 FROM hosting_plan_change_credits k JOIN hosting_plan_changes p ON p.id = k.change_id WHERE p.service_id = s.id AND k.result = \'needs_staff\') AS credit_stuck,
                (SELECT ri.number FROM hosting_renewals r JOIN invoices ri ON ri.order_id = r.order_id AND ri.status = \'unpaid\' WHERE r.live_service = s.id AND r.term_start = s.paid_until AND r.state = \'invoiced\') AS renewal_invoice,
                EXISTS (SELECT 1 FROM hosting_renewals r WHERE r.live_service = s.id AND r.term_start = s.paid_until AND r.state = \'taken_back\') AS taken_back,
                EXISTS (SELECT 1 FROM hosting_renewals r WHERE r.service_id = s.id AND r.term_start = s.term_started_at AND r.state = \'paid\' AND ' . MysqlHostingRenewalStore::REFUNDED . ') AS refunded_later,
                ' . HostingTermRow::EXTRA . ' AS extra_days, z.cause AS stop_cause, z.note AS stop_note, z.opened_at AS stop_at, zm.full_name AS stop_by,
                cl.kept_until, cl.noticed_at, hh.held_at, hh.note AS hold_note, hm.full_name AS hold_by, ' . MysqlHostingClosureStore::COMEBACK . ' AS comeback
             FROM hosting_services s LEFT JOIN hosting_plan_changes c ON c.live_service = s.id JOIN orders o ON o.id = s.order_id JOIN order_line_hosting h ON h.order_id = s.order_id AND h.line_no = s.line_no JOIN hosting_servers v ON v.id = s.server_id
                LEFT JOIN hosting_suspensions z ON z.service_id = s.id AND z.closed_at IS NULL AND z.reason <> \'billing\' LEFT JOIN staff_members zm ON zm.id = z.opened_by
                LEFT JOIN hosting_closures cl ON cl.open_service = s.id AND s.state = \'terminated\' LEFT JOIN hosting_closure_holds hh ON hh.open_closure = cl.id LEFT JOIN staff_members hm ON hm.id = hh.held_by
             WHERE s.domain LIKE :prefix ORDER BY s.created_at DESC, s.id LIMIT ' . max(1, min(200, $limit)),
            // The caller lets only letters, digits, dots and dashes through, so there is no wildcard to escape.
            ['prefix' => $domain . '%'],
        ));
    }

    /** @param array<string, mixed>|null $row */
    private static function map(?array $row): ?HostingService
    {
        return $row === null ? null : new HostingService(
            Row::string($row, 'id'),
            Row::string($row, 'account_id'),
            Row::string($row, 'order_id'),
            Row::int($row, 'line_no'),
            Row::string($row, 'domain'),
            Row::string($row, 'plan_id'),
            Row::string($row, 'package'),
            BillingCycle::from(Row::string($row, 'cycle')),
            Row::string($row, 'server_id'),
            Row::string($row, 'user_name'),
            ServiceState::from(Row::string($row, 'state')),
            Row::int($row, 'simulated') === 1,
        );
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
