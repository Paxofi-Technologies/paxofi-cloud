<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Orders;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\AdminOrderSearch;
use PaxofiCloud\Application\Orders\AdminOrderQuery;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * The staff orders screen on MySQL (payments threat model PY-21, PT-34,
 * PT-36). Every column is named; every value is bound.
 */
final readonly class MysqlAdminOrderSearch implements AdminOrderSearch
{
    public function __construct(private Repository $repository)
    {
    }

    public function search(AdminOrderQuery $query, int $limit): array
    {
        $where = [];
        $params = [];
        if ($query->status !== null) {
            $where[] = 'o.status = :status';
            $params['status'] = $query->status->value;
        }
        if ($query->attention) {
            $where[] = "(o.flagged_for_review = 1 OR EXISTS (SELECT 1 FROM payment_attempts pa WHERE pa.invoice_id = i.id AND pa.state = 'amount_mismatch'))";
        }
        if ($query->searchKind !== null && $query->searchValue !== null) {
            $where[] = match ($query->searchKind) {
                AdminOrderQuery::SEARCH_ORDER_NUMBER => 'o.number = :q',
                AdminOrderQuery::SEARCH_INVOICE_NUMBER => 'i.number = :q',
                AdminOrderQuery::SEARCH_PAYMENT_REFERENCE => 'i.id IN (SELECT pa.invoice_id FROM payment_attempts pa WHERE pa.reference = :q)',
                AdminOrderQuery::SEARCH_ID => '(o.id = :q OR o.account_id = :q2)',
                AdminOrderQuery::SEARCH_EMAIL => 'o.account_id IN (SELECT m.account_id FROM account_members m JOIN identities idn ON idn.id = m.identity_id WHERE idn.email_lookup = :q)',
                default => throw new \LogicException('search kind'),
            };
            $params['q'] = $query->searchValue;
            if ($query->searchKind === AdminOrderQuery::SEARCH_ID) {
                $params['q2'] = $query->searchValue;
            }
        }
        if ($query->beforePlacedAt !== null && $query->beforeId !== null) {
            $where[] = '(o.placed_at < :before_at OR (o.placed_at = :before_at2 AND o.id < :before_id))';
            $params['before_at'] = $query->beforePlacedAt;
            $params['before_at2'] = $query->beforePlacedAt;
            $params['before_id'] = $query->beforeId;
        }

        $rows = $this->repository->fetchAll(
            'SELECT o.id, o.number, o.status, o.currency, o.total_minor, o.placed_at, o.flagged_for_review, o.account_id,
                    i.number AS invoice_number, i.status AS invoice_status,
                    (SELECT COUNT(*) FROM payment_attempts pa WHERE pa.invoice_id = i.id) AS attempts,
                    (SELECT pa.state FROM payment_attempts pa WHERE pa.invoice_id = i.id ORDER BY pa.created_at DESC, pa.id DESC LIMIT 1) AS last_attempt_state
             FROM orders o LEFT JOIN invoices i ON i.order_id = o.id'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY o.placed_at DESC, o.id DESC LIMIT ' . max(1, min(AdminOrderQuery::PAGE_SIZE + 1, $limit)),
            $params,
        );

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
                    billing_country, visitor_country, flagged_for_review, placed_at, expires_at, status_changed_at
             FROM orders WHERE id = :id',
            ['id' => $orderId],
        )[0] ?? null;
        if ($order === null) {
            return null;
        }
        $account = Row::string($order, 'account_id');

        $lines = array_map(static fn (array $l): array => [
            'domain' => Row::string($l, 'domain'),
            'years' => Row::int($l, 'years'),
            'price_minor' => Row::int($l, 'price_minor'),
            'tax_minor' => Row::int($l, 'tax_minor'),
            'total_minor' => Row::int($l, 'total_minor'),
            'registrar' => Row::string($l, 'registrar'),
        ], $this->repository->fetchAll(
            'SELECT domain, years, price_minor, tax_minor, total_minor, registrar FROM order_lines WHERE order_id = :id ORDER BY line_no',
            ['id' => $orderId],
        ));

        $invoiceRow = $this->repository->fetchAll(
            'SELECT id, number, status, currency, subtotal_minor, tax_minor, total_minor, bill_to_name, bill_to_company, bill_to_country,
                    issued_at, due_at, expires_at, status_changed_at
             FROM invoices WHERE order_id = :id',
            ['id' => $orderId],
        )[0] ?? null;

        $invoice = null;
        $attempts = [];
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
            ], $this->repository->fetchAll(
                'SELECT reference, gateway, state, currency, amount_minor, surcharge_minor, paid_minor, paid_currency, fee_minor,
                        gateway_transaction_id, failure_reason, created_at, paid_at, state_changed_at
                 FROM payment_attempts WHERE invoice_id = :invoice ORDER BY created_at DESC, id DESC',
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
            'customer' => [
                'account_id' => $account,
                'owner_name' => $owner['name'] ?? null,
                'owner_email' => $owner['email'] ?? null,
            ],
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
