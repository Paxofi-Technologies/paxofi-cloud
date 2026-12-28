<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\Ledger;
use PaxofiCloud\Application\Contracts\OrderCompensationStore;
use PaxofiCloud\Application\Contracts\PlanChangeCredits;
use PaxofiCloud\Application\Contracts\RefundPayoutStore;
use PaxofiCloud\Application\Contracts\RefundStore;
use PaxofiCloud\Application\Payments\Compensation;
use PaxofiCloud\Application\Payments\CompensationOutcome;
use PaxofiCloud\Application\Payments\NewRefund;
use PaxofiCloud\Application\Payments\RefundOutcome;
use PaxofiCloud\Application\Payments\RefundPayout;
use PaxofiCloud\Application\Payments\RefundRefused;
use PaxofiCloud\Domain\Ledger\EntryKind;
use PaxofiCloud\Domain\Ledger\Postings;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Orders\CreditNoteSplit;
use PaxofiCloud\Domain\Orders\DocumentNumber;
use PaxofiCloud\Domain\Orders\InvoiceStatus;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentAttemptState;
use PaxofiCloud\Domain\Payments\PaymentReference;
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
 * credited, cancels an order that is still only paid or held for fraud
 * review (PT-46, provisioning PV-63).
 *
 * A credit return (RC-1 to RC-5, provisioning PV-253 to PV-257) gives back
 * an invoice that was paid from account credit and could not be delivered.
 * It has no payment attempt, so its lock order is the refund, then the
 * invoice; it only ever goes back to credit, so it never reaches the
 * payout steps.
 *
 * A refund of a top-up (TF-10) is a refund of a payment that went to credit:
 * back to the same payment only, no more than the credit still available,
 * and with no invoice, credit note or order to change.
 *
 * The payments worker's payout steps (PY-27 to PY-29) follow the same lock
 * order and change a refund only from the state they expect, so a second
 * worker or a late answer changes nothing (PT-51).
 *
 * PT-97: MySQL shows a transaction the data as it was at its first plain
 * read. So every transaction here takes its locks before its first plain
 * read, and looks up what it has to lock before it starts; a sum read any
 * earlier would miss what another writer committed while this one waited.
 */
final readonly class MysqlRefundStore implements RefundStore, RefundPayoutStore, OrderCompensationStore, PlanChangeCredits
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    /** PY-31: a refund is sent to the gateway at most this many times. */
    public const int MAX_PAYOUT_TRIES = 3;
    private const int DUE_BATCH = 50;
    /** PV-40: how an automatic refund's requester is shown to staff. */
    public const string AUTOMATIC_REQUESTER = 'PaxofiCloud (automatic)';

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
                'SELECT id, account_id, invoice_id, topup_id, state, paid_minor, paid_currency, surcharge_minor FROM payment_attempts WHERE reference = :reference FOR UPDATE',
                ['reference' => $refund->payment->value],
            )[0] ?? null;
            if ($attempt === null) {
                throw new RefundRefused(RefundRefused::NOT_FOUND);
            }
            $this->lockCredit($attempt);
            $attemptId = Row::string($attempt, 'id');
            $currency = $this->refundableCurrency($attempt);
            if (!$this->appliedToInvoice($attemptId) && $refund->destination === RefundDestination::Credit) {
                throw new RefundRefused(RefundRefused::CREDIT_NOT_ALLOWED);
            }
            $live = $this->liveRefunds($attemptId, null);
            $this->checkRefundable(self::returnable($attempt), $live, $refund->amountMinor);
            $this->checkCredit($attempt, $refund->amountMinor, $currency, null);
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
                    'invoice' => self::nullableString($attempt, 'invoice_id'),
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

    public function recordExternal(string $refundId, Gateway $gateway, string $gatewayRefundId, RefundReason $reason, ?string $note, string $staffId, \DateTimeImmutable $now): RefundOutcome
    {
        // Before the transaction (PT-97); an outside refund never moves to another payment.
        $attemptId = $this->repository->fetchAll(
            'SELECT attempt_id FROM external_refunds WHERE gateway = :gateway AND gateway_refund_id = :id',
            ['gateway' => $gateway->value, 'id' => $gatewayRefundId],
        )[0]['attempt_id'] ?? null;
        if (!is_string($attemptId)) {
            throw new RefundRefused(RefundRefused::NOT_FOUND);
        }

        /** @var RefundOutcome */
        return $this->transactions->transaction(function () use ($attemptId, $refundId, $gateway, $gatewayRefundId, $reason, $note, $staffId, $now): RefundOutcome {
            // The attempt first, then the outside row: the order every refund path locks in.
            $attempt = $this->repository->fetchAll(
                'SELECT id, account_id, invoice_id, topup_id, gateway, state, paid_minor, paid_currency, surcharge_minor FROM payment_attempts WHERE id = :id FOR UPDATE',
                ['id' => $attemptId],
            )[0] ?? throw new RefundRefused(RefundRefused::NOT_FOUND);
            $outside = $this->repository->fetchAll(
                'SELECT id, amount_minor, currency, status, refund_id FROM external_refunds WHERE gateway = :gateway AND gateway_refund_id = :id FOR UPDATE',
                ['gateway' => $gateway->value, 'id' => $gatewayRefundId],
            )[0] ?? throw new RefundRefused(RefundRefused::NOT_FOUND);
            // ER-11, PT-80: only money the gateway reports as returned, and only once (PT-78).
            if (Row::string($outside, 'status') !== 'completed' || ($outside['refund_id'] ?? null) !== null) {
                throw new RefundRefused(RefundRefused::NOT_RECORDABLE);
            }
            $currency = $this->refundableCurrency($attempt);
            $amount = Row::int($outside, 'amount_minor');
            if (Row::string($outside, 'currency') !== $currency->value) {
                throw new RefundRefused(RefundRefused::NOT_RECORDABLE);
            }
            // ER-12: the outside row is in the live total until it is claimed; it must fit without counting itself.
            $this->checkRefundable(Row::int($attempt, 'paid_minor'), $this->liveRefunds($attemptId, null) - $amount, $amount);

            $at = self::utc($now);
            // ER-11: always four-eyes, whatever the amount; the refund carries the gateway's ID from the start.
            $this->connection->execute(
                'INSERT INTO refunds (id, account_id, attempt_id, invoice_id, destination, state, amount_minor, currency, reason, note, needs_approval,
                     requested_by, requested_at, gateway_refund_id, state_changed_at)
                 VALUES (:id, :account, :attempt, :invoice, :destination, :state, :amount, :currency, :reason, :note, 1, :by, :at, :gateway_id, :changed)',
                [
                    'id' => $refundId,
                    'account' => Row::string($attempt, 'account_id'),
                    'attempt' => $attemptId,
                    'invoice' => self::nullableString($attempt, 'invoice_id'),
                    'destination' => RefundDestination::Gateway->value,
                    'state' => RefundState::PendingApproval->value,
                    'amount' => $amount,
                    'currency' => $currency->value,
                    'reason' => $reason->value,
                    'note' => $note,
                    'by' => $staffId,
                    'at' => $at,
                    'gateway_id' => $gatewayRefundId,
                    'changed' => $at,
                ],
            );
            // ER-13: claimed by this refund; from now on the refund row, not the outside row, counts against what is refundable.
            $this->connection->execute(
                'UPDATE external_refunds SET refund_id = :refund WHERE id = :id AND refund_id IS NULL',
                ['refund' => $refundId, 'id' => Row::string($outside, 'id')],
            );

            return self::outcome($this->refundRow($refundId, false), RefundState::PendingApproval);
        });
    }

    /**
     * ER-12: the second approver's approval of a recorded outside refund books it and completes it in the same
     * transaction (credit note, ledger, attempt, invoice, order), so the payout worker never sees it (PT-77).
     *
     * @param array<string, mixed> $attempt
     */
    private function bookRecorded(RefundOutcome $approved, array $attempt, \DateTimeImmutable $now): RefundOutcome
    {
        $at = self::utc($now);
        RefundState::Approved->to(RefundState::Completed);
        $updated = $this->connection->execute(
            "UPDATE refunds SET state = 'completed', completed_at = :at, state_changed_at = :changed WHERE id = :id AND state = 'approved'",
            ['at' => $at, 'changed' => $at, 'id' => $approved->refundId],
        );
        if ($updated !== 1) {
            throw new \RuntimeException('A recorded outside refund did not reach completed.');
        }
        $gateway = $this->repository->fetchAll('SELECT gateway FROM payment_attempts WHERE id = :id', ['id' => Row::string($attempt, 'id')])[0] ?? [];
        $this->ledger->postInCurrentTransaction(Postings::refundPaid(
            bin2hex(random_bytes(16)),
            $approved->refundId,
            $approved->accountId,
            Gateway::from(Row::string($gateway, 'gateway')),
            $approved->amount,
            $now,
        ));
        $this->markAttemptRefunded(Row::string($attempt, 'id'), self::returnable($attempt), $now);
        $this->connection->execute(
            'UPDATE external_refunds SET recorded_at = :at WHERE refund_id = :refund AND recorded_at IS NULL',
            ['at' => $at, 'refund' => $approved->refundId],
        );

        return new RefundOutcome(
            $approved->refundId,
            $approved->accountId,
            RefundState::Completed,
            $approved->needsApproval,
            $approved->amount,
            $approved->destination,
            $approved->reason,
            $approved->requestedBy,
            $approved->creditNoteId,
            $approved->creditNoteNumber,
            $approved->invoiceFullyCredited,
            $approved->orderCancelled,
        );
    }

    /** ER-13: the outside refund this pending refund would record, if it is one. */
    private function claimsOutside(string $refundId): bool
    {
        return $this->repository->fetchAll('SELECT id FROM external_refunds WHERE refund_id = :refund FOR UPDATE', ['refund' => $refundId]) !== [];
    }

    /** A rejected or cancelled recording frees the outside refund to be recorded again (ER-13). */
    private function release(string $refundId): void
    {
        $this->connection->execute('UPDATE external_refunds SET refund_id = NULL WHERE refund_id = :refund AND recorded_at IS NULL', ['refund' => $refundId]);
    }

    public function approve(string $refundId, string $staffId, \DateTimeImmutable $now): RefundOutcome
    {
        $attemptId = $this->attemptOf($refundId);

        /** @var RefundOutcome */
        return $this->transactions->transaction(function () use ($attemptId, $refundId, $staffId, $now): RefundOutcome {
            [$row, $attempt] = $this->lockPending($refundId, $attemptId);
            if (self::nullableString($row, 'requested_by') === $staffId) {
                throw new RefundRefused(RefundRefused::OWN_REFUND);
            }
            if ($attempt === null) {
                // RC-3: a credit return takes nothing out of credit; it may not give back more than the invoice has left.
                $this->checkReturnable($row);

                return $this->settleApproval($row, null, $staffId, $now);
            }
            $this->lockCredit($attempt);
            $currency = $this->refundableCurrency($attempt);
            $recorded = $this->claimsOutside($refundId);
            // TF-10: a dashboard refund may have returned the fee of a top-up too.
            $this->checkRefundable($recorded ? Row::int($attempt, 'paid_minor') : self::returnable($attempt), $this->liveRefunds(Row::string($attempt, 'id'), $refundId), Row::int($row, 'amount_minor'));
            if (!$recorded) {
                // AR-4; an outside refund has already left the gateway, so there is nothing to hold back.
                $this->checkCredit($attempt, Row::int($row, 'amount_minor'), $currency, $refundId);
            }
            $approved = $this->settleApproval($row, $attempt, $staffId, $now);

            return $recorded ? $this->bookRecorded($approved, $attempt, $now) : $approved;
        });
    }

    public function reject(string $refundId, string $staffId, \DateTimeImmutable $now): RefundOutcome
    {
        $attemptId = $this->attemptOf($refundId);

        /** @var RefundOutcome */
        return $this->transactions->transaction(function () use ($attemptId, $refundId, $staffId, $now): RefundOutcome {
            [$row] = $this->lockPending($refundId, $attemptId);
            $this->release($refundId);

            return $this->close($row, RefundState::Rejected, $staffId, $now);
        });
    }

    public function cancel(string $refundId, string $staffId, bool $mayCancelAny, \DateTimeImmutable $now): RefundOutcome
    {
        $attemptId = $this->attemptOf($refundId);

        /** @var RefundOutcome */
        return $this->transactions->transaction(function () use ($attemptId, $refundId, $staffId, $mayCancelAny, $now): RefundOutcome {
            [$row] = $this->lockPending($refundId, $attemptId);
            // AC-2: an automatic refund has no requester, so only an approver may cancel it.
            if (!$mayCancelAny && self::nullableString($row, 'requested_by') !== $staffId) {
                throw new RefundRefused(RefundRefused::NOT_YOURS);
            }
            $this->release($refundId);

            return $this->close($row, RefundState::Cancelled, $staffId, $now);
        });
    }

    public function list(?RefundState $state, int $limit): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT r.id, r.state, r.destination, r.reason, r.note, r.amount_minor, r.currency, r.needs_approval, r.requested_by, r.requested_via, r.requested_at,
                    r.approved_at, r.closed_at, r.failure_reason, r.completed_at,
                    (r.state = \'submitted\' AND r.checks_ended_at IS NOT NULL) AS needs_decision, r.settle_answer, r.settle_by, r.settle_at,
                    sa.full_name AS settle_by_name, sb.full_name AS settled_by_name,
                    a.reference, a.gateway, i.number AS invoice_number, o.id AS order_id, o.number AS order_number, t.number AS topup_number,
                    rq.full_name AS requested_by_name, ap.full_name AS approved_by_name, cl.full_name AS closed_by_name, cn.number AS credit_note_number,
                    EXISTS (SELECT 1 FROM external_refunds x WHERE x.refund_id = r.id) AS outside,
                    EXISTS (SELECT 1 FROM credit_holds h WHERE h.open_account = r.account_id) AS credit_on_hold
             FROM refunds r
             LEFT JOIN payment_attempts a ON a.id = r.attempt_id
             LEFT JOIN credit_topups t ON t.id = a.topup_id
             LEFT JOIN invoices i ON i.id = r.invoice_id
             LEFT JOIN orders o ON o.id = i.order_id
             LEFT JOIN staff_members rq ON rq.id = r.requested_by
             LEFT JOIN staff_members ap ON ap.id = r.approved_by
             LEFT JOIN staff_members cl ON cl.id = r.closed_by
             LEFT JOIN staff_members sa ON sa.id = r.settle_by
             LEFT JOIN staff_members sb ON sb.id = r.settled_by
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
            // RC-1: a credit return has no payment attempt.
            'payment_reference' => self::nullableString($r, 'reference'),
            'gateway' => self::nullableString($r, 'gateway'),
            // TF-10: a refund of a top-up names the top-up; it has no invoice and no order.
            'invoice_number' => self::nullableString($r, 'invoice_number'),
            'order_id' => self::nullableString($r, 'order_id'),
            'order_number' => self::nullableString($r, 'order_number'),
            'topup_number' => self::nullableString($r, 'topup_number'),
            'requested_by' => self::nullableString($r, 'requested_by'),
            'requested_by_name' => self::nullableString($r, 'requested_by_name') ?? self::AUTOMATIC_REQUESTER,
            'automatic' => Row::string($r, 'requested_via') !== 'staff',
            'requested_at' => self::atom(Row::string($r, 'requested_at')),
            'approved_by_name' => self::nullableString($r, 'approved_by_name'),
            'approved_at' => self::nullableAtom($r, 'approved_at'),
            'closed_by_name' => self::nullableString($r, 'closed_by_name'),
            'closed_at' => self::nullableAtom($r, 'closed_at'),
            'credit_note_number' => self::nullableString($r, 'credit_note_number'),
            'failure_reason' => self::nullableString($r, 'failure_reason'),
            'completed_at' => self::nullableAtom($r, 'completed_at'),
            'outside' => Row::int($r, 'outside') === 1,
            'credit_on_hold' => Row::int($r, 'credit_on_hold') === 1,
            // PS-2: no answer after the last check; two members of staff say whether it was paid.
            'needs_decision' => Row::int($r, 'needs_decision') === 1,
            'settle_answer' => self::nullableString($r, 'settle_answer'),
            'settle_by' => self::nullableString($r, 'settle_by'),
            'settle_by_name' => self::nullableString($r, 'settle_by_name'),
            'settle_at' => self::nullableAtom($r, 'settle_at'),
            'settled_by_name' => self::nullableString($r, 'settled_by_name'),
        ], $rows);
    }

    public function dueForCompensation(int $limit): array
    {
        $rows = $this->repository->fetchAll(
            "SELECT o.id FROM orders o
             WHERE o.status IN ('failed', 'partially_fulfilled')
               AND EXISTS (SELECT 1 FROM provisioning_jobs j WHERE j.order_id = o.id AND j.state = 'failed')
               AND NOT EXISTS (SELECT 1 FROM order_compensations c WHERE c.order_id = o.id)
             ORDER BY o.status_changed_at, o.id LIMIT 20",
        );

        return array_slice(array_map(static fn (array $r): string => Row::string($r, 'id'), $rows), 0, max(1, min(20, $limit)));
    }

    /**
     * PV-33 to PV-38, AC-1 to AC-4: one transaction. The paying attempt is
     * locked first, as on every refund path; the order is checked again
     * under that lock and the compensation row is written with the refund.
     */
    public function compensate(string $orderId, string $refundId, \DateTimeImmutable $now): ?Compensation
    {
        // Before the transaction (PT-97): which payment paid the invoice never changes once the order was paid.
        $invoice = $this->repository->fetchAll(
            'SELECT i.id, i.currency, o.account_id FROM invoices i JOIN orders o ON o.id = i.order_id WHERE i.order_id = :order',
            ['order' => $orderId],
        )[0] ?? null;
        if ($invoice === null) {
            return null;
        }
        $accountId = Row::string($invoice, 'account_id');
        $paying = array_values(array_filter(
            $this->repository->fetchAll('SELECT id FROM payment_attempts WHERE invoice_id = :invoice ORDER BY id', ['invoice' => Row::string($invoice, 'id')]),
            fn (array $a): bool => $this->appliedToInvoice(Row::string($a, 'id')),
        ));

        /** @var Compensation|null */
        return $this->transactions->transaction(function () use ($invoice, $accountId, $paying, $orderId, $refundId, $now): ?Compensation {
            $attempt = null;
            if (count($paying) === 1) {
                $attempt = $this->repository->fetchAll(
                    'SELECT id, account_id, invoice_id, state, paid_minor, paid_currency, surcharge_minor FROM payment_attempts WHERE id = :id FOR UPDATE',
                    ['id' => Row::string($paying[0], 'id')],
                )[0] ?? null;
            }

            // Checked again under the lock: still finished, still with a failed line, still not compensated.
            $order = $this->repository->fetchAll('SELECT status FROM orders WHERE id = :id', ['id' => $orderId])[0] ?? null;
            $status = $order === null ? null : OrderStatus::from(Row::string($order, 'status'));
            if (!in_array($status, [OrderStatus::Failed, OrderStatus::PartiallyFulfilled], true)) {
                return null;
            }
            $existing = $this->repository->fetchAll('SELECT outcome, code FROM order_compensations WHERE order_id = :id', ['id' => $orderId])[0] ?? null;
            if ($existing !== null) {
                return new Compensation($orderId, $accountId, CompensationOutcome::from(Row::string($existing, 'outcome')), self::nullableString($existing, 'code'), created: false);
            }
            $lines = $this->repository->fetchAll(
                "SELECT l.total_minor, j.last_code FROM provisioning_jobs j
                 JOIN order_lines l ON l.order_id = j.order_id AND l.line_no = j.line_no
                 WHERE j.order_id = :order AND j.state = 'failed'",
                ['order' => $orderId],
            );
            if ($lines === []) {
                return null;
            }

            // PV-253, RC-1: no gateway payment paid the invoice, but account credit did (AR-1).
            if ($paying === [] && $this->paidFromCredit(Row::string($invoice, 'id'))) {
                return $this->returnCredit($orderId, $accountId, Row::string($invoice, 'id'), $status, $lines, $refundId, $now);
            }
            if ($attempt === null) {
                return $this->compensation($orderId, $accountId, $now, CompensationOutcome::NeedsStaff, $paying === [] ? Compensation::NO_PAYMENT : Compensation::SEVERAL_PAYMENTS);
            }
            $attemptId = Row::string($attempt, 'id');
            $state = PaymentAttemptState::from(Row::string($attempt, 'state'));
            $paid = $attempt['paid_minor'] ?? null;
            $live = $this->liveRefunds($attemptId, null);
            if ($state === PaymentAttemptState::Refunded || ($paid !== null && $live > 0 && RefundPolicy::refundable(Row::int($attempt, 'paid_minor'), $live) === 0)) {
                return $this->compensation($orderId, $accountId, $now, CompensationOutcome::NothingLeft, null);
            }
            if ($live > 0) {
                return $this->compensation($orderId, $accountId, $now, CompensationOutcome::NeedsStaff, Compensation::REFUND_EXISTS);
            }
            try {
                $currency = $this->refundableCurrency($attempt);
            } catch (RefundRefused) {
                return $this->compensation($orderId, $accountId, $now, CompensationOutcome::NeedsStaff, Compensation::NOT_REFUNDABLE);
            }
            if ($currency->value !== Row::string($invoice, 'currency')) {
                return $this->compensation($orderId, $accountId, $now, CompensationOutcome::NeedsStaff, Compensation::CURRENCY_MISMATCH);
            }

            // PV-36: nothing delivered gives everything back, the fee included; otherwise the failed lines with their VAT.
            $paidMinor = Row::int($attempt, 'paid_minor');
            $amount = $status === OrderStatus::Failed
                ? RefundPolicy::refundable($paidMinor, $live)
                : array_sum(array_map(static fn (array $l): int => Row::int($l, 'total_minor'), $lines));
            if ($amount <= 0 || $amount > RefundPolicy::refundable($paidMinor, $live)) {
                return $this->compensation($orderId, $accountId, $now, CompensationOutcome::NeedsStaff, Compensation::NOT_REFUNDABLE);
            }
            // PV-37: a line a member gave up always waits for an approver.
            $gaveUp = array_filter($lines, static fn (array $l): bool => ($l['last_code'] ?? null) === 'staff_gave_up') !== [];
            $needsApproval = $gaveUp || RefundPolicy::needsApproval($currency, $live, $amount);

            $at = self::utc($now);
            $this->connection->execute(
                "INSERT INTO refunds (id, account_id, attempt_id, invoice_id, destination, state, amount_minor, currency, reason, note, needs_approval,
                     requested_by, requested_via, requested_at, state_changed_at)
                 VALUES (:id, :account, :attempt, :invoice, 'gateway', 'pending_approval', :amount, :currency, :reason, NULL, :needs,
                     NULL, 'compensation', :at, :changed)",
                [
                    'id' => $refundId,
                    'account' => Row::string($attempt, 'account_id'),
                    'attempt' => $attemptId,
                    'invoice' => Row::string($attempt, 'invoice_id'),
                    'amount' => $amount,
                    'currency' => $currency->value,
                    'reason' => RefundReason::ProvisioningFailed->value,
                    'needs' => $needsApproval ? 1 : 0,
                    'at' => $at,
                    'changed' => $at,
                ],
            );
            $row = $this->refundRow($refundId, false);
            $refund = $needsApproval ? self::outcome($row, RefundState::PendingApproval) : $this->settleApproval($row, $attempt, null, $now);
            $this->connection->execute(
                "INSERT INTO order_compensations (order_id, outcome, code, refund_id, amount_minor, currency, created_at)
                 VALUES (:order, 'requested', NULL, :refund, :amount, :currency, :at)",
                ['order' => $orderId, 'refund' => $refundId, 'amount' => $amount, 'currency' => $currency->value, 'at' => $at],
            );

            return new Compensation($orderId, $accountId, CompensationOutcome::Requested, null, $refund);
        });
    }

    /**
     * PV-253 to PV-256, RC-1 to RC-4: give back an undelivered invoice that
     * was paid from account credit. The invoice row is locked first and
     * what it has left is worked out again under that lock, in the same
     * transaction as the refund and the compensation row. The refund goes
     * to credit only, with the same approval rule as a gateway refund
     * (PV-37): at or below the PY-23 threshold it completes at once with
     * its credit note; above it, or for a line a member gave up, it waits
     * for an approver.
     *
     * @param list<array<string, mixed>> $lines the failed lines: total_minor, last_code
     */
    private function returnCredit(string $orderId, string $accountId, string $invoiceId, OrderStatus $status, array $lines, string $refundId, \DateTimeImmutable $now): Compensation
    {
        $invoice = $this->repository->fetchAll(
            'SELECT id, account_id, currency, total_minor FROM invoices WHERE id = :id FOR UPDATE',
            ['id' => $invoiceId],
        )[0] ?? throw new \RuntimeException('Compensation without its invoice.');
        // PV-256: checked again under the invoice lock, with a locking read, so a second worker that waited writes nothing.
        $existing = $this->repository->fetchAll('SELECT outcome, code FROM order_compensations WHERE order_id = :id FOR SHARE', ['id' => $orderId])[0] ?? null;
        if ($existing !== null) {
            return new Compensation($orderId, $accountId, CompensationOutcome::from(Row::string($existing, 'outcome')), self::nullableString($existing, 'code'), created: false);
        }
        $currency = Currency::fromCode(Row::string($invoice, 'currency'));
        $total = Row::int($invoice, 'total_minor');
        [$credited, $pending] = $this->returnedSoFar($invoiceId, null);
        if ($credited + $pending >= $total) {
            return $this->compensation($orderId, $accountId, $now, CompensationOutcome::NothingLeft, null);
        }
        // PV-35 applies unchanged: anything already given back means a person decides.
        if ($credited + $pending > 0) {
            return $this->compensation($orderId, $accountId, $now, CompensationOutcome::NeedsStaff, Compensation::REFUND_EXISTS);
        }
        // PV-36: nothing delivered gives the whole invoice back; otherwise the failed lines with their VAT.
        $amount = $status === OrderStatus::Failed
            ? $total
            : array_sum(array_map(static fn (array $l): int => Row::int($l, 'total_minor'), $lines));
        if ($amount <= 0 || $amount > $total) {
            return $this->compensation($orderId, $accountId, $now, CompensationOutcome::NeedsStaff, Compensation::NOT_REFUNDABLE);
        }
        // PV-37, PV-255: a line a member gave up always waits for an approver.
        $gaveUp = array_filter($lines, static fn (array $l): bool => ($l['last_code'] ?? null) === 'staff_gave_up') !== [];
        $needsApproval = $gaveUp || RefundPolicy::needsApproval($currency, 0, $amount);

        $at = self::utc($now);
        $this->connection->execute(
            "INSERT INTO refunds (id, account_id, attempt_id, invoice_id, destination, state, amount_minor, currency, reason, note, needs_approval,
                 requested_by, requested_via, requested_at, state_changed_at)
             VALUES (:id, :account, NULL, :invoice, 'credit', 'pending_approval', :amount, :currency, :reason, NULL, :needs,
                 NULL, 'compensation', :at, :changed)",
            [
                'id' => $refundId,
                'account' => Row::string($invoice, 'account_id'),
                'invoice' => $invoiceId,
                'amount' => $amount,
                'currency' => $currency->value,
                'reason' => RefundReason::ProvisioningFailed->value,
                'needs' => $needsApproval ? 1 : 0,
                'at' => $at,
                'changed' => $at,
            ],
        );
        $row = $this->refundRow($refundId, false);
        $refund = $needsApproval ? self::outcome($row, RefundState::PendingApproval) : $this->settleApproval($row, null, null, $now);
        $this->connection->execute(
            "INSERT INTO order_compensations (order_id, outcome, code, refund_id, amount_minor, currency, created_at)
             VALUES (:order, 'requested', NULL, :refund, :amount, :currency, :at)",
            ['order' => $orderId, 'refund' => $refundId, 'amount' => $amount, 'currency' => $currency->value, 'at' => $at],
        );

        return new Compensation($orderId, $accountId, CompensationOutcome::Requested, null, $refund);
    }

    /**
     * RC-6: part of a paid invoice goes to account credit because the hosting
     * it paid for moved to a smaller plan. The same locks, limits, approval
     * rule and credit note as any refund to credit.
     */
    public function creditPlanChange(string $refundId, string $invoiceId, int $amountMinor, \DateTimeImmutable $now): RefundOutcome
    {
        // Before the transaction (PT-97): the payment that paid an invoice never changes.
        $paidBy = $this->repository->fetchAll(
            "SELECT a.id FROM payment_attempts a
             WHERE a.invoice_id = :invoice AND EXISTS (SELECT 1 FROM journal_entries j WHERE j.source_key = CONCAT('payment:', a.id))",
            ['invoice' => $invoiceId],
        )[0]['id'] ?? null;

        /** @var RefundOutcome */
        return $this->transactions->transaction(function () use ($paidBy, $refundId, $invoiceId, $amountMinor, $now): RefundOutcome {
            $attempt = !is_string($paidBy) ? null : $this->repository->fetchAll(
                'SELECT id, account_id, invoice_id, state, paid_minor, paid_currency, surcharge_minor FROM payment_attempts WHERE id = :id FOR UPDATE',
                ['id' => $paidBy],
            )[0] ?? null;
            $invoice = $this->repository->fetchAll('SELECT account_id, currency, total_minor FROM invoices WHERE id = :id FOR UPDATE', ['id' => $invoiceId])[0] ?? throw new RefundRefused(RefundRefused::NOT_FOUND);
            if ($this->repository->fetchAll('SELECT id FROM refunds WHERE id = :id FOR SHARE', ['id' => $refundId]) !== []) {
                $row = $this->refundRow($refundId, false);

                return self::outcome($row, RefundState::from(Row::string($row, 'state')));
            }
            $currency = Currency::fromCode(Row::string($invoice, 'currency'));
            if ($attempt !== null) {
                if ($this->refundableCurrency($attempt) !== $currency) {
                    throw new RefundRefused(RefundRefused::NOT_REFUNDABLE);
                }
                $before = $this->liveRefunds(Row::string($attempt, 'id'), null);
                $this->checkRefundable(Row::int($attempt, 'paid_minor'), $before, $amountMinor);
            } elseif ($this->paidFromCredit($invoiceId)) {
                $before = array_sum($this->returnedSoFar($invoiceId, null));
                $this->checkRefundable(Row::int($invoice, 'total_minor'), $before, $amountMinor);
            } else {
                throw new RefundRefused(RefundRefused::NOT_REFUNDABLE);
            }
            $needsApproval = RefundPolicy::needsApproval($currency, $before, $amountMinor);
            $at = self::utc($now);
            $this->connection->execute(
                "INSERT INTO refunds (id, account_id, attempt_id, invoice_id, destination, state, amount_minor, currency, reason, note, needs_approval,
                     requested_by, requested_via, requested_at, state_changed_at)
                 VALUES (:id, :account, :attempt, :invoice, 'credit', 'pending_approval', :amount, :currency, :reason, NULL, :needs, NULL, 'plan_change', :at, :changed)",
                [
                    'id' => $refundId, 'account' => Row::string($invoice, 'account_id'), 'attempt' => $attempt === null ? null : Row::string($attempt, 'id'), 'invoice' => $invoiceId,
                    'amount' => $amountMinor, 'currency' => $currency->value, 'reason' => RefundReason::PlanChange->value, 'needs' => $needsApproval ? 1 : 0, 'at' => $at, 'changed' => $at,
                ],
            );
            $row = $this->refundRow($refundId, false);

            return $needsApproval ? self::outcome($row, RefundState::PendingApproval) : $this->settleApproval($row, $attempt, null, $now);
        });
    }

    /** AR-1: the invoice was paid from account credit (its one `credit_applied` entry). */
    private function paidFromCredit(string $invoiceId): bool
    {
        return $this->repository->fetchAll(
            'SELECT 1 AS found FROM journal_entries WHERE source_key = :key',
            ['key' => EntryKind::CreditApplied->value . ':' . $invoiceId],
        ) !== [];
    }

    /**
     * RC-3: what an invoice paid from credit has already had back: the
     * credit notes issued on it, and credit returns still waiting for an
     * approver, leaving out the one being decided. Locking reads, so they
     * see what another writer committed while this one waited for the
     * invoice lock.
     *
     * @return array{0: int, 1: int}
     */
    private function returnedSoFar(string $invoiceId, ?string $exceptRefundId): array
    {
        $credited = Row::int($this->repository->fetchAll(
            'SELECT COALESCE(SUM(total_minor), 0) AS total FROM credit_notes WHERE invoice_id = :invoice FOR SHARE',
            ['invoice' => $invoiceId],
        )[0] ?? [], 'total');
        $pending = Row::int($this->repository->fetchAll(
            "SELECT COALESCE(SUM(amount_minor), 0) AS total FROM refunds
             WHERE invoice_id = :invoice AND attempt_id IS NULL AND state = 'pending_approval' AND id <> :except FOR SHARE",
            ['invoice' => $invoiceId, 'except' => $exceptRefundId ?? ''],
        )[0] ?? [], 'total');

        return [$credited, $pending];
    }

    /**
     * RC-3 at approval: the invoice is locked (after the refund, the credit
     * return's lock order) and the amount must still fit what it has left.
     *
     * @param array<string, mixed> $row the credit return, locked and pending
     */
    private function checkReturnable(array $row): void
    {
        $invoice = $this->repository->fetchAll(
            'SELECT total_minor, currency FROM invoices WHERE id = :id FOR UPDATE',
            ['id' => Row::string($row, 'invoice_id')],
        )[0] ?? throw new RefundRefused(RefundRefused::NOT_FOUND);
        if (Row::string($invoice, 'currency') !== Row::string($row, 'currency')) {
            throw new RefundRefused(RefundRefused::NOT_REFUNDABLE);
        }
        [$credited, $pending] = $this->returnedSoFar(Row::string($row, 'invoice_id'), Row::string($row, 'id'));
        $left = Row::int($invoice, 'total_minor') - $credited - $pending;
        if ($left <= 0) {
            throw new RefundRefused(RefundRefused::NOT_REFUNDABLE);
        }
        if (Row::int($row, 'amount_minor') > $left) {
            throw new RefundRefused(RefundRefused::EXCEEDS_REFUNDABLE);
        }
    }

    private function compensation(string $orderId, string $accountId, \DateTimeImmutable $now, CompensationOutcome $outcome, ?string $code): Compensation
    {
        $this->connection->execute(
            'INSERT INTO order_compensations (order_id, outcome, code, created_at) VALUES (:order, :outcome, :code, :at)',
            ['order' => $orderId, 'outcome' => $outcome->value, 'code' => $code, 'at' => self::utc($now)],
        );

        return new Compensation($orderId, $accountId, $outcome, $code);
    }

    public function noticeDetails(string $refundId): ?array
    {
        $row = $this->repository->fetchAll(
            "SELECT COALESCE(i.number, t.number) AS invoice_number, o.number AS order_number, idn.email, idn.full_name FROM refunds r
             LEFT JOIN invoices i ON i.id = r.invoice_id
             LEFT JOIN orders o ON o.id = i.order_id
             LEFT JOIN payment_attempts a ON a.id = r.attempt_id
             LEFT JOIN credit_topups t ON t.id = a.topup_id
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
            'order_number' => self::nullableString($row, 'order_number'),
            'owner_email' => is_string($email) && $email !== '' ? $email : null,
            'owner_name' => is_string($name) ? $name : '',
        ];
    }

    public function retry(string $refundId, \DateTimeImmutable $now): RefundOutcome
    {
        $attemptId = $this->attemptOf($refundId);

        /** @var RefundOutcome */
        return $this->transactions->transaction(function () use ($attemptId, $refundId, $now): RefundOutcome {
            [$row, $attempt] = $this->lockWithAttempt($refundId, $attemptId);
            if (Row::string($row, 'state') !== RefundState::Failed->value || Row::string($row, 'destination') !== RefundDestination::Gateway->value) {
                throw new RefundRefused(RefundRefused::NOT_RETRYABLE);
            }
            if (Row::int($row, 'payout_tries') >= self::MAX_PAYOUT_TRIES) {
                throw new RefundRefused(RefundRefused::TRIES_EXHAUSTED);
            }
            // AR-4: a failed payout left its money as credit (R-10), which may since have been spent.
            $this->spendableCredit($attempt, Row::int($row, 'amount_minor'), Currency::fromCode(Row::string($row, 'currency')), $refundId);
            RefundState::Failed->to(RefundState::Approved);
            $at = self::utc($now);
            $updated = $this->connection->execute(
                "UPDATE refunds SET state = 'approved', failure_reason = NULL, gateway_refund_id = NULL, next_check_at = NULL, state_changed_at = :at
                 WHERE id = :id AND state = 'failed' AND destination = 'gateway' AND payout_tries < 3",
                ['at' => $at, 'id' => $refundId],
            );
            if ($updated !== 1) {
                throw new RefundRefused(RefundRefused::NOT_RETRYABLE);
            }

            return self::outcome($row, RefundState::Approved);
        });
    }

    public function dueForSubmission(int $limit): array
    {
        $rows = $this->repository->fetchAll(
            "SELECT r.id FROM refunds r WHERE r.state = 'approved' AND r.destination = 'gateway'
               AND NOT EXISTS (SELECT 1 FROM external_refunds x WHERE x.refund_id = r.id)
               AND NOT EXISTS (SELECT 1 FROM credit_holds h WHERE h.open_account = r.account_id)
             ORDER BY r.state_changed_at, r.id LIMIT 50",
        );

        return array_slice(array_map(static fn (array $r): string => Row::string($r, 'id'), $rows), 0, max(1, min(self::DUE_BATCH, $limit)));
    }

    public function claim(string $refundId, \DateTimeImmutable $now, \DateTimeImmutable $firstCheckAt): ?RefundPayout
    {
        $attemptId = $this->attemptOf($refundId);

        /** @var RefundPayout|null */
        return $this->transactions->transaction(function () use ($attemptId, $refundId, $now, $firstCheckAt): ?RefundPayout {
            try {
                [$row, $attempt] = $this->lockWithAttempt($refundId, $attemptId);
            } catch (RefundRefused) {
                return null;
            }
            if (Row::string($row, 'state') !== RefundState::Approved->value || Row::string($row, 'destination') !== RefundDestination::Gateway->value) {
                return null;
            }
            // TF-11: nothing leaves an account whose credit is on hold; the refund stays approved and goes out once it is lifted.
            $credit = new CreditAvailability($this->repository);
            $credit->lock(Row::string($row, 'account_id'));
            if ($credit->onHold(Row::string($row, 'account_id'))) {
                return null;
            }
            $transactionId = $attempt['gateway_transaction_id'] ?? null;
            $at = self::utc($now);
            if (!is_string($transactionId) || $transactionId === '') {
                // Cannot happen for a verified payment (PY-8 stores it); never guess another transaction.
                $this->connection->execute(
                    "UPDATE refunds SET state = 'failed', failure_reason = 'no_transaction', state_changed_at = :at WHERE id = :id AND state = 'approved'",
                    ['at' => $at, 'id' => $refundId],
                );

                return null;
            }
            RefundState::Approved->to(RefundState::Submitted);
            // PY-27: committed before the gateway is called; the one call follows.
            $updated = $this->connection->execute(
                "UPDATE refunds SET state = 'submitted', submitted_at = :at, checks = 0, next_check_at = :first, checks_ended_at = NULL,
                     settle_answer = NULL, settle_by = NULL, settle_at = NULL, settled_by = NULL, payout_tries = payout_tries + 1,
                     gateway_refund_id = NULL, failure_reason = NULL, state_changed_at = :changed
                 WHERE id = :id AND state = 'approved' AND destination = 'gateway' AND payout_tries < 3",
                ['at' => $at, 'first' => self::utc($firstCheckAt), 'changed' => $at, 'id' => $refundId],
            );
            if ($updated !== 1) {
                return null;
            }

            return self::payout($row, $attempt, null, 0, $now);
        });
    }

    public function recordGatewayId(string $refundId, string $gatewayRefundId): void
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $gatewayRefundId) !== 1) {
            throw new \InvalidArgumentException('Gateway refund IDs are numeric.');
        }
        $this->connection->execute(
            "UPDATE refunds SET gateway_refund_id = :gid WHERE id = :id AND state = 'submitted' AND gateway_refund_id IS NULL",
            ['gid' => $gatewayRefundId, 'id' => $refundId],
        );
    }

    public function dueForCheck(\DateTimeImmutable $now, int $limit): array
    {
        $rows = $this->repository->fetchAll(
            "SELECT r.id, r.account_id, r.attempt_id, r.amount_minor, r.currency, r.gateway_refund_id, r.checks, r.submitted_at,
                    a.gateway, a.reference, a.gateway_transaction_id
             FROM refunds r JOIN payment_attempts a ON a.id = r.attempt_id
             WHERE r.state = 'submitted' AND r.next_check_at <= :now
             ORDER BY r.next_check_at, r.id LIMIT 50",
            ['now' => self::utc($now)],
        );
        $payouts = [];
        foreach (array_slice($rows, 0, max(1, min(self::DUE_BATCH, $limit))) as $r) {
            $payouts[] = self::payout($r, $r, self::nullableString($r, 'gateway_refund_id'), Row::int($r, 'checks'), new \DateTimeImmutable(Row::string($r, 'submitted_at'), new \DateTimeZone('UTC')));
        }

        return $payouts;
    }

    public function reschedule(string $refundId, int $checksDone, \DateTimeImmutable $nextCheckAt): ?RefundOutcome
    {
        $updated = $this->connection->execute(
            "UPDATE refunds SET checks = :checks, next_check_at = :next WHERE id = :id AND state = 'submitted' AND checks = :before",
            ['checks' => $checksDone, 'next' => self::utc($nextCheckAt), 'id' => $refundId, 'before' => $checksDone - 1],
        );

        return $updated === 1 ? self::outcome($this->refundRow($refundId, false), RefundState::Submitted) : null;
    }

    public function endChecks(string $refundId, \DateTimeImmutable $now): ?RefundOutcome
    {
        $first = $this->connection->execute(
            "UPDATE refunds SET checks = 30, next_check_at = NULL, checks_ended_at = :at WHERE id = :id AND state = 'submitted' AND checks_ended_at IS NULL",
            ['at' => self::utc($now), 'id' => $refundId],
        );
        if ($first === 1) {
            return self::outcome($this->refundRow($refundId, false), RefundState::Submitted);
        }
        // A webhook brought one more check after the last: still no answer, so it waits for staff again.
        $this->connection->execute("UPDATE refunds SET next_check_at = NULL WHERE id = :id AND state = 'submitted' AND checks_ended_at IS NOT NULL", ['id' => $refundId]);

        return null;
    }

    public function complete(string $refundId, \DateTimeImmutable $now): ?RefundOutcome
    {
        $attemptId = $this->attemptOf($refundId);

        /** @var RefundOutcome|null */
        return $this->transactions->transaction(function () use ($attemptId, $refundId, $now): ?RefundOutcome {
            try {
                [$row, $attempt] = $this->lockWithAttempt($refundId, $attemptId);
            } catch (RefundRefused) {
                return null;
            }
            if (Row::string($row, 'state') !== RefundState::Submitted->value) {
                return null;
            }

            return $this->markCompleted($row, $attempt, $now);
        });
    }

    /**
     * PY-29: books a submitted refund as paid, inside the caller's transaction with both rows locked.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $attempt
     */
    private function markCompleted(array $row, array $attempt, \DateTimeImmutable $now): ?RefundOutcome
    {
        RefundState::Submitted->to(RefundState::Completed);
        $at = self::utc($now);
        $updated = $this->connection->execute(
            "UPDATE refunds SET state = 'completed', completed_at = :at, next_check_at = NULL, state_changed_at = :changed WHERE id = :id AND state = 'submitted'",
            ['at' => $at, 'changed' => $at, 'id' => Row::string($row, 'id')],
        );
        if ($updated !== 1) {
            return null;
        }
        $amount = new Money(Row::int($row, 'amount_minor'), Currency::fromCode(Row::string($row, 'currency')));
        // PY-25/PT-51: DR the customer's credit / CR the gateway's clearing account, once (unique source key).
        $this->ledger->postInCurrentTransaction(Postings::refundPaid(
            bin2hex(random_bytes(16)),
            Row::string($row, 'id'),
            Row::string($row, 'account_id'),
            Gateway::from(Row::string($attempt, 'gateway')),
            $amount,
            $now,
        ));
        $this->markAttemptRefunded(Row::string($attempt, 'id'), self::returnable($attempt), $now);

        return self::outcome($row, RefundState::Completed, amount: $amount);
    }

    public function fail(string $refundId, string $reason, \DateTimeImmutable $now): ?RefundOutcome
    {
        if (preg_match('/^[a-z_]{1,32}$/D', $reason) !== 1) {
            throw new \InvalidArgumentException('Failure reasons are short codes.');
        }

        $attemptId = $this->attemptOf($refundId);

        /** @var RefundOutcome|null */
        return $this->transactions->transaction(function () use ($attemptId, $refundId, $reason, $now): ?RefundOutcome {
            try {
                [$row] = $this->lockWithAttempt($refundId, $attemptId);
            } catch (RefundRefused) {
                return null;
            }
            $state = RefundState::from(Row::string($row, 'state'));
            if (!in_array($state, [RefundState::Approved, RefundState::Submitted], true)) {
                return null;
            }

            return $this->markFailed($row, $reason, $now);
        });
    }

    /**
     * Inside the caller's transaction, with the refund row locked; nothing is posted.
     *
     * @param array<string, mixed> $row
     */
    private function markFailed(array $row, string $reason, \DateTimeImmutable $now): ?RefundOutcome
    {
        RefundState::from(Row::string($row, 'state'))->to(RefundState::Failed);
        $at = self::utc($now);
        $updated = $this->connection->execute(
            "UPDATE refunds SET state = 'failed', failure_reason = :reason, next_check_at = NULL, state_changed_at = :at
             WHERE id = :id AND state IN ('approved', 'submitted')",
            ['reason' => $reason, 'at' => $at, 'id' => Row::string($row, 'id')],
        );

        return $updated === 1 ? self::outcome($row, RefundState::Failed) : null;
    }

    public function settle(string $refundId, bool $paid, string $staffId, \DateTimeImmutable $now): RefundOutcome
    {
        $attemptId = $this->attemptOf($refundId);

        /** @var RefundOutcome */
        return $this->transactions->transaction(function () use ($attemptId, $refundId, $paid, $staffId, $now): RefundOutcome {
            [$row, $attempt] = $this->lockWithAttempt($refundId, $attemptId);
            if (Row::string($row, 'state') !== RefundState::Submitted->value || self::nullableString($row, 'checks_ended_at') === null) {
                throw new RefundRefused(RefundRefused::NOT_SETTLEABLE);
            }
            $answer = $paid ? 'paid' : 'not_paid';
            $sameAnswer = self::nullableString($row, 'settle_answer') === $answer;
            if ($sameAnswer && self::nullableString($row, 'settle_by') === $staffId) {
                throw new RefundRefused(RefundRefused::OWN_ANSWER);
            }
            if (!$sameAnswer) {
                $this->connection->execute(
                    "UPDATE refunds SET settle_answer = :answer, settle_by = :by, settle_at = :at WHERE id = :id AND state = 'submitted' AND checks_ended_at IS NOT NULL",
                    ['answer' => $answer, 'by' => $staffId, 'at' => self::utc($now), 'id' => $refundId],
                );

                return self::outcome($row, RefundState::Submitted);
            }
            $this->connection->execute("UPDATE refunds SET settled_by = :by WHERE id = :id AND state = 'submitted'", ['by' => $staffId, 'id' => $refundId]);

            return ($paid ? $this->markCompleted($row, $attempt, $now) : $this->markFailed($row, 'staff_not_paid', $now))
                ?? throw new RefundRefused(RefundRefused::NOT_SETTLEABLE);
        });
    }

    /** The payment a refund belongs to, looked up before the transaction (PT-97); it never changes. Null for a credit return or an unknown refund. */
    private function attemptOf(string $refundId): ?string
    {
        $attemptId = $this->repository->fetchAll('SELECT attempt_id FROM refunds WHERE id = :id', ['id' => $refundId])[0]['attempt_id'] ?? null;

        return is_string($attemptId) ? $attemptId : null;
    }

    /**
     * AR-3, PT-97: the account's credit lock, taken before anything about the payment's money is read.
     *
     * @param array<string, mixed> $attempt the payment attempt, locked
     */
    private function lockCredit(array $attempt): void
    {
        (new CreditAvailability($this->repository))->lock(Row::string($attempt, 'account_id'));
    }

    /**
     * Locks the refund's payment attempt, then the refund (the one lock
     * order), and returns both.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function lockWithAttempt(string $refundId, ?string $attemptId): array
    {
        if ($attemptId === null) {
            throw new RefundRefused(RefundRefused::NOT_FOUND);
        }
        $attempt = $this->repository->fetchAll(
            'SELECT id, account_id, topup_id, gateway, reference, gateway_transaction_id, paid_minor, surcharge_minor FROM payment_attempts WHERE id = :id FOR UPDATE',
            ['id' => $attemptId],
        )[0] ?? throw new RefundRefused(RefundRefused::NOT_FOUND);
        $row = $this->repository->fetchAll(
            'SELECT id, account_id, attempt_id, invoice_id, destination, state, amount_minor, currency, reason, needs_approval, requested_by, payout_tries,
                    checks_ended_at, settle_answer, settle_by
             FROM refunds WHERE id = :id FOR UPDATE',
            ['id' => $refundId],
        )[0] ?? throw new RefundRefused(RefundRefused::NOT_FOUND);

        return [$row, $attempt];
    }

    /**
     * @param array<string, mixed> $refund id, account_id, attempt_id, amount_minor, currency
     * @param array<string, mixed> $attempt gateway, reference, gateway_transaction_id
     */
    private static function payout(array $refund, array $attempt, ?string $gatewayRefundId, int $checks, \DateTimeImmutable $submittedAt): RefundPayout
    {
        return new RefundPayout(
            Row::string($refund, 'id'),
            Row::string($refund, 'account_id'),
            Row::string($refund, 'attempt_id'),
            Gateway::from(Row::string($attempt, 'gateway')),
            PaymentReference::fromString(Row::string($attempt, 'reference')),
            Row::string($attempt, 'gateway_transaction_id'),
            new Money(Row::int($refund, 'amount_minor'), Currency::fromCode(Row::string($refund, 'currency'))),
            $gatewayRefundId,
            $checks,
            $submittedAt,
        );
    }

    /**
     * Locks the refund's payment attempt, then the refund, and returns both
     * while the refund is still waiting for a decision. A credit return
     * (RC-1) has no attempt: only the refund is locked and the attempt is null.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}
     */
    private function lockPending(string $refundId, ?string $attemptId): array
    {
        if ($attemptId === null) {
            $row = $this->refundRow($refundId, true);
            if ($row['attempt_id'] !== null || Row::string($row, 'destination') !== RefundDestination::Credit->value) {
                throw new RefundRefused(RefundRefused::NOT_FOUND);
            }
            if (Row::string($row, 'state') !== RefundState::PendingApproval->value) {
                throw new RefundRefused(RefundRefused::NOT_PENDING);
            }

            return [$row, null];
        }
        $attempt = $this->repository->fetchAll(
            'SELECT id, account_id, invoice_id, topup_id, state, paid_minor, paid_currency, surcharge_minor FROM payment_attempts WHERE id = :id FOR UPDATE',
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

    /**
     * The most of a payment that can go back: all of it, except that a
     * top-up's processing fee never became credit (TF-7, TF-10).
     *
     * @param array<string, mixed> $attempt paid_minor, surcharge_minor and, where it may be a top-up, topup_id
     */
    private static function returnable(array $attempt): int
    {
        return Row::int($attempt, 'paid_minor') - (($attempt['topup_id'] ?? null) === null ? 0 : Row::int($attempt, 'surcharge_minor'));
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

    /** The total of the attempt's refunds that still count (PY-22, ER-5), leaving out one refund when it is the one being decided. */
    private function liveRefunds(string $attemptId, ?string $except): int
    {
        $rows = $this->repository->fetchAll(
            "SELECT COALESCE(SUM(amount_minor), 0) AS total FROM refunds
             WHERE attempt_id = :attempt AND state IN ('pending_approval', 'approved', 'submitted', 'completed', 'failed') AND id <> :except",
            // Refund ids are never empty, so '' leaves out nothing.
            ['attempt' => $attemptId, 'except' => $except ?? ''],
        );

        // Payments §13 (ER-5): a refund made outside PaxofiCloud that has not failed counts too, so it cannot be refunded twice.
        $outside = $this->repository->fetchAll(
            "SELECT COALESCE(SUM(amount_minor), 0) AS total FROM external_refunds WHERE attempt_id = :attempt AND status <> 'failed' AND refund_id IS NULL",
            ['attempt' => $attemptId],
        );

        return Row::int($rows[0] ?? ['total' => 0], 'total') + Row::int($outside[0] ?? ['total' => 0], 'total');
    }

    /**
     * Payments AR-4: a gateway refund of a payment that went to credit
     * (PY-12) pays out of that credit, so it may not take more than the
     * available credit. Refunds of applied payments bring their own credit
     * with the credit note and are unchanged.
     *
     * @param array<string, mixed> $attempt the payment attempt, locked
     */
    private function checkCredit(array $attempt, int $amountMinor, Currency $currency, ?string $exceptRefundId): void
    {
        if (!$this->appliedToInvoice(Row::string($attempt, 'id'))) {
            $this->spendableCredit($attempt, $amountMinor, $currency, $exceptRefundId);
        }
    }

    /**
     * AR-3: the account row is locked after the attempt (the one lock order),
     * then available credit is worked out again under it (AR-2).
     *
     * @param array<string, mixed> $attempt the payment attempt, locked
     */
    private function spendableCredit(array $attempt, int $amountMinor, Currency $currency, ?string $exceptRefundId): void
    {
        $account = Row::string($attempt, 'account_id');
        $credit = new CreditAvailability($this->repository);
        // Taken already where anything was read before this (PT-97); a retry comes straight here.
        $credit->lock($account);
        if ($credit->onHold($account)) {
            throw new RefundRefused(RefundRefused::CREDIT_ON_HOLD);
        }
        if ($amountMinor > $credit->available($account, $currency, $exceptRefundId)) {
            throw new RefundRefused(RefundRefused::EXCEEDS_CREDIT);
        }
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
     * A credit return (RC-1) has no attempt: its invoice was paid from
     * credit (AR-1), so it always gets a credit note, with no surcharge.
     *
     * @param array<string, mixed> $row the refund, locked
     * @param array<string, mixed>|null $attempt the payment attempt, locked; null for a credit return
     */
    private function settleApproval(array $row, ?array $attempt, ?string $approvedBy, \DateTimeImmutable $now): RefundOutcome
    {
        $refundId = Row::string($row, 'id');
        $attemptId = $attempt === null ? null : Row::string($attempt, 'id');
        $account = Row::string($row, 'account_id');
        $amount = Row::int($row, 'amount_minor');
        $currency = Currency::fromCode(Row::string($row, 'currency'));
        $destination = RefundDestination::from(Row::string($row, 'destination'));
        if ($attemptId === null && $destination !== RefundDestination::Credit) {
            // RC-2: the table CHECK says the same; nothing without an attempt is ever paid out.
            throw new \RuntimeException('A refund without a payment attempt goes to credit only.');
        }

        $creditNoteId = null;
        $creditNoteNumber = null;
        $fullyCredited = false;
        $orderCancelled = false;
        if ($attemptId === null || $this->appliedToInvoice($attemptId)) {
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
                $attempt === null ? 0 : Row::int($attempt, 'surcharge_minor'),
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
                // PT-46: nothing is provisioned for an order whose money was given back, and a held order is rejected this way
                // (provisioning PV-63); once fulfilment has started the order stays as it is.
                OrderStatus::Paid->to(OrderStatus::Cancelled);
                OrderStatus::FraudReview->to(OrderStatus::Cancelled);
                $orderCancelled = $this->connection->execute(
                    'UPDATE orders SET status = :status, status_changed_at = :at WHERE id = :id AND status IN (:paid, :held)',
                    ['status' => OrderStatus::Cancelled->value, 'at' => self::utc($now), 'id' => Row::string($invoice, 'order_id'), 'paid' => OrderStatus::Paid->value, 'held' => OrderStatus::FraudReview->value],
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
        if ($state === RefundState::Completed && $attempt !== null && $attemptId !== null) {
            $this->markAttemptRefunded($attemptId, self::returnable($attempt), $now);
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
            self::nullableString($row, 'requested_by'),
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
