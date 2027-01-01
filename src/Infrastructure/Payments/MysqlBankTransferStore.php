<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\BankTransferStore;
use PaxofiCloud\Application\Contracts\Ledger;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Application\Payments\Transfers\IssuedTransferAccount;
use PaxofiCloud\Application\Payments\Transfers\TransferAccountRequest;
use PaxofiCloud\Application\Payments\Transfers\TransferAccountToIssue;
use PaxofiCloud\Application\Payments\Transfers\TransferPlacement;
use PaxofiCloud\Application\Payments\Transfers\TransferToCheck;
use PaxofiCloud\Application\Payments\Transfers\TransferVerification;
use PaxofiCloud\Domain\Ledger\Postings;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Orders\DocumentNumber;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentAttemptState;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Payments\TopUpLimits;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Bank transfer accounts and their transfers in MySQL (THREAT-MODEL-PAYMENTS.md
 * §21). A transfer is placed under the lock of its own row, then the
 * account's credit lock (AR-3), in that order; nothing else locks a transfer
 * row, so the existing lock order (payment attempt, account, refund,
 * invoice) is unchanged.
 */
final readonly class MysqlBankTransferStore implements BankTransferStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    private const string REASON = '/^[a-z][a-z_]{1,31}$/D';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
        private Ledger $ledger,
    ) {
    }

    public function account(string $accountId): ?array
    {
        $row = $this->repository->fetchAll(
            'SELECT state, account_number, account_name, bank_name, failure_reason FROM bank_transfer_accounts WHERE account_id = :account',
            ['account' => $accountId],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }
        $state = Row::string($row, 'state');
        if (!in_array($state, ['requested', 'active', 'failed'], true)) {
            throw new \UnexpectedValueException('Unknown transfer account state.');
        }

        return [
            'state' => $state,
            'account_number' => self::text($row, 'account_number'),
            'account_name' => self::text($row, 'account_name'),
            'bank_name' => self::text($row, 'bank_name'),
            'failure_reason' => self::text($row, 'failure_reason'),
        ];
    }

    public function request(string $id, string $accountId, string $identityId, \DateTimeImmutable $now): bool
    {
        /** @var bool */
        return $this->transactions->transaction(function () use ($id, $accountId, $identityId, $now): bool {
            (new CreditAvailability($this->repository))->lock($accountId);
            // BT-1: a confirmed email, read under the lock like a top-up (TF-2).
            if ($this->repository->fetchAll(
                "SELECT id FROM identities WHERE id = :id AND status = 'active' AND verified_at IS NOT NULL",
                ['id' => $identityId],
            ) === []) {
                throw new PaymentRefused(PaymentRefused::EMAIL_UNCONFIRMED);
            }
            $at = self::utc($now);
            $row = $this->repository->fetchAll('SELECT id, state FROM bank_transfer_accounts WHERE account_id = :account FOR UPDATE', ['account' => $accountId])[0] ?? null;
            if ($row === null) {
                $this->connection->execute(
                    "INSERT INTO bank_transfer_accounts (id, account_id, gateway, requested_by, state, requested_at, state_changed_at)
                     VALUES (:id, :account, 'paystack', :by, 'requested', :at, :changed)",
                    ['id' => $id, 'account' => $accountId, 'by' => $identityId, 'at' => $at, 'changed' => $at],
                );

                return true;
            }
            if (Row::string($row, 'state') !== 'failed') {
                return false;
            }

            return $this->connection->execute(
                "UPDATE bank_transfer_accounts SET state = 'requested', requested_by = :by, failure_reason = NULL, tries = 0, claimed_at = NULL,
                     requested_at = :at, state_changed_at = :changed
                 WHERE id = :id AND state = 'failed'",
                ['by' => $identityId, 'at' => $at, 'changed' => $at, 'id' => Row::string($row, 'id')],
            ) === 1;
        });
    }

    public function claimRequested(\DateTimeImmutable $now): ?TransferAccountToIssue
    {
        $stale = self::utc($now->modify('-' . self::CLAIM_TIMEOUT_SECONDS . ' seconds'));
        $row = $this->repository->fetchAll(
            "SELECT id FROM bank_transfer_accounts WHERE state = 'requested' AND (claimed_at IS NULL OR claimed_at < :stale) ORDER BY requested_at, id LIMIT 1",
            ['stale' => $stale],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }
        $id = Row::string($row, 'id');
        // A conditional claim: of two workers only one wins.
        if ($this->connection->execute(
            "UPDATE bank_transfer_accounts SET claimed_at = :now WHERE id = :id AND state = 'requested' AND (claimed_at IS NULL OR claimed_at < :stale)",
            ['now' => self::utc($now), 'id' => $id, 'stale' => $stale],
        ) !== 1) {
            return null;
        }
        $details = $this->repository->fetchAll(
            "SELECT t.account_id, t.requested_by, t.tries, i.email, i.status, i.verified_at, b.full_name, b.phone_e164, b.billing_currency
             FROM bank_transfer_accounts t
             JOIN identities i ON i.id = t.requested_by
             LEFT JOIN account_billing_details b ON b.account_id = t.account_id
             WHERE t.id = :id",
            ['id' => $id],
        )[0] ?? [];
        $accountId = Row::string($details, 'account_id');
        $requestedBy = Row::string($details, 'requested_by');
        $tries = Row::int($details, 'tries');
        $refusal = match (true) {
            ($details['status'] ?? null) !== 'active' || ($details['verified_at'] ?? null) === null => 'member_not_active',
            ($details['full_name'] ?? null) === null || ($details['phone_e164'] ?? null) === null => 'billing_details',
            ($details['billing_currency'] ?? null) !== Currency::NGN->value => 'account_currency',
            default => null,
        };
        if ($refusal !== null) {
            return new TransferAccountToIssue($id, $accountId, $requestedBy, $tries, null, $refusal);
        }
        [$first, $last] = TransferAccountRequest::split(Row::string($details, 'full_name'));

        return new TransferAccountToIssue($id, $accountId, $requestedBy, $tries, new TransferAccountRequest(
            Row::string($details, 'email'),
            $first,
            $last,
            Row::string($details, 'phone_e164'),
        ));
    }

    public function issued(string $id, IssuedTransferAccount $account, \DateTimeImmutable $now): bool
    {
        $at = self::utc($now);

        return $this->connection->execute(
            "UPDATE bank_transfer_accounts SET state = 'active', customer_code = :code, gateway_account_id = :gateway_id, account_number = :number,
                 account_name = :name, bank_name = :bank, failure_reason = NULL, claimed_at = NULL, issued_at = :at, state_changed_at = :changed
             WHERE id = :id AND state = 'requested'",
            [
                'code' => $account->customerCode,
                'gateway_id' => $account->gatewayAccountId,
                'number' => $account->accountNumber,
                'name' => $account->accountName,
                'bank' => $account->bankName,
                'at' => $at,
                'changed' => $at,
                'id' => $id,
            ],
        ) === 1;
    }

    public function triedLater(string $id, \DateTimeImmutable $now): void
    {
        // claimed_at stays, so the next claim comes after CLAIM_TIMEOUT seconds.
        $this->connection->execute(
            "UPDATE bank_transfer_accounts SET tries = LEAST(tries + 1, 65535), claimed_at = :now WHERE id = :id AND state = 'requested'",
            ['now' => self::utc($now), 'id' => $id],
        );
    }

    public function failed(string $id, string $reason, \DateTimeImmutable $now): bool
    {
        if (preg_match(self::REASON, $reason) !== 1) {
            throw new \InvalidArgumentException('Reasons are fixed codes.');
        }

        return $this->connection->execute(
            "UPDATE bank_transfer_accounts SET state = 'failed', failure_reason = :reason, tries = LEAST(tries + 1, 65535), claimed_at = NULL, state_changed_at = :at
             WHERE id = :id AND state = 'requested'",
            ['reason' => $reason, 'at' => self::utc($now), 'id' => $id],
        ) === 1;
    }

    public function recordTransfer(Gateway $gateway, string $reference, string $source, ?string $payloadSha256, \DateTimeImmutable $now): bool
    {
        return (new MysqlTransferReceipts($this->connection))->record($gateway, $reference, $source, $payloadSha256, $now);
    }

    public function dueTransfers(\DateTimeImmutable $now, int $limit): array
    {
        $at = self::utc($now);
        $stale = self::utc($now->modify('-' . self::CLAIM_TIMEOUT_SECONDS . ' seconds'));
        $due = [];
        foreach ($this->repository->fetchAll(
            "SELECT id, gateway_reference, checks, received_at FROM bank_transfer_receipts
             WHERE state = 'pending' AND next_check_at <= :now AND (claimed_at IS NULL OR claimed_at < :stale)
             ORDER BY next_check_at, id LIMIT " . max(1, min(100, $limit)),
            ['now' => $at, 'stale' => $stale],
        ) as $row) {
            $id = Row::string($row, 'id');
            if ($this->connection->execute(
                "UPDATE bank_transfer_receipts SET claimed_at = :now WHERE id = :id AND state = 'pending' AND (claimed_at IS NULL OR claimed_at < :stale)",
                ['now' => $at, 'id' => $id, 'stale' => $stale],
            ) !== 1) {
                continue;
            }
            $due[] = new TransferToCheck($id, Row::string($row, 'gateway_reference'), Row::int($row, 'checks'), self::time(Row::string($row, 'received_at')));
        }

        return $due;
    }

    public function place(string $transferId, TransferVerification $verification, \DateTimeImmutable $now): TransferPlacement
    {
        /** @var TransferPlacement */
        return $this->transactions->transaction(function () use ($transferId, $verification, $now): TransferPlacement {
            $receipt = $this->repository->fetchAll(
                'SELECT gateway_reference, state FROM bank_transfer_receipts WHERE id = :id FOR UPDATE',
                ['id' => $transferId],
            )[0] ?? null;
            if ($receipt === null || Row::string($receipt, 'state') !== 'pending' || Row::string($receipt, 'gateway_reference') !== $verification->reference) {
                return TransferPlacement::already();
            }
            $paid = $verification->amount;
            $transaction = $verification->gatewayTransactionId;
            if ($paid === null || $transaction === null || $paid->minorUnits <= 0) {
                return $this->unplaced($transferId, 'malformed', $verification, null, null, $now);
            }
            // BT-5: only a completed transfer into one of our accounts, in naira.
            if ($verification->channel !== TransferVerification::CHANNEL) {
                return $this->unplaced($transferId, 'not_transfer', $verification, null, null, $now);
            }
            if ($paid->currency !== Currency::NGN) {
                return $this->unplaced($transferId, 'currency', $verification, null, null, $now);
            }
            $account = $verification->customerCode === null ? null : $this->repository->fetchAll(
                "SELECT id, account_id, requested_by, account_number FROM bank_transfer_accounts
                 WHERE gateway = 'paystack' AND customer_code = :code AND state = 'active'",
                ['code' => $verification->customerCode],
            )[0] ?? null;
            if ($account === null) {
                return $this->unplaced($transferId, 'unknown_customer', $verification, null, null, $now);
            }
            $accountId = Row::string($account, 'account_id');
            $transferAccountId = Row::string($account, 'id');
            // PT-103: the customer code and the receiving account must name the same account.
            if ($verification->receivingAccount !== null && $verification->receivingAccount !== Row::string($account, 'account_number')) {
                return $this->unplaced($transferId, 'other_account', $verification, $transferAccountId, $accountId, $now);
            }
            // PT-104: a transaction is money once, whichever reference or path brought it.
            if ($this->repository->fetchAll(
                "SELECT id FROM bank_transfer_receipts WHERE gateway = 'paystack' AND gateway_transaction_id = :tx
                 UNION ALL SELECT id FROM payment_attempts WHERE gateway = 'paystack' AND gateway_transaction_id = :tx2",
                ['tx' => $transaction, 'tx2' => $transaction],
            ) !== []) {
                return $this->unplaced($transferId, 'duplicate', $verification, $transferAccountId, $accountId, $now, keepTransaction: false);
            }

            $credit = new CreditAvailability($this->repository);
            $credit->lock($accountId);
            // TF-2: read with a lock, so a change of currency that just committed is seen.
            $billing = $this->repository->fetchAll(
                'SELECT billing_currency FROM account_billing_details WHERE account_id = :account FOR UPDATE',
                ['account' => $accountId],
            )[0] ?? null;
            if ($billing === null || Row::string($billing, 'billing_currency') !== Currency::NGN->value) {
                return $this->unplaced($transferId, 'account_currency', $verification, $transferAccountId, $accountId, $now);
            }

            $at = self::utc($now);
            $before = $credit->ledger($accountId, Currency::NGN);
            $day = Row::int($this->repository->fetchAll(
                "SELECT CAST(COALESCE(SUM(t.amount_minor), 0) AS SIGNED) AS day_minor
                 FROM credit_topups t JOIN payment_attempts a ON a.topup_id = t.id
                 WHERE t.account_id = :account AND t.currency = 'NGN' AND t.created_at > :day AND a.state NOT IN ('failed', 'abandoned')",
                ['account' => $accountId, 'day' => self::utc($now->modify('-24 hours'))],
            )[0] ?? [], 'day_minor');
            $limits = TopUpLimits::for(Currency::NGN);
            $overLimit = $paid->minorUnits > $limits->maximum || $before + $paid->minorUnits > $limits->held || $day + $paid->minorUnits > $limits->perDay;

            // PRC-003: money in fixes the billing currency, as a first invoice or top-up does.
            $this->connection->execute(
                'UPDATE account_billing_details SET currency_locked_at = COALESCE(currency_locked_at, :at) WHERE account_id = :account',
                ['at' => $at, 'account' => $accountId],
            );
            $year = (int) $now->setTimezone(new \DateTimeZone('UTC'))->format('Y');
            $number = DocumentNumber::topUp($year, $this->next($year));
            $topUpId = bin2hex(random_bytes(16));
            $attemptId = bin2hex(random_bytes(16));
            $reference = PaymentReference::generate($now);
            $requestedBy = Row::string($account, 'requested_by');
            $this->connection->execute(
                'INSERT INTO credit_topups (id, number, account_id, requested_by, amount_minor, currency, created_at)
                 VALUES (:id, :number, :account, :by, :amount, :currency, :at)',
                ['id' => $topUpId, 'number' => $number, 'account' => $accountId, 'by' => $requestedBy, 'amount' => $paid->minorUnits, 'currency' => $paid->currency->value, 'at' => $at],
            );
            // BT-6: succeeded from the start, so no verify schedule ever picks it up; Paystack's transaction ID lets refunds and the nightly comparison find it.
            $feeMoney = $verification->fee !== null && $verification->fee->currency === $paid->currency ? $verification->fee : null;
            $fee = $feeMoney?->minorUnits;
            $this->connection->execute(
                'INSERT INTO payment_attempts (id, reference, account_id, topup_id, initiated_by, gateway, state, amount_minor, surcharge_minor, currency,
                     idempotency_key, request_hash, gateway_transaction_id, paid_minor, paid_currency, fee_minor, paid_at, created_at, state_changed_at)
                 VALUES (:id, :reference, :account, :topup, :by, :gateway, :state, :amount, 0, :currency,
                     :key, :hash, :tx, :paid, :paid_currency, :fee, :paid_at, :created, :changed)',
                [
                    'id' => $attemptId,
                    'reference' => $reference->value,
                    'account' => $accountId,
                    'topup' => $topUpId,
                    'by' => $requestedBy,
                    'gateway' => Gateway::Paystack->value,
                    'state' => PaymentAttemptState::Succeeded->value,
                    'amount' => $paid->minorUnits,
                    'currency' => $paid->currency->value,
                    'key' => 'transfer-' . $transferId,
                    'hash' => hash('sha256', 'transfer|' . $verification->reference),
                    'tx' => $transaction,
                    'paid' => $paid->minorUnits,
                    'paid_currency' => $paid->currency->value,
                    'fee' => $fee,
                    'paid_at' => self::utc($verification->paidAt ?? $now),
                    'created' => $at,
                    'changed' => $at,
                ],
            );
            // TF-6 unchanged: DR Paystack clearing / CR the customer's credit; BT-8: the fee is ours.
            $this->ledger->postInCurrentTransaction(Postings::creditTopUp(self::entryId(), $attemptId, $accountId, Gateway::Paystack, $paid, $now));
            if ($feeMoney !== null && $feeMoney->minorUnits > 0) {
                $this->ledger->postInCurrentTransaction(Postings::gatewayFee(self::entryId(), $attemptId, Gateway::Paystack, $feeMoney, $now));
            }
            $this->connection->execute(
                "UPDATE bank_transfer_receipts SET state = 'credited', transfer_account_id = :account, attempt_id = :attempt, gateway_transaction_id = :tx,
                     amount_minor = :amount, currency = :currency, claimed_at = NULL, next_check_at = NULL, state_changed_at = :at
                 WHERE id = :id AND state = 'pending'",
                ['account' => $transferAccountId, 'attempt' => $attemptId, 'tx' => $transaction, 'amount' => $paid->minorUnits, 'currency' => $paid->currency->value, 'at' => $at, 'id' => $transferId],
            );

            return TransferPlacement::credited($accountId, $attemptId, $reference->value, $number, $overLimit);
        });
    }

    public function rescheduled(string $transferId, int $checksSeen, \DateTimeImmutable $nextCheckAt, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            "UPDATE bank_transfer_receipts SET checks = :checks, next_check_at = :next, claimed_at = NULL WHERE id = :id AND state = 'pending' AND checks = :seen",
            ['checks' => $checksSeen + 1, 'next' => self::utc($nextCheckAt), 'id' => $transferId, 'seen' => $checksSeen],
        ) === 1;
    }

    public function unresolved(string $transferId, int $checksSeen, string $reason, \DateTimeImmutable $now): bool
    {
        if (preg_match(self::REASON, $reason) !== 1) {
            throw new \InvalidArgumentException('Reasons are fixed codes.');
        }

        return $this->connection->execute(
            "UPDATE bank_transfer_receipts SET state = 'unresolved', reason = :reason, checks = :checks, next_check_at = NULL, claimed_at = NULL, state_changed_at = :at
             WHERE id = :id AND state = 'pending' AND checks = :seen",
            ['reason' => $reason, 'checks' => $checksSeen + 1, 'at' => self::utc($now), 'id' => $transferId, 'seen' => $checksSeen],
        ) === 1;
    }

    public function credited(Gateway $gateway, string $gatewayTransactionId): bool
    {
        return $this->repository->fetchAll(
            "SELECT id FROM bank_transfer_receipts WHERE gateway = :gateway AND gateway_transaction_id = :tx AND state = 'credited'",
            ['gateway' => $gateway->value, 'tx' => $gatewayTransactionId],
        ) !== [];
    }

    /** BT-9: kept for staff with its reason; no money is booked. */
    private function unplaced(string $transferId, string $reason, TransferVerification $verification, ?string $transferAccountId, ?string $accountId, \DateTimeImmutable $now, bool $keepTransaction = true): TransferPlacement
    {
        $paid = $verification->amount;
        $this->connection->execute(
            "UPDATE bank_transfer_receipts SET state = 'unplaced', reason = :reason, transfer_account_id = :account, gateway_transaction_id = :tx,
                 amount_minor = :amount, currency = :currency, claimed_at = NULL, next_check_at = NULL, state_changed_at = :at
             WHERE id = :id AND state = 'pending'",
            [
                'reason' => $reason,
                'account' => $transferAccountId,
                'tx' => $keepTransaction ? $verification->gatewayTransactionId : null,
                'amount' => $paid?->minorUnits,
                'currency' => $paid?->currency->value,
                'at' => self::utc($now),
                'id' => $transferId,
            ],
        );

        return TransferPlacement::unplaced($reason, $accountId);
    }

    private function next(int $year): int
    {
        $this->connection->execute(
            "INSERT INTO document_sequences (kind, year, seq_value) VALUES ('topup', :year, 1) ON DUPLICATE KEY UPDATE seq_value = seq_value + 1",
            ['year' => $year],
        );

        return Row::int($this->repository->fetchAll("SELECT seq_value FROM document_sequences WHERE kind = 'topup' AND year = :year FOR UPDATE", ['year' => $year])[0] ?? [], 'seq_value');
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    private static function entryId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }

    private static function time(string $mysqlUtc): \DateTimeImmutable
    {
        return new \DateTimeImmutable($mysqlUtc, new \DateTimeZone('UTC'));
    }
}
