<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\ExternalRefundStore;
use PaxofiCloud\Application\Payments\ExternalRefundCheck;
use PaxofiCloud\Application\Payments\GatewayRefund;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Refunds made outside PaxofiCloud (THREAT-MODEL-PAYMENTS.md §13). Only the
 * gateway refund ID, amount, currency and status are stored; a sighting is
 * written once and then only its status and last-seen time move.
 */
final readonly class MysqlExternalRefundStore implements ExternalRefundStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function dueChecks(\DateTimeImmutable $now, int $limit): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT c.attempt_id, c.checks, a.gateway, a.gateway_transaction_id, COALESCE(a.paid_currency, a.currency) AS currency,
                    a.account_id, a.invoice_id, COALESCE(i.number, t.number) AS invoice_number
             FROM external_refund_checks c
             JOIN payment_attempts a ON a.id = c.attempt_id
             LEFT JOIN invoices i ON i.id = a.invoice_id
             LEFT JOIN credit_topups t ON t.id = a.topup_id
             WHERE c.due_at IS NOT NULL AND c.due_at <= :now
             ORDER BY c.due_at, c.attempt_id LIMIT ' . max(1, min(50, $limit)),
            ['now' => self::time($now)],
        );
        $checks = [];
        foreach ($rows as $row) {
            $gateway = Gateway::tryFrom(Row::string($row, 'gateway'));
            $currency = Currency::tryFrom(Row::string($row, 'currency'));
            if ($gateway === null || $currency === null) {
                continue;
            }
            $tx = $row['gateway_transaction_id'] ?? null;
            $checks[] = new ExternalRefundCheck(
                Row::string($row, 'attempt_id'),
                Row::int($row, 'checks'),
                $gateway,
                is_string($tx) && $tx !== '' ? $tx : null,
                $currency,
                Row::string($row, 'account_id'),
                is_string($row['invoice_id'] ?? null) ? $row['invoice_id'] : null,
                Row::string($row, 'invoice_number'),
            );
        }

        return $checks;
    }

    public function ourRefunds(string $attemptId): array
    {
        return array_map(static fn (array $r): array => [
            'id' => Row::string($r, 'id'),
            'state' => Row::string($r, 'state'),
            'amount_minor' => Row::int($r, 'amount_minor'),
            'gateway_refund_id' => is_string($r['gateway_refund_id'] ?? null) && $r['gateway_refund_id'] !== '' ? $r['gateway_refund_id'] : null,
        ], $this->repository->fetchAll(
            'SELECT id, state, amount_minor, gateway_refund_id FROM refunds WHERE attempt_id = :attempt ORDER BY requested_at, id LIMIT 200',
            ['attempt' => $attemptId],
        ));
    }

    public function reopenOurs(string $refundId, string $gatewayRefundId, \DateTimeImmutable $now): bool
    {
        $at = self::time($now);

        // One statement: only one caller moves it, and a refund that was never sent has no submission time.
        return $this->connection->execute(
            "UPDATE refunds SET state = 'submitted', failure_reason = NULL, gateway_refund_id = :gateway_refund, checks = 0, next_check_at = :due, checks_ended_at = NULL,
                 settle_answer = NULL, settle_by = NULL, settle_at = NULL, settled_by = NULL, state_changed_at = :at
             WHERE id = :id AND state = 'failed' AND destination = 'gateway' AND submitted_at IS NOT NULL",
            ['gateway_refund' => $gatewayRefundId, 'due' => $at, 'at' => $at, 'id' => $refundId],
        ) === 1;
    }

    public function record(ExternalRefundCheck $check, GatewayRefund $refund, \DateTimeImmutable $now): string
    {
        $amount = $refund->amount ?? throw new \InvalidArgumentException('An outside refund needs its amount.');
        $at = self::time($now);
        $existing = $this->repository->fetchAll(
            'SELECT status, attempt_id FROM external_refunds WHERE gateway = :gateway AND gateway_refund_id = :id',
            ['gateway' => $check->gateway->value, 'id' => $refund->gatewayRefundId],
        )[0] ?? null;
        if ($existing !== null) {
            if (Row::string($existing, 'attempt_id') !== $check->attemptId) {
                // A gateway refund ID belongs to one transaction; never move it to another payment.
                return 'same';
            }
            $changed = Row::string($existing, 'status') !== $refund->status->value;
            $this->connection->execute(
                'UPDATE external_refunds SET status = :status, last_seen_at = :at WHERE gateway = :gateway AND gateway_refund_id = :id AND refund_id IS NULL',
                ['status' => $refund->status->value, 'at' => $at, 'gateway' => $check->gateway->value, 'id' => $refund->gatewayRefundId],
            );

            return $changed ? 'changed' : 'same';
        }
        try {
            $this->connection->execute(
                'INSERT INTO external_refunds (id, gateway, gateway_refund_id, attempt_id, account_id, invoice_id, amount_minor, currency, status, first_seen_at, last_seen_at)
                 VALUES (:id, :gateway, :refund, :attempt, :account, :invoice, :amount, :currency, :status, :first, :last)',
                [
                    'id' => bin2hex(random_bytes(16)),
                    'gateway' => $check->gateway->value,
                    'refund' => $refund->gatewayRefundId,
                    'attempt' => $check->attemptId,
                    'account' => $check->accountId,
                    'invoice' => $check->invoiceId,
                    'amount' => $amount->minorUnits,
                    'currency' => $amount->currency->value,
                    'status' => $refund->status->value,
                    'first' => $at,
                    'last' => $at,
                ],
            );
        } catch (\RuntimeException $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062) {
                    // Another worker recorded it first: it has already been reported.
                    return 'same';
                }
            }
            throw $e;
        }

        return 'new';
    }

    public function reschedule(string $attemptId, int $checksDone, ?\DateTimeImmutable $nextAt, string $result, ?string $error, \DateTimeImmutable $checkedAt): void
    {
        // A request made while the check ran (ER-7) keeps the row due: never push a due time that is already sooner.
        $this->connection->execute(
            'UPDATE external_refund_checks
             SET checks = :checks,
                 due_at = CASE WHEN requested_at > :checked THEN due_at ELSE :due END,
                 last_checked_at = :checked2, last_result = :result, last_error = :error
             WHERE attempt_id = :attempt',
            [
                'checks' => max(0, min(5, $checksDone)),
                'due' => $nextAt === null ? null : self::time($nextAt),
                'checked' => self::time($checkedAt),
                'checked2' => self::time($checkedAt),
                'result' => $result,
                'error' => $error !== null && preg_match('/^[a-z0-9_]{1,32}$/', $error) === 1 ? $error : null,
                'attempt' => $attemptId,
            ],
        );
    }

    public function requestCheck(string $reference, \DateTimeImmutable $now): array
    {
        $attempt = $this->repository->fetchAll(
            'SELECT id, account_id, state, gateway_transaction_id FROM payment_attempts WHERE reference = :reference',
            ['reference' => $reference],
        )[0] ?? null;
        if ($attempt === null) {
            return ['outcome' => 'not_found', 'attempt_id' => null, 'account_id' => null];
        }
        $id = Row::string($attempt, 'id');
        $account = Row::string($attempt, 'account_id');
        $tx = $attempt['gateway_transaction_id'] ?? null;
        if (!in_array(Row::string($attempt, 'state'), ['succeeded', 'partially_refunded', 'refunded'], true) || !is_string($tx) || $tx === '') {
            return ['outcome' => 'not_eligible', 'attempt_id' => $id, 'account_id' => $account];
        }
        $at = self::time($now);
        $this->connection->execute(
            'INSERT INTO external_refund_checks (attempt_id, due_at, checks, requested_at) VALUES (:attempt, :due, 0, :requested)
             ON DUPLICATE KEY UPDATE due_at = :due2, requested_at = :requested2',
            ['attempt' => $id, 'due' => $at, 'requested' => $at, 'due2' => $at, 'requested2' => $at],
        );

        return ['outcome' => 'queued', 'attempt_id' => $id, 'account_id' => $account];
    }

    public function claimUnverifiedAlert(string $attemptId, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            'UPDATE external_refund_checks SET alerted_at = :at WHERE attempt_id = :attempt AND (alerted_at IS NULL OR alerted_at <= :since)',
            ['at' => self::time($now), 'attempt' => $attemptId, 'since' => self::time($now->modify('-1 day'))],
        ) === 1;
    }

    private static function time(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
