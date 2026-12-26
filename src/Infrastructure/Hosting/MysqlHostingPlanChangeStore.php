<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\HostingPlanChangeStore;
use PaxofiCloud\Application\Hosting\HostingPlanChange;
use PaxofiCloud\Application\Hosting\HostingService;
use PaxofiCloud\Application\Hosting\HostingTerm;
use PaxofiCloud\Application\Hosting\PaidHostingLine;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL plan changes (migration 0082; THREAT-MODEL-HOSTING.md HO-40 to HO-43). */
final readonly class MysqlHostingPlanChangeStore implements HostingPlanChangeStore
{
    private const string TERM = "SELECT * FROM hosting_services WHERE state IN ('active', 'suspended') AND id = :id";
    private const string CHANGE = "SELECT c.*, i.number AS invoice_number, CASE WHEN c.state = 'ordered' AND o.status IN ('cancelled', 'expired', 'failed') THEN 'cancelled' ELSE c.state END AS seen_state
        FROM hosting_plan_changes c LEFT JOIN orders o ON o.id = c.order_id LEFT JOIN invoices i ON i.order_id = c.order_id";

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function term(string $accountId, string $serviceId): ?HostingTerm
    {
        return self::mapTerm($this->repository->fetchAll(self::TERM . ' AND account_id = :account', ['id' => $serviceId, 'account' => $accountId])[0] ?? null);
    }

    public function termOf(string $serviceId): ?HostingTerm
    {
        return self::mapTerm($this->repository->fetchAll(self::TERM, ['id' => $serviceId])[0] ?? null);
    }

    public function latest(string $serviceId): ?HostingPlanChange
    {
        return self::map($this->repository->fetchAll(self::CHANGE . ' WHERE c.service_id = :service ORDER BY c.requested_at DESC, c.id LIMIT 1', ['service' => $serviceId])[0] ?? null);
    }

    public function ask(HostingPlanChange $change): bool
    {
        try {
            return $this->transactions->transaction(function () use ($change): bool {
                $this->connection->execute(
                    "UPDATE hosting_plan_changes c LEFT JOIN orders o ON o.id = c.order_id SET c.state = 'cancelled', c.finished_at = :at
                     WHERE c.service_id = :service AND (c.state IN ('checking', 'fits') OR (c.state = 'ordered' AND o.status IN ('cancelled', 'expired', 'failed')))",
                    ['at' => self::utc($change->requestedAt), 'service' => $change->serviceId],
                );

                return $this->connection->execute(
                    'INSERT INTO hosting_plan_changes (id, service_id, identity_id, from_package, plan_id, plan_name, package, state, requested_at)
                     VALUES (:id, :service, :identity, :from, :plan, :name, :package, :state, :at)',
                    [
                        'id' => $change->id, 'service' => $change->serviceId, 'identity' => $change->identityId, 'from' => $change->fromPackage, 'plan' => $change->planId,
                        'name' => $change->planName, 'package' => $change->package, 'state' => $change->state, 'at' => self::utc($change->requestedAt),
                    ],
                ) === 1;
            }) === true;
        } catch (\RuntimeException $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062) {
                    return false;
                }
            }
            throw $e;
        }
    }

    public function answer(string $changeId, ?string $refusal, \DateTimeImmutable $at): bool
    {
        return $this->connection->execute(
            "UPDATE hosting_plan_changes SET state = :state, code = :code, finished_at = :at WHERE id = :id AND state = 'checking'",
            ['state' => $refusal === null ? HostingPlanChange::FITS : HostingPlanChange::REFUSED, 'code' => $refusal, 'at' => $refusal === null ? null : self::utc($at), 'id' => $changeId],
        ) === 1;
    }

    public function ordered(string $changeId, string $orderId, int $lineNo, int $termPriceMinor): bool
    {
        return $this->connection->execute(
            "UPDATE hosting_plan_changes SET state = 'ordered', order_id = :order, line_no = :line, term_price_minor = :price WHERE id = :id AND state = 'fits'",
            ['order' => $orderId, 'line' => $lineNo, 'price' => $termPriceMinor, 'id' => $changeId],
        ) === 1;
    }

    public function applying(string $changeId, int $termPriceMinor, array $credits, \DateTimeImmutable $at): bool
    {
        return $this->transactions->transaction(function () use ($changeId, $termPriceMinor, $credits, $at): bool {
            if ($this->connection->execute(
                "UPDATE hosting_plan_changes SET state = 'applying', term_price_minor = :price, next_at = :at WHERE id = :id AND state = 'fits'",
                ['price' => $termPriceMinor, 'at' => self::utc($at), 'id' => $changeId],
            ) !== 1) {
                return false;
            }
            foreach ($credits as $invoiceId => $amount) {
                $this->connection->execute(
                    'INSERT INTO hosting_plan_change_credits (change_id, invoice_id, amount_minor) VALUES (:change, :invoice, :amount)',
                    ['change' => $changeId, 'invoice' => $invoiceId, 'amount' => $amount],
                );
            }

            return true;
        }) === true;
    }

    public function forLine(string $orderId, int $lineNo): ?HostingPlanChange
    {
        return self::map($this->repository->fetchAll(self::CHANGE . ' WHERE c.order_id = :order AND c.line_no = :line', ['order' => $orderId, 'line' => $lineNo])[0] ?? null);
    }

    public function due(\DateTimeImmutable $now, bool $simulated): ?HostingPlanChange
    {
        return self::map($this->repository->fetchAll(
            self::CHANGE . " JOIN hosting_services s ON s.id = c.service_id
             WHERE s.simulated = :simulated AND (c.state = 'checking' OR (c.state IN ('applying', 'crediting') AND c.next_at <= :now))
             ORDER BY c.state <> 'checking', c.next_at, c.requested_at, c.id LIMIT 1",
            ['simulated' => $simulated ? 1 : 0, 'now' => self::utc($now)],
        )[0] ?? null);
    }

    public function later(string $changeId, string $code, \DateTimeImmutable $nextAt): void
    {
        $this->connection->execute(
            "UPDATE hosting_plan_changes SET code = :code, next_at = :next, tries = LEAST(tries + 1, 1000) WHERE id = :id AND state = 'applying'",
            ['code' => $code, 'next' => self::utc($nextAt), 'id' => $changeId],
        );
    }

    public function applied(string $changeId, \DateTimeImmutable $at): bool
    {
        return $this->transactions->transaction(function () use ($changeId, $at): bool {
            $change = $this->repository->fetchAll("SELECT state FROM hosting_plan_changes WHERE id = :id AND state IN ('ordered', 'applying') FOR UPDATE", ['id' => $changeId])[0] ?? null;
            if ($change === null) {
                return false;
            }
            if ($this->connection->execute(
                'UPDATE hosting_services s JOIN hosting_plan_changes c ON c.service_id = s.id
                 SET s.plan_id = c.plan_id, s.plan_name = c.plan_name, s.package = c.package, s.term_price_minor = c.term_price_minor WHERE c.id = :id AND s.package = c.from_package',
                ['id' => $changeId],
            ) !== 1) {
                throw new \RuntimeException('A plan change did not find its service as it was.');
            }
            // HO-36: the page shows the new plan's limits soon, not at the next six-hourly reading.
            $this->connection->execute(
                'UPDATE hosting_service_readings r JOIN hosting_plan_changes c ON c.service_id = r.service_id SET r.next_at = :at, r.usage_tried_at = NULL WHERE c.id = :id',
                ['at' => self::utc($at), 'id' => $changeId],
            );
            $crediting = Row::string($change, 'state') === HostingPlanChange::APPLYING;
            $this->connection->execute(
                'UPDATE hosting_plan_changes SET state = :state, code = NULL, next_at = :next, finished_at = :finished WHERE id = :id',
                [
                    'state' => $crediting ? HostingPlanChange::CREDITING : HostingPlanChange::DONE,
                    'next' => $crediting ? self::utc($at) : null,
                    'finished' => $crediting ? null : self::utc($at),
                    'id' => $changeId,
                ],
            );

            return true;
        }) === true;
    }

    public function failed(string $changeId, string $code, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            "UPDATE hosting_plan_changes SET state = 'failed', code = :code, next_at = NULL, finished_at = :at WHERE id = :id AND state = 'applying'",
            ['code' => $code, 'at' => self::utc($at), 'id' => $changeId],
        );
    }

    public function credits(string $changeId): array
    {
        $credits = [];
        foreach ($this->repository->fetchAll('SELECT invoice_id, amount_minor FROM hosting_plan_change_credits WHERE change_id = :id AND result IS NULL ORDER BY invoice_id', ['id' => $changeId]) as $row) {
            $credits[Row::string($row, 'invoice_id')] = Row::int($row, 'amount_minor');
        }

        return $credits;
    }

    public function credited(string $changeId, string $invoiceId, ?string $refundId): void
    {
        $this->connection->execute(
            'UPDATE hosting_plan_change_credits SET result = :result, refund_id = :refund WHERE change_id = :change AND invoice_id = :invoice AND result IS NULL',
            ['result' => $refundId === null ? 'needs_staff' : 'booked', 'refund' => $refundId, 'change' => $changeId, 'invoice' => $invoiceId],
        );
    }

    public function finished(string $changeId, \DateTimeImmutable $at): void
    {
        $this->connection->execute("UPDATE hosting_plan_changes SET state = 'done', next_at = NULL, finished_at = :at WHERE id = :id AND state = 'crediting'", ['at' => self::utc($at), 'id' => $changeId]);
    }

    public function creditOf(string $changeId): ?array
    {
        $row = $this->repository->fetchAll(
            // One that staff rejected is no longer promised.
            "SELECT COUNT(*) AS n, COALESCE(SUM(k.amount_minor), 0) AS amount, COALESCE(SUM(NOT (r.state <=> 'completed')), 0) AS open
             FROM hosting_plan_change_credits k LEFT JOIN refunds r ON r.id = k.refund_id WHERE k.change_id = :id AND (r.id IS NULL OR r.state NOT IN ('rejected', 'cancelled'))",
            ['id' => $changeId],
        )[0] ?? [];

        return Row::int($row, 'n') === 0 ? null : ['amount' => Row::int($row, 'amount'), 'waiting' => Row::int($row, 'open') > 0];
    }

    public function paidLines(string $serviceId): array
    {
        return array_map(static fn (array $row): PaidHostingLine => new PaidHostingLine(
            Row::string($row, 'invoice_id'),
            Row::int($row, 'price_minor'),
            Row::int($row, 'tax_minor'),
            // Never more than this line has left, nor more than its invoice has after every refund.
            max(0, min(Row::int($row, 'price_minor') + Row::int($row, 'tax_minor') - Row::int($row, 'used'), Row::int($row, 'total_minor') - Row::int($row, 'refunded'))),
        ), $this->repository->fetchAll(
            "SELECT i.id AS invoice_id, l.price_minor, l.tax_minor, i.total_minor,
                (SELECT COALESCE(SUM(k.amount_minor), 0) FROM hosting_plan_change_credits k JOIN hosting_plan_changes p ON p.id = k.change_id
                 WHERE k.invoice_id = i.id AND p.service_id = s.id AND p.state <> 'failed') AS used,
                (SELECT COALESCE(SUM(r.amount_minor), 0) FROM refunds r WHERE r.invoice_id = i.id AND r.state NOT IN ('rejected', 'cancelled')) AS refunded
             FROM hosting_services s
             JOIN order_lines l ON (l.order_id = s.order_id AND l.line_no = s.line_no)
                 OR (l.order_id, l.line_no) IN (SELECT c.order_id, c.line_no FROM hosting_plan_changes c WHERE c.service_id = s.id AND c.state = 'done' AND c.order_id IS NOT NULL)
             JOIN orders o ON o.id = l.order_id
             JOIN invoices i ON i.order_id = l.order_id
             WHERE s.id = :service ORDER BY o.placed_at DESC, o.id",
            ['service' => $serviceId],
        ));
    }

    /** @param array<string, mixed>|null $row */
    private static function mapTerm(?array $row): ?HostingTerm
    {
        return $row === null ? null : new HostingTerm(
            new HostingService(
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
            ),
            Row::string($row, 'plan_name'),
            self::time($row, 'term_started_at'),
            self::time($row, 'paid_until'),
            Row::int($row, 'term_price_minor'),
            Currency::from(Row::string($row, 'currency')),
        );
    }

    /** @param array<string, mixed>|null $row */
    private static function map(?array $row): ?HostingPlanChange
    {
        $state = match ($row['seen_state'] ?? null) {
            HostingPlanChange::CHECKING => HostingPlanChange::CHECKING,
            HostingPlanChange::FITS => HostingPlanChange::FITS,
            HostingPlanChange::REFUSED => HostingPlanChange::REFUSED,
            HostingPlanChange::ORDERED => HostingPlanChange::ORDERED,
            HostingPlanChange::APPLYING => HostingPlanChange::APPLYING,
            HostingPlanChange::CREDITING => HostingPlanChange::CREDITING,
            HostingPlanChange::DONE => HostingPlanChange::DONE,
            HostingPlanChange::FAILED => HostingPlanChange::FAILED,
            default => HostingPlanChange::CANCELLED,
        };

        return $row === null ? null : new HostingPlanChange(
            Row::string($row, 'id'),
            Row::string($row, 'service_id'),
            Row::string($row, 'identity_id'),
            Row::string($row, 'from_package'),
            Row::string($row, 'plan_id'),
            Row::string($row, 'plan_name'),
            Row::string($row, 'package'),
            $state,
            is_string($row['code'] ?? null) ? $row['code'] : null,
            self::time($row, 'requested_at'),
            is_string($row['order_id'] ?? null) ? $row['order_id'] : null,
            is_string($row['invoice_number'] ?? null) ? $row['invoice_number'] : null,
            Row::int($row, 'tries'),
        );
    }

    /** @param array<string, mixed> $row */
    private static function time(array $row, string $key): \DateTimeImmutable
    {
        return new \DateTimeImmutable(Row::string($row, $key), new \DateTimeZone('UTC'));
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
