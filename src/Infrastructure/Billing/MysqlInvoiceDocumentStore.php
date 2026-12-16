<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Billing;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Billing\Documents\BillTo;
use PaxofiCloud\Application\Billing\Documents\CreditNoteDocument;
use PaxofiCloud\Application\Billing\Documents\InvoiceDocument;
use PaxofiCloud\Application\Billing\Documents\InvoiceLine;
use PaxofiCloud\Application\Billing\Documents\InvoicePayment;
use PaxofiCloud\Application\Contracts\InvoiceDocumentStore;
use PaxofiCloud\Domain\Payments\RefundReason;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * What invoices and credit notes print, from the stored rows only
 * (payments threat model PD-1, PD-2, PD-5, PD-6). Every column is named,
 * every value bound; the account, when given, is in the WHERE clause.
 */
final readonly class MysqlInvoiceDocumentStore implements InvoiceDocumentStore
{
    private const string INVOICE = "SELECT i.id, i.number, i.status, i.currency, i.subtotal_minor, i.tax_minor, i.total_minor, i.tax_name, i.tax_rate_bp, i.tax_country,
               i.bill_to_name, i.bill_to_company, i.bill_to_line1, i.bill_to_line2, i.bill_to_city, i.bill_to_region, i.bill_to_postcode,
               i.bill_to_country, i.bill_to_tin, i.issued_at, i.due_at, o.number AS order_number
        FROM invoices i JOIN orders o ON o.id = i.order_id AND o.account_id = i.account_id
        WHERE i.order_id = :order AND (:any_account = 1 OR i.account_id = :account) AND i.status <> 'draft'";

    public function __construct(private Repository $repository)
    {
    }

    public function invoiceForOrder(string $orderId, ?string $accountId): ?InvoiceDocument
    {
        $row = $this->repository->fetchAll(self::INVOICE, ['order' => $orderId, 'any_account' => $accountId === null ? 1 : 0, 'account' => $accountId ?? ''])[0] ?? null;
        if ($row === null) {
            return null;
        }
        $invoiceId = Row::string($row, 'id');

        $lines = array_map(static fn (array $l): InvoiceLine => new InvoiceLine(
            Row::string($l, 'description'),
            Row::int($l, 'amount_minor'),
            Row::int($l, 'tax_minor'),
            Row::int($l, 'total_minor'),
        ), $this->repository->fetchAll(
            'SELECT description, amount_minor, tax_minor, total_minor FROM invoice_lines WHERE invoice_id = :id ORDER BY line_no LIMIT 500',
            ['id' => $invoiceId],
        ));

        // The payment that paid the invoice is the one whose money was applied to it (PY-9), not one that went to credit (PY-12).
        $paid = $this->repository->fetchAll(
            "SELECT a.gateway, a.reference, a.paid_at FROM payment_attempts a
             WHERE a.invoice_id = :id AND a.paid_at IS NOT NULL AND a.state IN ('succeeded', 'partially_refunded', 'refunded')
               AND EXISTS (SELECT 1 FROM journal_entries j WHERE j.source_key = CONCAT('payment:', a.id))
             ORDER BY a.paid_at, a.id LIMIT 1",
            ['id' => $invoiceId],
        )[0] ?? null;
        $payment = $paid === null ? null : new InvoicePayment(self::time(Row::string($paid, 'paid_at')), Row::string($paid, 'gateway'), Row::string($paid, 'reference'));
        if ($payment === null) {
            // Payments AR-1: an invoice paid from account credit has one `credit_applied` entry and no payment.
            $fromCredit = $this->repository->fetchAll(
                'SELECT posted_at FROM journal_entries WHERE source_key = :key',
                ['key' => 'credit_applied:' . $invoiceId],
            )[0] ?? null;
            $payment = $fromCredit === null ? null : new InvoicePayment(self::time(Row::string($fromCredit, 'posted_at')), InvoicePayment::ACCOUNT_CREDIT, '');
        }

        $credits = array_map(static fn (array $c): string => Row::string($c, 'number'), $this->repository->fetchAll(
            'SELECT number FROM credit_notes WHERE invoice_id = :id ORDER BY issued_at, number LIMIT 100',
            ['id' => $invoiceId],
        ));

        return new InvoiceDocument(
            $invoiceId,
            Row::string($row, 'number'),
            Row::string($row, 'status'),
            Row::string($row, 'currency'),
            Row::int($row, 'subtotal_minor'),
            Row::int($row, 'tax_minor'),
            Row::int($row, 'total_minor'),
            Row::string($row, 'tax_name'),
            Row::int($row, 'tax_rate_bp'),
            Row::string($row, 'tax_country'),
            self::time(Row::string($row, 'issued_at')),
            self::time(Row::string($row, 'due_at')),
            Row::string($row, 'order_number'),
            self::billTo($row),
            $lines,
            $payment,
            $credits,
        );
    }

    public function creditNote(string $creditNoteId, ?string $accountId): ?CreditNoteDocument
    {
        $row = $this->repository->fetchAll(
            'SELECT cn.id, cn.number, cn.currency, cn.net_minor, cn.tax_minor, cn.surcharge_minor, cn.total_minor, cn.issued_at,
                    i.number AS invoice_number, i.issued_at AS invoice_issued_at, i.tax_name, i.tax_rate_bp, i.tax_country,
                    i.bill_to_name, i.bill_to_company, i.bill_to_line1, i.bill_to_line2, i.bill_to_city, i.bill_to_region, i.bill_to_postcode,
                    i.bill_to_country, i.bill_to_tin, r.reason, r.destination
             FROM credit_notes cn
             JOIN invoices i ON i.id = cn.invoice_id AND i.account_id = cn.account_id
             JOIN refunds r ON r.id = cn.refund_id
             WHERE cn.id = :id AND (:any_account = 1 OR cn.account_id = :account)',
            ['id' => $creditNoteId, 'any_account' => $accountId === null ? 1 : 0, 'account' => $accountId ?? ''],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }

        return new CreditNoteDocument(
            Row::string($row, 'id'),
            Row::string($row, 'number'),
            Row::string($row, 'currency'),
            Row::int($row, 'net_minor'),
            Row::int($row, 'tax_minor'),
            Row::int($row, 'surcharge_minor'),
            Row::int($row, 'total_minor'),
            self::time(Row::string($row, 'issued_at')),
            Row::string($row, 'invoice_number'),
            self::time(Row::string($row, 'invoice_issued_at')),
            Row::string($row, 'tax_name'),
            Row::int($row, 'tax_rate_bp'),
            Row::string($row, 'tax_country'),
            self::billTo($row),
            RefundReason::tryFrom(Row::string($row, 'reason'))?->label() ?? 'Other',
            Row::string($row, 'destination'),
        );
    }

    /** @param array<string, mixed> $row */
    private static function billTo(array $row): BillTo
    {
        $optional = static fn (string $key): ?string => is_string($row[$key] ?? null) && $row[$key] !== '' ? $row[$key] : null;

        return new BillTo(
            Row::string($row, 'bill_to_name'),
            $optional('bill_to_company'),
            Row::string($row, 'bill_to_line1'),
            $optional('bill_to_line2'),
            Row::string($row, 'bill_to_city'),
            Row::string($row, 'bill_to_region'),
            $optional('bill_to_postcode'),
            Row::string($row, 'bill_to_country'),
            $optional('bill_to_tin'),
        );
    }

    private static function time(string $mysqlUtc): \DateTimeImmutable
    {
        return new \DateTimeImmutable($mysqlUtc, new \DateTimeZone('UTC'));
    }
}
