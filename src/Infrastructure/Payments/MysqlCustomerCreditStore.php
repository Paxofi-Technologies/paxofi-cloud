<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\CustomerCreditStore;
use PaxofiCloud\Application\Payments\CreditHoldRefused;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\PaymentAttemptState;
use PaxofiCloud\Domain\Payments\RefundPolicy;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Customers' credit for staff, in MySQL (THREAT-MODEL-PAYMENTS.md TF-10, TF-11).
 *
 * @phpstan-import-type CustomerCreditRow from CustomerCreditStore
 * @phpstan-import-type StaffTopUpRow from CustomerCreditStore
 * @phpstan-import-type OutsideRow from CustomerCreditStore
 */
final readonly class MysqlCustomerCreditStore implements CustomerCreditStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
    ) {
    }

    public function find(string $text, int $accounts, int $topUps): array
    {
        $rows = $this->repository->fetchAll(
            "SELECT a.id, a.name, b.billing_currency,
                    (SELECT i.full_name FROM account_members m JOIN identities i ON i.id = m.identity_id
                     WHERE m.account_id = a.id AND m.role = 'owner' ORDER BY m.created_at, m.identity_id LIMIT 1) AS owner_name,
                    (SELECT i.email FROM account_members m JOIN identities i ON i.id = m.identity_id
                     WHERE m.account_id = a.id AND m.role = 'owner' ORDER BY m.created_at, m.identity_id LIMIT 1) AS owner_email
             FROM accounts a
             LEFT JOIN account_billing_details b ON b.account_id = a.id
             WHERE a.id = :id
                OR EXISTS (SELECT 1 FROM account_members m JOIN identities i ON i.id = m.identity_id
                           WHERE m.account_id = a.id AND m.role = 'owner' AND i.email_lookup = :lookup)
                OR EXISTS (SELECT 1 FROM credit_topups t WHERE t.account_id = a.id AND t.number = :number)
                OR EXISTS (SELECT 1 FROM payment_attempts p WHERE p.account_id = a.id AND p.reference = :reference)
             ORDER BY a.id LIMIT " . max(1, min(20, $accounts)),
            [
                'id' => preg_match('/^[a-f0-9]{32}$/D', $text) === 1 ? $text : '',
                'lookup' => hash('sha256', strtolower($text)),
                'number' => preg_match('/^PXT-[0-9]{4}-[0-9]{6,12}$/D', strtoupper($text)) === 1 ? strtoupper($text) : '',
                'reference' => preg_match('/^PXC-[0-9A-Z]{26}$/D', strtoupper($text)) === 1 ? strtoupper($text) : '',
            ],
        );

        return array_map(fn (array $row): array => $this->customer($row, $topUps), $rows);
    }

    public function hold(string $holdId, string $accountId, string $staffId, string $note, \DateTimeImmutable $now): void
    {
        $this->transactions->transaction(function () use ($holdId, $accountId, $staffId, $note, $now): void {
            $credit = $this->locked($accountId);
            if ($credit->onHold($accountId)) {
                throw new CreditHoldRefused(CreditHoldRefused::ALREADY_HELD);
            }
            $this->connection->execute(
                'INSERT INTO credit_holds (id, account_id, held_at, held_by, note) VALUES (:id, :account, :at, :by, :note)',
                ['id' => $holdId, 'account' => $accountId, 'at' => self::utc($now), 'by' => $staffId, 'note' => $note],
            );
        });
    }

    public function lift(string $accountId, string $staffId, string $note, \DateTimeImmutable $now): string
    {
        /** @var string */
        return $this->transactions->transaction(function () use ($accountId, $staffId, $note, $now): string {
            $this->locked($accountId);
            $open = $this->repository->fetchAll(
                'SELECT id, held_by FROM credit_holds WHERE open_account = :account FOR UPDATE',
                ['account' => $accountId],
            )[0] ?? throw new CreditHoldRefused(CreditHoldRefused::NOT_HELD);
            if (Row::string($open, 'held_by') === $staffId) {
                throw new CreditHoldRefused(CreditHoldRefused::OWN_HOLD);
            }
            $id = Row::string($open, 'id');
            $this->connection->execute(
                'UPDATE credit_holds SET lifted_at = :at, lifted_by = :by, lift_note = :note WHERE id = :id AND lifted_at IS NULL',
                ['at' => self::utc($now), 'by' => $staffId, 'note' => $note, 'id' => $id],
            );

            return $id;
        });
    }

    private function locked(string $accountId): CreditAvailability
    {
        if ($this->repository->fetchAll('SELECT id FROM accounts WHERE id = :id FOR UPDATE', ['id' => $accountId]) === []) {
            throw new CreditHoldRefused(CreditHoldRefused::NOT_FOUND);
        }

        return new CreditAvailability($this->repository);
    }

    /**
     * @param array<string, mixed> $row
     * @return CustomerCreditRow
     */
    private function customer(array $row, int $topUps): array
    {
        $account = Row::string($row, 'id');
        $currency = Currency::tryFrom(self::text($row, 'billing_currency') ?? '');
        $credit = new CreditAvailability($this->repository);
        $standing = $currency === null ? null : $credit->standing($account, $currency);
        $hold = $this->repository->fetchAll(
            'SELECT h.held_at, h.held_by, h.note, s.full_name FROM credit_holds h JOIN staff_members s ON s.id = h.held_by WHERE h.open_account = :account',
            ['account' => $account],
        )[0] ?? null;

        return [
            'account_id' => $account,
            'account_name' => Row::string($row, 'name'),
            'owner_name' => self::text($row, 'owner_name'),
            'owner_email' => self::text($row, 'owner_email'),
            'currency' => $currency?->value,
            'credit' => $standing === null ? 0 : $standing->balance,
            'hold' => $hold === null ? null : [
                'held_at' => self::atom(Row::string($hold, 'held_at')),
                'held_by' => Row::string($hold, 'held_by'),
                'held_by_name' => Row::string($hold, 'full_name'),
                'note' => Row::string($hold, 'note'),
            ],
            'top_ups' => $standing === null ? [] : $this->topUps($account, $standing->spendable(), $topUps),
        ];
    }

    /** @return list<StaffTopUpRow> */
    private function topUps(string $accountId, int $spendable, int $limit): array
    {
        $rows = [];
        foreach ($this->repository->fetchAll(
            "SELECT t.number, t.amount_minor, t.currency, t.created_at, a.id AS attempt_id, a.reference, a.gateway, a.state, a.surcharge_minor, a.paid_at,
                    (SELECT COALESCE(SUM(r.amount_minor), 0) FROM refunds r WHERE r.attempt_id = a.id AND r.state = 'completed') AS refunded,
                    (SELECT COALESCE(SUM(r.amount_minor), 0) FROM refunds r WHERE r.attempt_id = a.id AND r.state NOT IN ('rejected', 'cancelled')) AS live
             FROM credit_topups t JOIN payment_attempts a ON a.topup_id = t.id
             WHERE t.account_id = :account AND a.state NOT IN ('failed', 'abandoned')
             ORDER BY t.created_at DESC, t.id LIMIT " . max(1, min(100, $limit)),
            ['account' => $accountId],
        ) as $row) {
            $state = PaymentAttemptState::from(Row::string($row, 'state'));
            $outside = $this->outside(Row::string($row, 'attempt_id'));
            // ER-5: a refund made in the dashboard counts until it is recorded, when its own refund row does.
            $unclaimed = array_sum(array_map(static fn (array $o): int => $o['status'] === 'failed' || $o['awaiting_approval'] ? 0 : $o['amount_minor'], $outside));
            $credit = Row::int($row, 'amount_minor');
            $paid = $row['paid_at'] ?? null;
            $rows[] = [
                'number' => Row::string($row, 'number'),
                'reference' => Row::string($row, 'reference'),
                'gateway' => Row::string($row, 'gateway'),
                'state' => MysqlCreditTopUpStore::shown($state),
                'credit' => $credit,
                'fee' => Row::int($row, 'surcharge_minor'),
                'refunded' => Row::int($row, 'refunded'),
                'refundable' => in_array($state, [PaymentAttemptState::Succeeded, PaymentAttemptState::PartiallyRefunded], true)
                    ? min($spendable, RefundPolicy::refundable($credit, Row::int($row, 'live') + $unclaimed))
                    : 0,
                'currency' => Row::string($row, 'currency'),
                'created_at' => self::atom(Row::string($row, 'created_at')),
                'paid_at' => is_string($paid) ? self::atom($paid) : null,
                'outside' => $outside,
            ];
        }

        return $rows;
    }

    /** @return list<OutsideRow> dashboard refunds of the payment that are not booked yet */
    private function outside(string $attemptId): array
    {
        return array_map(static fn (array $row): array => [
            'gateway' => Row::string($row, 'gateway'),
            'gateway_refund_id' => Row::string($row, 'gateway_refund_id'),
            'amount_minor' => Row::int($row, 'amount_minor'),
            'currency' => Row::string($row, 'currency'),
            'status' => Row::string($row, 'status'),
            'first_seen_at' => self::atom(Row::string($row, 'first_seen_at')),
            'awaiting_approval' => ($row['refund_id'] ?? null) !== null,
        ], $this->repository->fetchAll(
            'SELECT gateway, gateway_refund_id, amount_minor, currency, status, first_seen_at, refund_id FROM external_refunds
             WHERE attempt_id = :attempt AND recorded_at IS NULL ORDER BY first_seen_at, id LIMIT 20',
            ['attempt' => $attemptId],
        ));
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }

    private static function atom(string $mysqlUtc): string
    {
        return (new \DateTimeImmutable($mysqlUtc, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
    }
}
