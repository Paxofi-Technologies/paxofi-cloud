<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Orders;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Infrastructure\Hosting\InvoiceDeadline;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\AdminOrderSearch;
use PaxofiCloud\Application\Orders\AdminOrderQuery;
use PaxofiCloud\Domain\Payments\RefundPolicy;
use PaxofiCloud\Infrastructure\Persistence\Row;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningTimeline;
use PaxofiCloud\Infrastructure\Provisioning\MysqlRegistrationStore;

/**
 * The staff orders screen on MySQL (payments threat model PY-21, PT-34,
 * PT-36). Every column is named; every value is bound.
 */
final readonly class MysqlAdminOrderSearch implements AdminOrderSearch
{
    public function __construct(private Repository $repository)
    {
    }

    /**
     * One fixed statement (SEC-011): each optional filter is switched off by
     * a bound flag, so the SQL text never depends on input.
     */
    private const string LIST = "SELECT o.id, o.number, o.status, o.currency, o.total_minor, o.placed_at, o.flagged_for_review, o.account_id,
                i.number AS invoice_number, i.status AS invoice_status,
                (SELECT COUNT(*) FROM payment_attempts pa WHERE pa.invoice_id = i.id) AS attempts,
                (SELECT pa.state FROM payment_attempts pa WHERE pa.invoice_id = i.id ORDER BY pa.created_at DESC, pa.id DESC LIMIT 1) AS last_attempt_state,
                EXISTS (SELECT 1 FROM external_refunds x WHERE x.invoice_id = i.id AND x.status <> 'failed' AND x.recorded_at IS NULL) AS outside_refund,
                EXISTS (SELECT 1 FROM provisioning_jobs pj WHERE pj.order_id = o.id AND pj.state = 'needs_staff') AS needs_staff,
                EXISTS (SELECT 1 FROM refunds r WHERE r.invoice_id = i.id AND r.state = 'failed') AS refund_failed,
                EXISTS (SELECT 1 FROM refunds r WHERE r.invoice_id = i.id AND r.state = 'submitted' AND r.checks_ended_at IS NOT NULL) AS refund_undecided
         FROM orders o LEFT JOIN invoices i ON i.order_id = o.id
         WHERE (:any_status = 1 OR o.status = :status)
           AND (:any_attention = 1 OR o.flagged_for_review = 1
                OR EXISTS (SELECT 1 FROM payment_attempts pa WHERE pa.invoice_id = i.id AND pa.state = 'amount_mismatch')
                OR EXISTS (SELECT 1 FROM external_refunds x WHERE x.invoice_id = i.id AND x.recorded_at IS NULL)
                OR EXISTS (SELECT 1 FROM provisioning_jobs pj WHERE pj.order_id = o.id AND pj.state = 'needs_staff')
                OR EXISTS (SELECT 1 FROM refunds r WHERE r.invoice_id = i.id AND (r.state = 'failed' OR (r.state = 'submitted' AND r.checks_ended_at IS NOT NULL))))
           AND (:search_kind = ''
                OR (:k_order = 'order_number' AND o.number = :q_order)
                OR (:k_invoice = 'invoice_number' AND i.number = :q_invoice)
                OR (:k_reference = 'payment_reference' AND i.id IN (SELECT pa.invoice_id FROM payment_attempts pa WHERE pa.reference = :q_reference))
                OR (:k_id = 'id' AND (o.id = :q_id OR o.account_id = :q_account))
                OR (:k_email = 'email' AND o.account_id IN (
                    SELECT m.account_id FROM account_members m JOIN identities idn ON idn.id = m.identity_id WHERE idn.email_lookup = :q_email)))
           AND (:from_start = 1 OR o.placed_at < :before_at OR (o.placed_at = :before_at2 AND o.id < :before_id))
         ORDER BY o.placed_at DESC, o.id DESC
         LIMIT " . (AdminOrderQuery::PAGE_SIZE + 1);

    public function search(AdminOrderQuery $query, int $limit): array
    {
        $kind = $query->searchKind ?? '';
        $term = $query->searchValue ?? '';
        $rows = array_slice($this->repository->fetchAll(self::LIST, [
            'any_status' => $query->status === null ? 1 : 0,
            'status' => $query->status->value ?? '',
            'any_attention' => $query->attention ? 0 : 1,
            'search_kind' => $kind,
            'k_order' => $kind,
            'q_order' => $term,
            'k_invoice' => $kind,
            'q_invoice' => $term,
            'k_reference' => $kind,
            'q_reference' => $term,
            'k_id' => $kind,
            'q_id' => $term,
            'q_account' => $term,
            'k_email' => $kind,
            'q_email' => $term,
            'from_start' => $query->beforePlacedAt === null ? 1 : 0,
            'before_at' => $query->beforePlacedAt ?? '1970-01-01 00:00:00.000000',
            'before_at2' => $query->beforePlacedAt ?? '1970-01-01 00:00:00.000000',
            'before_id' => $query->beforeId ?? '',
        ]), 0, max(1, $limit));

        $owners = $this->owners(array_values(array_unique(array_map(static fn (array $r): string => Row::string($r, 'account_id'), $rows))));

        return array_map(static function (array $r) use ($owners): array {
            $account = Row::string($r, 'account_id');
            $placedAt = Row::string($r, 'placed_at');

            return [
                'id' => Row::string($r, 'id'),
                'number' => Row::string($r, 'number'),
                'status' => Row::string($r, 'status'),
                'currency' => Row::string($r, 'currency'),
                'total_minor' => Row::int($r, 'total_minor'),
                'placed_at' => self::time($placedAt),
                'flagged_for_review' => Row::int($r, 'flagged_for_review') === 1,
                'account_id' => $account,
                'invoice_number' => self::nullableString($r, 'invoice_number'),
                'invoice_status' => self::nullableString($r, 'invoice_status'),
                'attempts' => Row::int($r, 'attempts'),
                'last_attempt_state' => self::nullableString($r, 'last_attempt_state'),
                'outside_refund' => Row::int($r, 'outside_refund') === 1,
                'needs_staff' => Row::int($r, 'needs_staff') === 1,
                // A payout that failed: the invoice may say refunded (credit note) while no money went back.
                'refund_failed' => Row::int($r, 'refund_failed') === 1,
                'refund_undecided' => Row::int($r, 'refund_undecided') === 1,
                'owner_name' => $owners[$account]['name'] ?? null,
                'owner_email' => $owners[$account]['email'] ?? null,
                'cursor' => AdminOrderQuery::cursor(self::micro($placedAt), Row::string($r, 'id')),
            ];
        }, $rows);
    }

    public function detail(string $orderId): ?array
    {
        $order = $this->repository->fetchAll(
            'SELECT id, number, account_id, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                    billing_country, visitor_country, flagged_for_review, placed_at, ' . InvoiceDeadline::ORDER . ' AS expires_at, status_changed_at
             FROM orders o WHERE id = :id',
            ['id' => $orderId],
        )[0] ?? null;
        if ($order === null) {
            return null;
        }
        $account = Row::string($order, 'account_id');

        $lines = array_map(static fn (array $l): array => [
            'domain' => Row::string($l, 'domain'),
            // PV-287: a held transfer is explained as a transfer check, not a country mismatch.
            'kind' => Row::string($l, 'kind'),
            'years' => Row::int($l, 'years'),
            'price_minor' => Row::int($l, 'price_minor'),
            'tax_minor' => Row::int($l, 'tax_minor'),
            'total_minor' => Row::int($l, 'total_minor'),
            // PV-318: where the line is bought now, and where it was priced when a failover moved it.
            'registrar' => self::nullableString($l, 'registrar') ?? '',
            'priced_registrar' => self::nullableString($l, 'registrar') === self::nullableString($l, 'priced_registrar') ? null : self::nullableString($l, 'priced_registrar'),
            // THREAT-MODEL-HOSTING.md HO-7: the plan and period of a hosting line, which has no registrar.
            'hosting' => ($plan = self::nullableString($l, 'plan_name')) === null ? null : ['plan' => $plan, 'cycle' => Row::string($l, 'cycle'), 'domain_source' => Row::string($l, 'domain_source')],
            // PV-109: the choice as it will be registered, and whether staff switched it to private (PV-108).
            'whois_privacy' => WhoisPrivacy::ofStored(Row::int($l, 'staff_private') === 1 ? 'private' : (is_string($l['whois_privacy'] ?? null) ? $l['whois_privacy'] : null))->value,
            'whois_staff_private' => Row::int($l, 'staff_private') === 1,
        ], $this->repository->fetchAll(
            'SELECT l.domain, l.kind, l.years, l.price_minor, l.tax_minor, l.total_minor, ' . MysqlRegistrationStore::CURRENT_REGISTRAR . ' AS registrar,
                    l.registrar AS priced_registrar, l.whois_privacy,
                    (p.order_id IS NOT NULL) AS staff_private, h.plan_name, h.cycle, h.domain_source
             FROM order_lines l LEFT JOIN order_line_privacy_changes p ON p.order_id = l.order_id AND p.line_no = l.line_no
             LEFT JOIN order_line_hosting h ON h.order_id = l.order_id AND h.line_no = l.line_no
             WHERE l.order_id = :id ORDER BY l.line_no',
            ['id' => $orderId],
        ));

        $invoiceRow = $this->repository->fetchAll(
            'SELECT id, number, status, currency, subtotal_minor, tax_minor, total_minor, bill_to_name, bill_to_company, bill_to_country,
                    issued_at, due_at, ' . InvoiceDeadline::INVOICE . ' AS expires_at, status_changed_at
             FROM invoices i WHERE order_id = :id',
            ['id' => $orderId],
        )[0] ?? null;

        $invoice = null;
        $attempts = [];
        $refunds = [];
        $outsideRefunds = [];
        if ($invoiceRow !== null) {
            $invoice = [
                'number' => Row::string($invoiceRow, 'number'),
                'status' => Row::string($invoiceRow, 'status'),
                'currency' => Row::string($invoiceRow, 'currency'),
                'subtotal_minor' => Row::int($invoiceRow, 'subtotal_minor'),
                'tax_minor' => Row::int($invoiceRow, 'tax_minor'),
                'total_minor' => Row::int($invoiceRow, 'total_minor'),
                'bill_to_name' => Row::string($invoiceRow, 'bill_to_name'),
                'bill_to_company' => self::nullableString($invoiceRow, 'bill_to_company'),
                'bill_to_country' => Row::string($invoiceRow, 'bill_to_country'),
                'issued_at' => self::time(Row::string($invoiceRow, 'issued_at')),
                'due_at' => self::time(Row::string($invoiceRow, 'due_at')),
                'expires_at' => self::time(Row::string($invoiceRow, 'expires_at')),
                'status_changed_at' => self::time(Row::string($invoiceRow, 'status_changed_at')),
            ];
            $attempts = array_map(static fn (array $a): array => [
                'reference' => Row::string($a, 'reference'),
                'gateway' => Row::string($a, 'gateway'),
                'state' => Row::string($a, 'state'),
                'currency' => Row::string($a, 'currency'),
                'amount_minor' => Row::int($a, 'amount_minor'),
                'surcharge_minor' => Row::int($a, 'surcharge_minor'),
                'paid_minor' => self::nullableInt($a, 'paid_minor'),
                'paid_currency' => self::nullableString($a, 'paid_currency'),
                'gateway_fee_minor' => self::nullableInt($a, 'fee_minor'),
                'gateway_transaction_id' => self::nullableString($a, 'gateway_transaction_id'),
                'failure_reason' => self::nullableString($a, 'failure_reason'),
                'created_at' => self::time(Row::string($a, 'created_at')),
                'paid_at' => ($paidAt = self::nullableString($a, 'paid_at')) === null ? null : self::time($paidAt),
                'state_changed_at' => self::time(Row::string($a, 'state_changed_at')),
                // PY-26: what may still be refunded (PY-22, failed payouts included); null when the payment cannot be refunded.
                'refundable_minor' => in_array(Row::string($a, 'state'), ['succeeded', 'partially_refunded'], true) && self::nullableInt($a, 'paid_minor') !== null
                    ? RefundPolicy::refundable(Row::int($a, 'paid_minor'), Row::int($a, 'live_refunds_minor'))
                    : null,
                // Payments ER-7, ER-8: whether an outside-refund check is waiting, and how the last one went.
                'refund_check' => ($requestedAt = self::nullableString($a, 'check_requested_at')) === null ? null : [
                    'queued' => self::nullableInt($a, 'check_queued') === 1,
                    'requested_at' => self::time($requestedAt),
                    'last_checked_at' => ($checkedAt = self::nullableString($a, 'check_last_at')) === null ? null : self::time($checkedAt),
                    'last_result' => self::nullableString($a, 'check_last_result'),
                    'last_error' => self::nullableString($a, 'check_last_error'),
                ],
            ], $this->repository->fetchAll(
                "SELECT a.reference, a.gateway, a.state, a.currency, a.amount_minor, a.surcharge_minor, a.paid_minor, a.paid_currency, a.fee_minor,
                        a.gateway_transaction_id, a.failure_reason, a.created_at, a.paid_at, a.state_changed_at,
                        c.requested_at AS check_requested_at, (c.due_at IS NOT NULL AND c.due_at <= UTC_TIMESTAMP(6)) AS check_queued,
                        c.last_checked_at AS check_last_at, c.last_result AS check_last_result, c.last_error AS check_last_error,
                        (SELECT COALESCE(SUM(r.amount_minor), 0) FROM refunds r
                         WHERE r.attempt_id = a.id AND r.state IN ('pending_approval', 'approved', 'submitted', 'completed', 'failed'))
                        + (SELECT COALESCE(SUM(x.amount_minor), 0) FROM external_refunds x WHERE x.attempt_id = a.id AND x.status <> 'failed' AND x.refund_id IS NULL) AS live_refunds_minor
                 FROM payment_attempts a LEFT JOIN external_refund_checks c ON c.attempt_id = a.id
                 WHERE a.invoice_id = :invoice ORDER BY a.created_at DESC, a.id DESC",
                ['invoice' => Row::string($invoiceRow, 'id')],
            ));
            // PY-26: the invoice's refunds and credit notes. Never the internal note, which stays on the Refunds screen.
            $refunds = array_map(static fn (array $r): array => [
                'id' => Row::string($r, 'id'),
                // Payments RC-1: a credit return has no payment attempt.
                'payment_reference' => ($r['reference'] ?? null) === null ? null : Row::string($r, 'reference'),
                'state' => Row::string($r, 'state'),
                'destination' => Row::string($r, 'destination'),
                'reason' => Row::string($r, 'reason'),
                'amount_minor' => Row::int($r, 'amount_minor'),
                'currency' => Row::string($r, 'currency'),
                'credit_note_id' => self::nullableString($r, 'credit_note_id'),
                'credit_note_number' => self::nullableString($r, 'credit_note_number'),
                'failure_reason' => self::nullableString($r, 'failure_reason'),
                'requested_at' => self::time(Row::string($r, 'requested_at')),
                'completed_at' => ($completedAt = self::nullableString($r, 'completed_at')) === null ? null : self::time($completedAt),
                // PV-40: an automatic refund: undelivered lines, or a smaller hosting plan.
                'automatic' => Row::string($r, 'requested_via') !== 'staff',
            ], $this->repository->fetchAll(
                'SELECT r.id, a.reference, r.state, r.destination, r.reason, r.amount_minor, r.currency, cn.id AS credit_note_id, cn.number AS credit_note_number,
                        r.failure_reason, r.requested_at, r.completed_at, r.requested_via
                 FROM refunds r LEFT JOIN payment_attempts a ON a.id = r.attempt_id LEFT JOIN credit_notes cn ON cn.refund_id = r.id
                 WHERE r.invoice_id = :invoice ORDER BY r.requested_at DESC, r.id DESC LIMIT 100',
                ['invoice' => Row::string($invoiceRow, 'id')],
            ));
            // Payments §13 (ER-6): refunds made in a gateway dashboard, outside PaxofiCloud.
            $outsideRefunds = array_map(static fn (array $x): array => [
                'payment_reference' => Row::string($x, 'reference'),
                'gateway' => Row::string($x, 'gateway'),
                'gateway_refund_id' => Row::string($x, 'gateway_refund_id'),
                'amount_minor' => Row::int($x, 'amount_minor'),
                'currency' => Row::string($x, 'currency'),
                'status' => Row::string($x, 'status'),
                'first_seen_at' => self::time(Row::string($x, 'first_seen_at')),
                // ER-13: once recorded, the credit note that books it.
                'recorded_credit_note' => self::nullableString($x, 'credit_note_number'),
                // ER-11: asked to be recorded, waiting for the second approver.
                'awaiting_approval' => self::nullableString($x, 'refund_state') === 'pending_approval',
            ], $this->repository->fetchAll(
                'SELECT a.reference, x.gateway, x.gateway_refund_id, x.amount_minor, x.currency, x.status, x.first_seen_at, cn.number AS credit_note_number, r.state AS refund_state
                 FROM external_refunds x JOIN payment_attempts a ON a.id = x.attempt_id
                 LEFT JOIN refunds r ON r.id = x.refund_id
                 LEFT JOIN credit_notes cn ON cn.refund_id = x.refund_id
                 WHERE x.invoice_id = :invoice ORDER BY x.first_seen_at DESC, x.id DESC LIMIT 100',
                ['invoice' => Row::string($invoiceRow, 'id')],
            ));
        }

        $owner = $this->owners([$account])[$account] ?? null;

        return [
            'order' => [
                'id' => Row::string($order, 'id'),
                'number' => Row::string($order, 'number'),
                'status' => Row::string($order, 'status'),
                'currency' => Row::string($order, 'currency'),
                'subtotal_minor' => Row::int($order, 'subtotal_minor'),
                'tax_minor' => Row::int($order, 'tax_minor'),
                'total_minor' => Row::int($order, 'total_minor'),
                'tax_country' => Row::string($order, 'tax_country'),
                'tax_name' => Row::string($order, 'tax_name'),
                'tax_rate_bp' => Row::int($order, 'tax_rate_bp'),
                'billing_country' => Row::string($order, 'billing_country'),
                'visitor_country' => self::nullableString($order, 'visitor_country'),
                'flagged_for_review' => Row::int($order, 'flagged_for_review') === 1,
                'placed_at' => self::time(Row::string($order, 'placed_at')),
                'expires_at' => self::time(Row::string($order, 'expires_at')),
                'status_changed_at' => self::time(Row::string($order, 'status_changed_at')),
            ],
            'lines' => $lines,
            'invoice' => $invoice,
            'attempts' => $attempts,
            'refunds' => $refunds,
            'outside_refunds' => $outsideRefunds,
            // PV-13: the order's provisioning jobs and their timeline.
            'provisioning' => (new MysqlProvisioningTimeline($this->repository))->forOrder(Row::string($order, 'id')),
            // PV-40: what the automatic refund of undelivered lines did, once it ran.
            'compensation' => $this->compensation(Row::string($order, 'id')),
            'customer' => [
                'account_id' => $account,
                'owner_name' => $owner['name'] ?? null,
                'owner_email' => $owner['email'] ?? null,
            ],
            // PV-341: what helps the person checking a transfer in decide; only for orders with a transfer line.
            'transfer_check' => in_array('domain_transfer_in', array_column($lines, 'kind'), true) ? $this->transferCheck($order) : null,
        ];
    }

    /**
     * PV-341: signals for the transfer check, from data already stored. None
     * refuses anything by itself (PV-342). The IP country is the one the order
     * was placed from; no payment IP is stored.
     *
     * @param array<string, mixed> $order
     * @return array{account_created_at: string, first_paid_order: bool, billing_country: string, ip_country: ?string, transfers_in_24h: int, domains_on_hold: int}
     */
    private function transferCheck(array $order): array
    {
        $row = $this->repository->fetchAll(
            "SELECT a.created_at,
                    (SELECT COUNT(*) FROM orders p WHERE p.account_id = a.id AND p.id <> :order AND p.placed_at < :placed_a
                       AND p.status IN ('paid', 'fraud_review', 'fulfilling', 'fulfilled', 'partially_fulfilled')) AS earlier_paid,
                    (SELECT COUNT(*) FROM order_lines l JOIN orders t ON t.id = l.order_id
                       WHERE t.account_id = a.id AND l.kind = 'domain_transfer_in'
                         AND t.placed_at > :placed_b - INTERVAL 24 HOUR AND t.placed_at <= :placed_c) AS transfers_24h,
                    (SELECT COUNT(*) FROM domain_abuse_holds h WHERE h.account_id = a.id AND h.released_at IS NULL) AS on_hold
             FROM accounts a WHERE a.id = :account",
            [
                'order' => Row::string($order, 'id'),
                'placed_a' => Row::string($order, 'placed_at'),
                'placed_b' => Row::string($order, 'placed_at'),
                'placed_c' => Row::string($order, 'placed_at'),
                'account' => Row::string($order, 'account_id'),
            ],
        )[0] ?? [];

        return [
            'account_created_at' => self::time(Row::string($row, 'created_at')),
            'first_paid_order' => Row::int($row, 'earlier_paid') === 0,
            'billing_country' => Row::string($order, 'billing_country'),
            'ip_country' => self::nullableString($order, 'visitor_country'),
            'transfers_in_24h' => Row::int($row, 'transfers_24h'),
            'domains_on_hold' => Row::int($row, 'on_hold'),
        ];
    }

    /** @return array{outcome: string, code: ?string, refund_id: ?string, amount_minor: ?int, currency: ?string, created_at: string}|null */
    private function compensation(string $orderId): ?array
    {
        $row = $this->repository->fetchAll(
            'SELECT outcome, code, refund_id, amount_minor, currency, created_at FROM order_compensations WHERE order_id = :id',
            ['id' => $orderId],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }

        return [
            'outcome' => Row::string($row, 'outcome'),
            'code' => self::nullableString($row, 'code'),
            'refund_id' => self::nullableString($row, 'refund_id'),
            'amount_minor' => ($row['amount_minor'] ?? null) === null ? null : Row::int($row, 'amount_minor'),
            'currency' => self::nullableString($row, 'currency'),
            'created_at' => self::time(Row::string($row, 'created_at')),
        ];
    }

    /**
     * The first owner of each account, by membership age.
     *
     * @param list<string> $accounts
     * @return array<string, array{name: string, email: string}>
     */
    private function owners(array $accounts): array
    {
        if ($accounts === []) {
            return [];
        }
        $params = [];
        foreach ($accounts as $n => $account) {
            $params['a' . $n] = $account;
        }
        $rows = $this->repository->fetchAll(
            "SELECT m.account_id, idn.full_name, idn.email FROM account_members m JOIN identities idn ON idn.id = m.identity_id
             WHERE m.role = 'owner' AND m.account_id IN (:" . implode(', :', array_keys($params)) . ')
             ORDER BY m.created_at, idn.id',
            $params,
        );
        $owners = [];
        foreach ($rows as $row) {
            $account = Row::string($row, 'account_id');
            $owners[$account] ??= ['name' => Row::string($row, 'full_name'), 'email' => Row::string($row, 'email')];
        }

        return $owners;
    }

    /** @param array<string, mixed> $row */
    private static function nullableString(array $row, string $column): ?string
    {
        return ($row[$column] ?? null) === null ? null : Row::string($row, $column);
    }

    /** @param array<string, mixed> $row */
    private static function nullableInt(array $row, string $column): ?int
    {
        return ($row[$column] ?? null) === null ? null : Row::int($row, $column);
    }

    /** A stored UTC DATETIME(6) as ATOM. */
    private static function time(string $value): string
    {
        return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
    }

    /** A stored UTC DATETIME(6) with all six fraction digits, for the cursor. */
    private static function micro(string $value): string
    {
        return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }
}
