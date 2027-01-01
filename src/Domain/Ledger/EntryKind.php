<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Ledger;

/** Why an entry was posted (PY-13). Each kind has one source-key prefix, so a source posts at most once. */
enum EntryKind: string
{
    case InvoiceIssued = 'invoice_issued';
    /** Undoes one earlier entry; its source key names that entry, so an entry is reversed at most once. */
    case Reversal = 'reversal';
    case Payment = 'payment';
    case GatewayFee = 'gateway_fee';
    case Overpayment = 'overpayment';
    case Unallocated = 'unallocated';
    /** Money paid back through the gateway (PY-25). */
    case Refund = 'refund';
    /** A credit note moves invoice revenue and tax back to the customer's credit (PY-24). */
    case CreditNote = 'credit_note';
    /** An invoice paid from the customer's credit (payments AR-1): one per invoice. */
    case CreditApplied = 'credit_applied';
    /** Money a customer added to their credit (payments TF-6): one per payment attempt. */
    case CreditTopUp = 'credit_topup';
    /** Money paid by hand into a Paxofi bank account, approved by a second member of staff (payments MC-6): one per manual credit. */
    case ManualCredit = 'manual_credit';
}
