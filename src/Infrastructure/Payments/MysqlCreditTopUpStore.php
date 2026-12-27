<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\CreditTopUpStore;
use PaxofiCloud\Application\Contracts\DuplicateIdempotencyKey;
use PaxofiCloud\Application\Contracts\TopUpStanding;
use PaxofiCloud\Application\Payments\NewCreditTopUp;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Orders\DocumentNumber;
use PaxofiCloud\Domain\Payments\PaymentAttemptState;
use PaxofiCloud\Domain\Payments\TopUpLimits;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Top-ups of account credit in MySQL (THREAT-MODEL-PAYMENTS.md TF-2 to TF-4), under the one lock for an account's credit (AR-3). */
final readonly class MysqlCreditTopUpStore implements CreditTopUpStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
    ) {
    }

    public function standing(string $accountId, Currency $currency, \DateTimeImmutable $now): TopUpStanding
    {
        $credit = new CreditAvailability($this->repository);
        $used = $this->used($accountId, $currency, $now);

        $standing = $credit->standing($accountId, $currency);
        $room = $standing->onHold ? 0 : TopUpLimits::for($currency)->room($credit->ledger($accountId, $currency), $used['open'], $used['day']);

        return new TopUpStanding($standing->balance, $room, $standing->onHold);
    }

    public function create(NewCreditTopUp $topUp): string
    {
        try {
            /** @var string */
            return $this->transactions->transaction(fn (): string => $this->insert($topUp));
        } catch (PaymentRefused $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            // PCF wraps the driver error; look for the unique-key violation on the idempotency index.
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && str_contains($cause->getMessage(), 'uq_payment_attempts_idempotency')) {
                    throw new DuplicateIdempotencyKey('Idempotency key already used.', 0, $e);
                }
            }
            throw $e;
        }
    }

    public function recent(string $accountId, int $limit): array
    {
        $rows = [];
        foreach ($this->repository->fetchAll(
            "SELECT t.number, t.amount_minor, t.currency, t.created_at, a.reference, a.gateway, a.state, a.surcharge_minor, a.paid_at,
                    (SELECT COALESCE(SUM(r.amount_minor), 0) FROM refunds r WHERE r.attempt_id = a.id AND r.state = 'completed') AS refunded
             FROM credit_topups t JOIN payment_attempts a ON a.topup_id = t.id AND a.account_id = t.account_id
             WHERE t.account_id = :account AND a.state NOT IN ('failed', 'abandoned')
             ORDER BY t.created_at DESC, t.id LIMIT " . max(1, min(100, $limit)),
            ['account' => $accountId],
        ) as $row) {
            $paid = $row['paid_at'] ?? null;
            $rows[] = [
                'number' => Row::string($row, 'number'),
                'reference' => Row::string($row, 'reference'),
                'gateway' => Row::string($row, 'gateway'),
                'state' => self::shown(PaymentAttemptState::from(Row::string($row, 'state'))),
                'credit' => Row::int($row, 'amount_minor'),
                'fee' => Row::int($row, 'surcharge_minor'),
                'refunded' => Row::int($row, 'refunded'),
                'currency' => Row::string($row, 'currency'),
                'created_at' => self::atom(Row::string($row, 'created_at')),
                'paid_at' => is_string($paid) ? self::atom($paid) : null,
            ];
        }

        return $rows;
    }

    /** @return 'added'|'open'|'review' */
    public static function shown(PaymentAttemptState $state): string
    {
        return match ($state) {
            PaymentAttemptState::Initiated, PaymentAttemptState::Pending, PaymentAttemptState::Unknown => 'open',
            PaymentAttemptState::AmountMismatch => 'review',
            default => 'added',
        };
    }

    private static function atom(string $mysqlUtc): string
    {
        return (new \DateTimeImmutable($mysqlUtc, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
    }

    private function insert(NewCreditTopUp $topUp): string
    {
        $account = $topUp->accountId;
        $currency = $topUp->credit->currency;
        $at = self::utc($topUp->createdAt);
        $credit = new CreditAvailability($this->repository);
        $credit->lock($account);
        // TF-11: money added now could not be used, and must not join credit that is in dispute.
        if ($credit->onHold($account)) {
            throw new PaymentRefused(PaymentRefused::CREDIT_ON_HOLD);
        }

        // TF-2: read with a lock, so a change of currency that just committed is seen.
        $billing = $this->repository->fetchAll(
            'SELECT billing_currency FROM account_billing_details WHERE account_id = :account FOR UPDATE',
            ['account' => $account],
        )[0] ?? null;
        if ($billing === null || Row::string($billing, 'billing_currency') !== $currency->value) {
            throw new PaymentRefused(PaymentRefused::BILLING_DETAILS);
        }
        if ($this->repository->fetchAll(
            "SELECT id FROM identities WHERE id = :id AND status = 'active' AND verified_at IS NOT NULL",
            ['id' => $topUp->requestedBy],
        ) === []) {
            throw new PaymentRefused(PaymentRefused::EMAIL_UNCONFIRMED);
        }

        $used = $this->used($account, $currency, $topUp->createdAt);
        // The same key sent twice at once: the second waited for the lock and must not meet a limit the first used up.
        if ($this->repository->fetchAll(
            'SELECT id FROM payment_attempts WHERE account_id = :account AND idempotency_key = :key',
            ['account' => $account, 'key' => $topUp->idempotencyKey],
        ) !== []) {
            throw new DuplicateIdempotencyKey('Idempotency key already used.');
        }
        if ($used['hour'] >= TopUpLimits::STARTS_PER_HOUR) {
            throw new PaymentRefused(PaymentRefused::TOO_MANY, 3600);
        }
        if ($topUp->credit->minorUnits > TopUpLimits::for($currency)->room($credit->ledger($account, $currency), $used['open'], $used['day'])) {
            throw new PaymentRefused(PaymentRefused::CREDIT_LIMIT);
        }

        // PRC-003: the first top-up fixes the billing currency, as the first invoice does.
        $this->connection->execute(
            'UPDATE account_billing_details SET currency_locked_at = COALESCE(currency_locked_at, :at) WHERE account_id = :account',
            ['at' => $at, 'account' => $account],
        );
        $year = (int) $topUp->createdAt->setTimezone(new \DateTimeZone('UTC'))->format('Y');
        $number = DocumentNumber::topUp($year, $this->next($year));
        $this->connection->execute(
            'INSERT INTO credit_topups (id, number, account_id, requested_by, amount_minor, currency, created_at)
             VALUES (:id, :number, :account, :by, :amount, :currency, :at)',
            [
                'id' => $topUp->id,
                'number' => $number,
                'account' => $account,
                'by' => $topUp->requestedBy,
                'amount' => $topUp->credit->minorUnits,
                'currency' => $currency->value,
                'at' => $at,
            ],
        );
        $this->connection->execute(
            'INSERT INTO payment_attempts (id, reference, account_id, topup_id, initiated_by, gateway, state, amount_minor, surcharge_minor, currency,
                 idempotency_key, request_hash, created_at, state_changed_at)
             VALUES (:id, :reference, :account, :topup, :by, :gateway, :state, :amount, :surcharge, :currency, :key, :hash, :created, :changed)',
            [
                'id' => $topUp->attemptId,
                'reference' => $topUp->reference->value,
                'account' => $account,
                'topup' => $topUp->id,
                'by' => $topUp->requestedBy,
                'gateway' => $topUp->gateway->value,
                'state' => PaymentAttemptState::Initiated->value,
                'amount' => $topUp->credit->add($topUp->fee)->minorUnits,
                'surcharge' => $topUp->fee->minorUnits,
                'currency' => $currency->value,
                'key' => $topUp->idempotencyKey,
                'hash' => $topUp->requestHash,
                'created' => $at,
                'changed' => $at,
            ],
        );

        return $number;
    }

    /**
     * TF-3: what is still open, what was opened or paid in the last 24 hours,
     * and how many were started in the last hour whatever became of them.
     *
     * @return array{open: int, day: int, hour: int}
     */
    private function used(string $accountId, Currency $currency, \DateTimeImmutable $now): array
    {
        $row = $this->repository->fetchAll(
            "SELECT CAST(COALESCE(SUM(IF(a.state IN ('initiated', 'pending', 'unknown'), t.amount_minor, 0)), 0) AS SIGNED) AS open_minor,
                    CAST(COALESCE(SUM(IF(a.state NOT IN ('failed', 'abandoned') AND t.created_at > :day, t.amount_minor, 0)), 0) AS SIGNED) AS day_minor,
                    CAST(COALESCE(SUM(t.created_at > :hour), 0) AS SIGNED) AS started
             FROM credit_topups t JOIN payment_attempts a ON a.topup_id = t.id
             WHERE t.account_id = :account AND t.currency = :currency AND t.created_at > :since",
            [
                'day' => self::utc($now->modify('-24 hours')),
                'hour' => self::utc($now->modify('-1 hour')),
                'account' => $accountId,
                'currency' => $currency->value,
                // The last gateway check is a day after the start; a week leaves nothing open behind.
                'since' => self::utc($now->modify('-7 days')),
            ],
        )[0] ?? [];

        return ['open' => Row::int($row, 'open_minor'), 'day' => Row::int($row, 'day_minor'), 'hour' => Row::int($row, 'started')];
    }

    private function next(int $year): int
    {
        $this->connection->execute(
            "INSERT INTO document_sequences (kind, year, seq_value) VALUES ('topup', :year, 1) ON DUPLICATE KEY UPDATE seq_value = seq_value + 1",
            ['year' => $year],
        );

        return Row::int($this->repository->fetchAll("SELECT seq_value FROM document_sequences WHERE kind = 'topup' AND year = :year FOR UPDATE", ['year' => $year])[0] ?? [], 'seq_value');
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
