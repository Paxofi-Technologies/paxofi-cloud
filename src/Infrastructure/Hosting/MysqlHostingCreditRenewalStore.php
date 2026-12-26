<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\HostingCreditRenewalStore;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewOutcome;
use PaxofiCloud\Application\Hosting\HostingCreditCandidate;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL choices and tries of "Renew from account credit" (migration 0085; THREAT-MODEL-HOSTING.md HO-46, HO-74). */
final readonly class MysqlHostingCreditRenewalStore implements HostingCreditRenewalStore
{
    /** The newest choice for service `s`, made under its own account. */
    private const string CHOICE = '(SELECT c2.id FROM hosting_credit_renewals c2 WHERE c2.service_id = s.id AND c2.account_id = s.account_id ORDER BY c2.changed_at DESC, c2.id DESC LIMIT 1)';
    /** Whether it is on for service `s`. */
    public const string ON = 'COALESCE((SELECT c1.enabled FROM hosting_credit_renewals c1 WHERE c1.id = ' . self::CHOICE . '), 0)';

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function forAccount(string $accountId): array
    {
        $services = [];
        foreach ($this->repository->fetchAll(
            'SELECT s.id, s.renew, ' . self::ON . " AS enabled,
                (SELECT x.outcome FROM hosting_credit_renewal_runs x WHERE x.service_id = s.id AND x.term_end = s.paid_until AND x.finished_at IS NOT NULL ORDER BY x.run_date DESC LIMIT 1) AS last_outcome
             FROM hosting_services s WHERE s.account_id = :account AND " . HostingTermRow::LIVE . ' ORDER BY s.created_at DESC, s.id LIMIT 200',
            ['account' => $accountId],
        ) as $row) {
            $services[Row::string($row, 'id')] = [
                'enabled' => Row::int($row, 'enabled') === 1,
                'renews' => Row::int($row, 'renew') === 1,
                'last_outcome' => is_string($row['last_outcome'] ?? null) ? $row['last_outcome'] : null,
            ];
        }

        return $services;
    }

    public function record(string $serviceId, string $accountId, string $actorId, bool $enabled, string $termsVersion, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'INSERT INTO hosting_credit_renewals (id, service_id, account_id, actor_id, enabled, terms_version, changed_at) VALUES (:id, :service, :account, :actor, :enabled, :terms, :at)',
            ['id' => bin2hex(random_bytes(16)), 'service' => $serviceId, 'account' => $accountId, 'actor' => $actorId, 'enabled' => $enabled ? 1 : 0, 'terms' => $termsVersion, 'at' => self::utc($at)],
        );
    }

    public function due(\DateTimeImmutable $now, int $limit): array
    {
        return array_map(static fn (array $row): HostingCreditCandidate => new HostingCreditCandidate(
            Row::string($row, 'id'),
            Row::string($row, 'account_id'),
            Row::string($row, 'domain'),
            Row::string($row, 'plan_name'),
            HostingTermRow::time($row, 'paid_until'),
            Row::string($row, 'order_id'),
            Row::string($row, 'number'),
            Money::of(Row::int($row, 'total_minor'), Row::string($row, 'currency')),
            Row::string($row, 'actor_id'),
            ($row['actor_status'] ?? null) === 'active',
            is_string($row['email'] ?? null) ? $row['email'] : null,
            is_string($row['full_name'] ?? null) ? $row['full_name'] : '',
        ), $this->repository->fetchAll(
            'SELECT s.id, s.account_id, s.domain, s.plan_name, s.paid_until, r.order_id, i.number, i.total_minor, i.currency, c.actor_id, ai.status AS actor_status, idn.email, idn.full_name
             FROM hosting_services s
             JOIN hosting_credit_renewals c ON c.id = ' . self::CHOICE . " AND c.enabled = 1
             JOIN identities ai ON ai.id = c.actor_id
             JOIN hosting_renewals r ON r.live_service = s.id AND r.term_start = s.paid_until AND r.state = 'invoiced'
             JOIN invoices i ON i.order_id = r.order_id AND i.status = 'unpaid' AND " . InvoiceDeadline::INVOICE . " > :open
             LEFT JOIN identities idn ON idn.id = (
                SELECT m.identity_id FROM account_members m JOIN identities i2 ON i2.id = m.identity_id
                WHERE m.account_id = s.account_id AND m.role = 'owner' AND i2.status = 'active' ORDER BY m.created_at, m.identity_id LIMIT 1)
             WHERE " . HostingTermRow::LIVE . " AND s.renew = 1 AND s.paid_until <= :from
               AND NOT EXISTS (SELECT 1 FROM payment_attempts a WHERE a.invoice_id = i.id AND a.state IN ('initiated', 'pending', 'unknown'))
               AND NOT EXISTS (SELECT 1 FROM hosting_suspensions x WHERE x.service_id = s.id AND x.closed_at IS NULL AND x.reason <> 'billing')
               AND NOT EXISTS (SELECT 1 FROM hosting_credit_renewal_runs t WHERE t.service_id = s.id AND t.term_end = s.paid_until AND t.run_date = :today)
             ORDER BY s.paid_until, s.id LIMIT " . max(1, min(500, $limit)),
            ['open' => self::utc($now), 'from' => self::utc($now->modify('+7 days')), 'today' => self::day($now)],
        ));
    }

    public function claim(HostingCreditCandidate $candidate, \DateTimeImmutable $now): ?string
    {
        $id = bin2hex(random_bytes(16));
        try {
            $this->connection->execute(
                "INSERT INTO hosting_credit_renewal_runs (id, service_id, term_end, run_date, outcome, order_id, started_at) VALUES (:id, :service, :end, :day, 'started', :order, :at)",
                ['id' => $id, 'service' => $candidate->serviceId, 'end' => self::utc($candidate->termEnd), 'day' => self::day($now), 'order' => $candidate->orderId, 'at' => self::utc($now)],
            );
        } catch (\RuntimeException $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && str_contains($cause->getMessage(), 'uq_hosting_credit_renewal_runs_day')) {
                    return null;
                }
            }
            throw $e;
        }

        return $id;
    }

    public function finish(string $runId, string $outcome, \DateTimeImmutable $now, ?\Closure $email): void
    {
        if ($outcome === AutoRenewOutcome::STARTED) {
            throw new \InvalidArgumentException('A finished try needs its outcome.');
        }
        $this->transactions->transaction(function () use ($runId, $outcome, $now, $email): void {
            if ($this->connection->execute(
                "UPDATE hosting_credit_renewal_runs SET outcome = :outcome, finished_at = :at WHERE id = :id AND outcome = 'started'",
                ['outcome' => $outcome, 'at' => self::utc($now), 'id' => $runId],
            ) === 1 && $email !== null) {
                $email();
            }
        });
    }

    public function hadOutcome(string $serviceId, \DateTimeImmutable $termEnd, string $outcome, string $exceptRunId): bool
    {
        return $this->repository->fetchAll(
            'SELECT 1 FROM hosting_credit_renewal_runs WHERE service_id = :service AND term_end = :end AND outcome = :outcome AND id <> :except LIMIT 1',
            ['service' => $serviceId, 'end' => self::utc($termEnd), 'outcome' => $outcome, 'except' => $exceptRunId],
        ) !== [];
    }

    private static function day(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
