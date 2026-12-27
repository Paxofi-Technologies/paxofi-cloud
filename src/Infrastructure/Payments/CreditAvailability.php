<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\CreditStanding;
use PaxofiCloud\Domain\Ledger\EntryKind;
use PaxofiCloud\Domain\Ledger\LedgerAccount;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\RefundDestination;
use PaxofiCloud\Domain\Payments\RefundState;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Available account credit (THREAT-MODEL-PAYMENTS.md AR-2, AR-3), shared by
 * every path that spends credit or may pay it out. Callers run inside a
 * transaction and call lock() first, so the answer holds until they commit.
 * A staff hold (TF-11) makes all of it unavailable until it is lifted.
 */
final readonly class CreditAvailability
{
    public function __construct(private Repository $repository)
    {
    }

    /** AR-3: the one lock for an account's credit. */
    public function lock(string $accountId): void
    {
        if ($this->repository->fetchAll('SELECT id FROM accounts WHERE id = :id FOR UPDATE', ['id' => $accountId]) === []) {
            throw new \RuntimeException('Unknown account.');
        }
    }

    /** The account's credit as the ledger has it (credit-normal), before refunds on their way out. */
    public function ledger(string $accountId, Currency $currency): int
    {
        return Row::int($this->repository->fetchAll(
            'SELECT COALESCE(SUM(l.credit_minor), 0) - COALESCE(SUM(l.debit_minor), 0) AS credit
             FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
             WHERE l.account_code = :code AND l.customer_account_id = :account AND e.currency = :currency',
            ['code' => LedgerAccount::CustomerCredit->value, 'account' => $accountId, 'currency' => $currency->value],
        )[0] ?? [], 'credit');
    }

    /** TF-11: staff have put the account's credit on hold. */
    public function onHold(string $accountId): bool
    {
        return $this->repository->fetchAll('SELECT id FROM credit_holds WHERE open_account = :account', ['account' => $accountId]) !== [];
    }

    /** AR-2, TF-11: what can be spent now; nothing while the credit is on hold. `$exceptRefundId` leaves one refund out. */
    public function available(string $accountId, Currency $currency, ?string $exceptRefundId = null): int
    {
        return $this->standing($accountId, $currency, $exceptRefundId)->spendable();
    }

    public function standing(string $accountId, Currency $currency, ?string $exceptRefundId = null): CreditStanding
    {
        return new CreditStanding($this->balance($accountId, $currency, $exceptRefundId), $this->onHold($accountId));
    }

    /**
     * AR-2: credit in the ledger (credit-normal) less gateway refunds that
     * will take credit when they pay out, and less money that a refund in
     * the gateway's dashboard already returned but nobody has recorded yet
     * (ER-5), when that payment went to credit (TF-10).
     */
    private function balance(string $accountId, Currency $currency, ?string $exceptRefundId): int
    {
        $credit = $this->ledger($accountId, $currency);
        // The prefix is a SQL literal, not a bound value: a bound utf8mb4 string cannot be joined to the ascii attempt id (MySQL error 1267).
        $held = Row::int($this->repository->fetchAll(
            'SELECT COALESCE(SUM(r.amount_minor), 0) AS held FROM refunds r
             WHERE r.account_id = :account AND r.currency = :currency AND r.destination = :gateway AND r.id <> :except
               AND (r.state IN (:approved, :submitted)
                    OR (r.state = :pending AND NOT EXISTS (
                        SELECT 1 FROM journal_entries p WHERE p.source_key = CONCAT(\'' . EntryKind::Payment->value . ':\', r.attempt_id))))',
            [
                'account' => $accountId,
                'currency' => $currency->value,
                'gateway' => RefundDestination::Gateway->value,
                'except' => $exceptRefundId ?? '',
                'approved' => RefundState::Approved->value,
                'submitted' => RefundState::Submitted->value,
                'pending' => RefundState::PendingApproval->value,
            ],
        )[0] ?? [], 'held');

        $outside = Row::int($this->repository->fetchAll(
            "SELECT COALESCE(SUM(x.amount_minor), 0) AS held FROM external_refunds x
             WHERE x.account_id = :account AND x.currency = :currency AND x.status <> 'failed' AND x.refund_id IS NULL
               AND NOT EXISTS (SELECT 1 FROM journal_entries p WHERE p.source_key = CONCAT('payment:', x.attempt_id))",
            ['account' => $accountId, 'currency' => $currency->value],
        )[0] ?? [], 'held');

        return max(0, $credit - $held - $outside);
    }
}
