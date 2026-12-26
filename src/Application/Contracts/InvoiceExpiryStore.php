<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/**
 * Unpaid new-order invoices past their expiry (THREAT-MODEL-PAYMENTS.md PY-16,
 * CRT-006, ORD-006). An invoice with a payment attempt still open
 * (initiated, pending or unknown) is never expired: the payments worker's
 * scheduled checks settle the attempt first, so a payment that is on its way
 * is never thrown away. The customer's own cancel of an unpaid order follows
 * the same rule (PY-16, PT-23).
 */
interface InvoiceExpiryStore
{
    /**
     * Unpaid invoices whose expiry time has passed and that have no open attempt, oldest first.
     *
     * @return list<array{invoice_id: string, order_id: string, account_id: string}>
     */
    public function dueForExpiry(\DateTimeImmutable $now, int $limit): array;

    /**
     * One transaction: the invoice becomes cancelled (only while it is still
     * unpaid, past expiry and without an open attempt), the order becomes
     * expired (only from pending_payment), and the invoice's issue entry is
     * reversed in the ledger. False when another path got there first.
     */
    public function expire(string $invoiceId, \DateTimeImmutable $now): bool;

    /**
     * The customer cancels one of the account's orders (PY-16). One
     * transaction: the invoice becomes cancelled only while it is unpaid,
     * belongs to the account and has no open attempt; then the order goes
     * pending_payment → cancelled and the issue entry is reversed. With
     * $keepRenewals an invoice for a hosting renewal is not cancellable
     * (THREAT-MODEL-HOSTING.md HO-48).
     *
     * @return 'cancelled'|'not_found'|'not_cancellable'|'payment_in_progress'
     */
    public function cancel(string $accountId, string $orderId, \DateTimeImmutable $now, bool $keepRenewals = false): string;

    /**
     * Payments SC-1/SC-3: what a staff cancel needs to know about an order: its account (the server finds
     * it, the request names only the order), its numbers and the account owner to email. Null for an
     * unknown order or one without an invoice.
     *
     * @return array{account_id: string, order_number: string, invoice_number: string, owner_email: ?string, owner_name: string}|null
     */
    public function cancelContext(string $orderId): ?array;
}
