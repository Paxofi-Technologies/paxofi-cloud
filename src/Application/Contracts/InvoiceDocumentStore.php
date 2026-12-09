<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Billing\Documents\CreditNoteDocument;
use PaxofiCloud\Application\Billing\Documents\InvoiceDocument;

/**
 * Reads what invoices and credit notes print (payments threat model PD-1,
 * PD-2). With an account ID the document must belong to that account (the
 * customer's own); without one it is a staff read.
 */
interface InvoiceDocumentStore
{
    /** The issued invoice of an order; null when there is none, it is a draft or it is another account's. */
    public function invoiceForOrder(string $orderId, ?string $accountId): ?InvoiceDocument;

    /** A credit note; null when there is none or it is another account's. */
    public function creditNote(string $creditNoteId, ?string $accountId): ?CreditNoteDocument;
}
