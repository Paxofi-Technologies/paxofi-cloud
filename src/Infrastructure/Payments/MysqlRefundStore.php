<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\Ledger;
use PaxofiCloud\Application\Contracts\RefundStore;
use PaxofiCloud\Application\Payments\NewRefund;
use PaxofiCloud\Application\Payments\RefundOutcome;
use PaxofiCloud\Application\Payments\RefundRefused;
use PaxofiCloud\Domain\Ledger\EntryKind;
use PaxofiCloud\Domain\Ledger\Postings;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Orders\CreditNoteSplit;
use PaxofiCloud\Domain\Orders\DocumentNumber;
use PaxofiCloud\Domain\Orders\InvoiceStatus;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PaxofiCloud\Domain\Payments\PaymentAttemptState;
use PaxofiCloud\Domain\Payments\RefundDestination;
use PaxofiCloud\Domain\Payments\RefundPolicy;
use PaxofiCloud\Domain\Payments\RefundReason;
use PaxofiCloud\Domain\Payments\RefundState;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Refunds and credit notes in MySQL (THREAT-MODEL-PAYMENTS.md PY-22 to
 * PY-25). Every write locks the payment attempt row first (then the refund,
 * then the invoice: one order everywhere, so two writers wait rather than
 * deadlock) and works out the refundable amount again under that lock, in
 * the same transaction as the change it allows (PT-40). Approval issues
 * the credit note, posts the ledger and, when the invoice is fully
 * credited, cancels an order that is still only paid (PT-46).
 */
final readonly class MysqlRefundStore implements RefundStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
        private Ledger $ledger,
    ) {
    }

    public function request(NewRefund $refund): RefundOutcome
    {
        /** @var RefundOutcome */
        return $this->transactions->transaction(function () use ($refund): RefundOutcome {
            $attempt = $this->repository->fetchAll(
                'SELECT id, account_id, invoice_id, state, paid_minor, paid_currency, surcharge_minor FROM payment_attempts WHERE reference = :reference FOR UPDATE',
                ['reference' => $refund->payment->value],
            )[0] ?? null;
            if ($attempt === null) {
                throw new RefundRefused(RefundRefused::NOT_FOUND);
            }
            $attemptId = Row::string($attempt, 'id');
            $currency = $this->refundableCurrency($attempt);
            if (!$this->appliedToInvoice($attemptId) && $refund->destination === RefundDestination::Credit) {
                throw new RefundRefused(RefundRefused::CREDIT_NOT_ALLOWED);
            }
            $live = $this->liveRefunds($attemptId, null);
            $this->checkRefundable(Row::int($attempt, 'paid_minor'), $live, $refund->amountMinor);
            $needsApproval = RefundPolicy::needsApproval($currency, $live, $refund->amountMinor);

            $at = self::utc($refund->at);
            $this->connection->execute(
                'INSERT INTO refunds (id, account_id, attempt_id, invoice_id, destination, state, amount_minor, currency, reason, note, needs_approval,
                     requested_by, requested_at, state_changed_at)
                 VALUES (:id, :account, :attempt, :invoice, :destination, :state, :amount, :currency, :reason, :note, :needs, :by, :at, :changed)',
                [
                    'id' => $refund->id,
                    'account' => Row::string($attempt, 'account_id'),
                    'attempt' => $attemptId,
                    'invoice' => Row::string($attempt, 'invoice_id'),
                    'destination' => $refund->destination->value,
                    'state' => RefundState::PendingApproval->value,
                    'amount' => $refund->amountMinor,
                    'currency' => $currency->value,
                    'reason' => $refund->reason->value,
                    'note' => $refund->note,
                    'needs' => $needsApproval ? 1 : 0,
                    'by' => $refund->requestedBy,
                    'at' => $at,
                    'changed' => $at,
                ],
            );
            $row = $this->refundRow($refund->id, false);
            if ($needsApproval) {
                return self::outcome($row, RefundState::PendingApproval);
            }

            return $this->settleApproval($row, $attempt, null, $refund->at);
        });
    }

    public function approve(string $refundId, string $staffId, \DateTimeImmutable $now): RefundOutcome
    {
        /** @var RefundOutcome */
        return $this->transactions->transaction(function () use ($refundId, $staffId, $now): RefundOutcome {
            [$row, $attempt] = $this->lockPending($refundId);
            if (Row::string($row, 'requested_by') === $staffId) {
                throw new RefundRefused(RefundRefused::OWN_REFUND);
            }
            $this->refundableCurrency($attempt);
            $this->checkRefundable(Row::int($attempt, 'paid_minor'), $this->liveRefunds(Row::string($attempt, 'id'), $refundId), Row::int($row, 'amount_minor'));

            return $this->settleApproval($row, $attempt, $staffId, $now);
        });
    }

    public function reject(string $refundId, string $staffId, \DateTimeImmutable $now): RefundOutcome
    {
        /** @var RefundOutcome */
        return $this->transactions->transaction(function () use ($refundId, $staffId, $now): RefundOutcome {
            [$row] = $this->lockPending($refundId);

            return $this->close($row, RefundState::Rejected, $staffId, $now);
        });
    }

    public function cancel(string $refundId, string $staffId, bool $mayCancelAny, \DateTimeImmutable $now): RefundOutcome
    {
        /** @var RefundOutcome */
        return $this->transactions->transaction(function () use ($refundId, $staffId, $mayCancelAny, $now): RefundOutcome {
            [$row] = $this->lockPending($refundId);
            if (!$mayCancelAny && Row::string($row, 'requested_by') !== $staffId) {
                throw new RefundRefused(RefundRefused::NOT_YOURS);
            }

            return $this->close($row, RefundState::Cancelled, $staffId, $now);
        });
    }

    public function list(?RefundState $state, int $limit): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT r.id, r.state, r.destination, r.reason, r.note, r.amount_minor, r.currency, r.needs_approval, r.requested_by, r.requested_at,
                    r.approved_at, r.closed_at, r.failure_reason, r.completed_at,
                    a.reference, a.gateway, i.number AS invoice_number, o.id AS order_id, o.number AS order_number,
                    rq.full_name AS requested_by_name, ap.full_name AS approved_by_name, cl.full_name AS closed_by_name, cn.number AS credit_note_number
             FROM refunds r
             JOIN payment_attempts a ON a.id = r.attempt_id
             JOIN invoices i ON i.id = r.invoice_id
             JOIN orders o ON o.id = i.order_id
             JOIN staff_members rq ON rq.id = r.requested_by
             LEFT JOIN staff_members ap ON ap.id = r.approved_by
             LEFT JOIN staff_members cl ON cl.id = r.closed_by
             LEFT JOIN credit_notes cn ON cn.refund_id = r.id
             WHERE (:any_state = 1 OR r.state = :state)
             ORDER BY r.requested_at DESC, r.id DESC LIMIT 200',
            ['any_state' => $state === null ? 1 : 0, 'state' => $state === null ? '' : $state->value],
        );
        $rows = array_slice($rows, 0, max(1, min(200, $limit)));

        return array_map(static fn (array $r): array => [
            'id' => Row::string($r, 'id'),
            'state' => Row::string($r, 'state'),
            'destination' => Row::string($r, 'destination'),
            'reason' => Row::string($r, 'reason'),
            'note' => self::nullableString($r, 'note'),
            'amount_minor' => Row::int($r, 'amount_minor'),
            'currency' => Row::string($r, 'currency'),
            'needs_approval' => Row::int($r, 'needs_approval') === 1,
            'payment_reference' => Row::string($r, 'reference'),
            'gateway' => Row::string($r, 'gateway'),
            'invoice_number' => Row::string($r, 'invoice_number'),
            'order_id' => Row::string($r, 'order_id'),
            'order_number' => Row::string($r, 'order_number'),
            'requested_by' => Row::string($r, 'requested_by'),
            'requested_by_name' => Row::string($r, 'requested_by_name'),
            'requested_at' => self::atom(Row::string($r, 'requested_at')),
            'approved_by_name' => self::nullableString($r, 'approved_by_name'),
            'approved_at' => self::nullableAtom($r, 'approved_at'),
            'closed_by_name' => self::nullableString($r, 'closed_by_name'),
            'closed_at' => self::nullableAtom($r, 'closed_at'),
            'credit_note_number' => self::nullableString($r, 'credit_note_number'),
            'failure_reason' => self::nullableString($r, 'failure_reason'),
            'completed_at' => self::nullableAtom($r, 'completed_at'),
        ], $rows);
    }

    public function noticeDetails(string $refundId): ?array
    {
        $row = $this->repository->fetchAll(
            "SELECT i.number AS invoice_number, o.number AS order_number, idn.email, idn.full_name FROM refunds r
             JOIN invoices i ON i.id = r.invoice_id
             JOIN orders o ON o.id = i.order_id
             LEFT JOIN account_members m ON m.account_id = r.account_id AND m.role = 'owner'
             LEFT JOIN identities idn ON idn.id = m.identity_id AND idn.status = 'active'
             WHERE r.id = :id ORDER BY idn.id IS NULL, m.created_at LIMIT 1",
            ['id' => $refundId],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }
        $email = $row['email'] ?? null;
        $name = $row['full_name'] ?? null;

        return [
            'invoice_number' => Row::string($row, 'invoice_number'),
            'order_number' => Row::string($row, 'order_number'),
            'owner_email' => is_string($email) && $email !== '' ? $email : null,
            'owner_name' => is_string($name) ? $name : '',
        ];
    }

    /**
     * Locks the refund's payment attempt, then the refund, and returns both
     * while the refund is still waiting for a decision.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function lockPending(string $refundId): array
    {
        $attemptId = $this->repository->fetchAll('SELECT attempt_id FROM refunds WHERE id = :id', ['id' => $refundId])[0]['attempt_id'] ?? null;
        if (!is_string($attemptId)) {
            throw new RefundRefused(RefundRefused::NOT_FOUND);
        }
        $attempt = $this->repository->fetchAll(
            'SELECT id, account_id, invoice_id, state, paid_minor, paid_currency, surcharge_minor FROM payment_attempts WHERE id = :id FOR UPDATE',
            ['id' => $attemptId],
        )[0] ?? throw new RefundRefused(RefundRefused::NOT_FOUND);
        $row = $this->refundRow($refundId, true);
        if (Row::string($row, 'state') !== RefundState::PendingApproval->value) {
            throw new RefundRefused(RefundRefused::NOT_PENDING);
        }

        return [$row, $attempt];
    }

    /** @return array<string, mixed> */
    private function refundRow(string $refundId, bool $lock): array
    {
        $rows = $lock
            ? $this->repository->fetchAll(
                'SELECT id, account_id, attempt_id, invoice_id, destination, state, amount_minor, currency, reason, needs_approval, requested_by
                 FROM refunds WHERE id = :id FOR UPDATE',
                ['id' => $refundId],
            )
            : $this->repository->fetchAll(
                'SELECT id, account_id, attempt_id, invoice_id, destination, state, amount_minor, currency, reason, needs_approval, requested_by
                 FROM refunds WHERE id = :id',
                ['id' => $refundId],
            );

        return $rows[0] ?? throw new RefundRefused(RefundRefused::NOT_FOUND);
    }

    /**
     * The attempt's settled currency, when it may be refunded at all (PT-43).
     *
     * @param array<string, mixed> $attempt
     */
    private function refundableCurrency(array $attempt): Currency
    {
        $state = PaymentAttemptState::from(Row::string($attempt, 'state'));
        if (!in_array($state, [PaymentAttemptState::Succeeded, PaymentAttemptState::PartiallyRefunded], true)
            || ($attempt['paid_minor'] ?? null) === null || ($attempt['paid_currency'] ?? null) === null) {
            throw new RefundRefused(RefundRefused::NOT_REFUNDABLE);
        }

        return Currency::fromCode(Row::string($attempt, 'paid_currency'));
    }

    private function checkRefundable(int $paidMinor, int $liveMinor, int $amountMinor): void
    {
        $refundable = RefundPolicy::refundable($paidMinor, $liveMinor);
        if ($refundable === 0) {
            throw new RefundRefused(RefundRefused::NOT_REFUNDABLE);
        }
        if ($amountMinor > $refundable) {
            throw new RefundRefused(RefundRefused::EXCEEDS_REFUNDABLE);
        }
    }

    /** The total of the attempt's refunds that still count (PY-22), leaving out one refund when it is the one being decided. */
    private function liveRefunds(string $attemptId, ?string $except): int
    {
        $rows = $this->repository->fetchAll(
            "SELECT COALESCE(SUM(amount_minor), 0) AS total FROM refunds
             WHERE attempt_id = :attempt AND state IN ('pending_approval', 'approved', 'submitted', 'completed') AND id <> :except",
            // Refund ids are never empty, so '' leaves out nothing.
            ['attempt' => $attemptId, 'except' => $except ?? ''],
        );

        return Row::int($rows[0] ?? ['total' => 0], 'total');
    }

    /** Whether the attempt paid its invoice (PY-9) rather than going to account credit (PY-12). */
    private function appliedToInvoice(string $attemptId): bool
    {
        return $this->repository->fetchAll(
            'SELECT 1 AS found FROM journal_entries WHERE source_key = :key',
            ['key' => EntryKind::Payment->value . ':' . $attemptId],
        ) !== [];
    }

    /**
     * PY-24/PY-25 for an approved refund: the credit note and its ledger
     * entry when the payment paid its invoice; then `completed` for a credit
     * refund or `approved` for a gateway one.
     *
     * @param array<string, mixed> $row the refund, locked
     * @param array<string, mixed> $attempt the payment attempt, locked
     */
    private function settleApproval(array $row, array $attempt, ?string $approvedBy, \DateTimeImmutable $now): RefundOutcome
    {
        $refundId = Row::string($row, 'id');
        $attemptId = Row::string($attempt, 'id');
        $account = Row::string($row, 'account_id');
        $amount = Row::int($row, 'amount_minor');
        $currency = Currency::fromCode(Row::string($row, 'currency'));
        $destination = RefundDestination::from(Row::string($row, 'destination'));

        $creditNoteId = null;
        $creditNoteNumber = null;
        $fullyCredited = false;
        $orderCancelled = false;
        if ($this->appliedToInvoice($attemptId)) {
            $invoice = $this->repository->fetchAll(
                'SELECT id, order_id, status, total_minor, tax_minor FROM invoices WHERE id = :id FOR UPDATE',
                ['id' => Row::string($row, 'invoice_id')],
            )[0] ?? throw new \RuntimeException('Refund without its invoice.');
            $credited = $this->repository->fetchAll(
                'SELECT COALESCE(SUM(total_minor), 0) AS total, COALESCE(SUM(tax_minor), 0) AS tax, COALESCE(SUM(surcharge_minor), 0) AS surcharge
                 FROM credit_notes WHERE invoice_id = :invoice',
                ['invoice' => Row::string($invoice, 'id')],
            )[0] ?? ['total' => 0, 'tax' => 0, 'surcharge' => 0];
            $creditedTotal = Row::int($credited, 'total');
            $creditedSurcharge = Row::int($credited, 'surcharge');
            $split = CreditNoteSplit::of(
                Row::int($invoice, 'total_minor'),
                Row::int($invoice, 'tax_minor'),
                Row::int($attempt, 'surcharge_minor'),
                $creditedTotal,
                Row::int($credited, 'tax'),
                $creditedSurcharge,
                $amount,
            );
            $year = (int) $now->setTimezone(new \DateTimeZone('UTC'))->format('Y');
            $creditNoteId = bin2hex(random_bytes(16));
            $creditNoteNumber = DocumentNumber::creditNote($year, $this->nextCreditNote($year));
            $this->connection->execute(
                'INSERT INTO credit_notes (id, number, account_id, invoice_id, refund_id, currency, net_minor, tax_minor, surcharge_minor, total_minor, issued_at)
                 VALUES (:id, :number, :account, :invoice, :refund, :currency, :net, :tax, :surcharge, :total, :at)',
                [
                    'id' => $creditNoteId,
                    'number' => $creditNoteNumber,
                    'account' => $account,
                    'invoice' => Row::string($invoice, 'id'),
                    'refund' => $refundId,
                    'currency' => $currency->value,
                    'net' => $split->netMinor,
                    'tax' => $split->taxMinor,
                    'surcharge' => $split->surchargeMinor,
                    'total' => $split->totalMinor(),
                    'at' => self::utc($now),
                ],
            );
            $this->ledger->postInCurrentTransaction(Postings::creditNote(
                bin2hex(random_bytes(16)),
                $creditNoteId,
                $account,
                $currency,
                $split->netMinor,
                $split->taxMinor,
                $split->surchargeMinor,
                $now,
            ));
            if ($split->finishesInvoice(Row::int($invoice, 'total_minor'), $creditedTotal, $creditedSurcharge)) {
                $fullyCredited = $this->connection->execute(
                    'UPDATE invoices SET status = :status, status_changed_at = :at WHERE id = :id AND status = :paid',
                    ['status' => InvoiceStatus::Paid->to(InvoiceStatus::Refunded)->value, 'at' => self::utc($now), 'id' => Row::string($invoice, 'id'), 'paid' => InvoiceStatus::Paid->value],
                ) === 1;
                // PT-46: nothing is provisioned for an order whose money was given back; once fulfilment has started the order stays as it is.
                $orderCancelled = $this->connection->execute(
                    'UPDATE orders SET status = :status, status_changed_at = :at WHERE id = :id AND status = :paid',
                    ['status' => OrderStatus::Paid->to(OrderStatus::Cancelled)->value, 'at' => self::utc($now), 'id' => Row::string($invoice, 'order_id'), 'paid' => OrderStatus::Paid->value],
                ) === 1;
            }
        }

        $state = $destination === RefundDestination::Credit ? RefundState::Completed : RefundState::Approved;
        RefundState::PendingApproval->to($state);
        $at = self::utc($now);
        $updated = $this->connection->execute(
            'UPDATE refunds SET state = :state, approved_by = :by, approved_at = :approved_at, completed_at = :completed_at, state_changed_at = :at
             WHERE id = :id AND state = :pending',
            [
                'state' => $state->value,
                'by' => $approvedBy,
                'approved_at' => $approvedBy === null ? null : $at,
                'completed_at' => $state === RefundState::Completed ? $at : null,
                'at' => $at,
                'id' => $refundId,
                'pending' => RefundState::PendingApproval->value,
            ],
        );
        if ($updated !== 1) {
            throw new RefundRefused(RefundRefused::NOT_PENDING);
        }
        if ($state === RefundState::Completed) {
            $this->markAttemptRefunded($attemptId, Row::int($attempt, 'paid_minor'), $now);
        }

        return self::outcome($row, $state, $creditNoteId, $creditNoteNumber, $fullyCredited, $orderCancelled, new Money($amount, $currency));
    }

    /** PY-25: partially_refunded, then refunded once completed refunds reach what was paid. */
    private function markAttemptRefunded(string $attemptId, int $paidMinor, \DateTimeImmutable $now): void
    {
        $completed = Row::int($this->repository->fetchAll(
            "SELECT COALESCE(SUM(amount_minor), 0) AS total FROM refunds WHERE attempt_id = :attempt AND state = 'completed'",
            ['attempt' => $attemptId],
        )[0] ?? ['total' => 0], 'total');
        $state = $completed >= $paidMinor ? PaymentAttemptState::Refunded : PaymentAttemptState::PartiallyRefunded;
        $this->connection->execute(
            "UPDATE payment_attempts SET state = :state, state_changed_at = :at WHERE id = :id AND state IN ('succeeded', 'partially_refunded') AND state <> :same",
            ['state' => $state->value, 'at' => self::utc($now), 'id' => $attemptId, 'same' => $state->value],
        );
    }

    /** @param array<string, mixed> $row the refund, locked and pending */
    private function close(array $row, RefundState $state, string $staffId, \DateTimeImmutable $now): RefundOutcome
    {
        RefundState::PendingApproval->to($state);
        $at = self::utc($now);
        $updated = $this->connection->execute(
            'UPDATE refunds SET state = :state, closed_by = :by, closed_at = :closed_at, state_changed_at = :at WHERE id = :id AND state = :pending',
            ['state' => $state->value, 'by' => $staffId, 'closed_at' => $at, 'at' => $at, 'id' => Row::string($row, 'id'), 'pending' => RefundState::PendingApproval->value],
        );
        if ($updated !== 1) {
            throw new RefundRefused(RefundRefused::NOT_PENDING);
        }

        return self::outcome($row, $state);
    }

    /** Gap-free credit note numbers per year, under the sequence row lock (PT-44). */
    private function nextCreditNote(int $year): int
    {
        $this->connection->execute(
            "INSERT INTO document_sequences (kind, year, seq_value) VALUES ('credit', :year, 1) ON DUPLICATE KEY UPDATE seq_value = seq_value + 1",
            ['year' => $year],
        );

        return Row::int($this->repository->fetchAll("SELECT seq_value FROM document_sequences WHERE kind = 'credit' AND year = :year", ['year' => $year])[0] ?? [], 'seq_value');
    }

    /** @param array<string, mixed> $row */
    private static function outcome(
        array $row,
        RefundState $state,
        ?string $creditNoteId = null,
        ?string $creditNoteNumber = null,
        bool $fullyCredited = false,
        bool $orderCancelled = false,
        ?Money $amount = null,
    ): RefundOutcome {
        return new RefundOutcome(
            Row::string($row, 'id'),
            Row::string($row, 'account_id'),
            $state,
            Row::int($row, 'needs_approval') === 1,
            $amount ?? Money::of(Row::int($row, 'amount_minor'), Row::string($row, 'currency')),
            RefundDestination::from(Row::string($row, 'destination')),
            RefundReason::from(Row::string($row, 'reason')),
            Row::string($row, 'requested_by'),
            $creditNoteId,
            $creditNoteNumber,
            $fullyCredited,
            $orderCancelled,
        );
    }

    /** @param array<string, mixed> $row */
    private static function nullableString(array $row, string $column): ?string
    {
        return ($row[$column] ?? null) === null ? null : Row::string($row, $column);
    }

    /** @param array<string, mixed> $row */
    private static function nullableAtom(array $row, string $column): ?string
    {
        $value = self::nullableString($row, $column);

        return $value === null ? null : self::atom($value);
    }

    private static function atom(string $mysqlUtc): string
    {
        return (new \DateTimeImmutable($mysqlUtc, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
