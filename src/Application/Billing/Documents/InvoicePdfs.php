<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\InvoiceDocumentStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\SellerDetailsStore;
use PaxofiCloud\Application\Orders\AdminOrders;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Invoice and credit note PDFs (INV-005; payments threat model PD-1 to
 * PD-9). Customers download their own account's documents, at most 30 per
 * 10 minutes; staff with `customer.view` download any, within the Orders
 * screen's request limit, and each staff download is audited at most once
 * per member per document per 5 minutes. Nothing is produced while the
 * seller's details are not set (PD-4).
 */
final readonly class InvoicePdfs
{
    public const int CUSTOMER_DOWNLOADS = 30;
    public const int CUSTOMER_WINDOW_SECONDS = 600;
    private const string ID = '/^[a-f0-9]{32}$/D';

    public function __construct(
        private InvoiceDocumentStore $documents,
        private SellerDetailsStore $seller,
        private RateLimiter $limiter,
        private StaffAuthorizer $authorizer,
        private AuditTrail $audit,
    ) {
    }

    /** @throws InvoicePdfRefused */
    public function customerInvoice(string $accountId, string $orderId): PdfFile
    {
        $seller = $this->customerChecks($accountId, $orderId);
        $invoice = $this->documents->invoiceForOrder($orderId, $accountId) ?? throw new InvoicePdfRefused(InvoicePdfRefused::NOT_FOUND);

        return new PdfFile($invoice->number . '.pdf', DocumentLayout::invoice($invoice, $seller));
    }

    /** @throws InvoicePdfRefused */
    public function customerCreditNote(string $accountId, string $creditNoteId): PdfFile
    {
        $seller = $this->customerChecks($accountId, $creditNoteId);
        $note = $this->documents->creditNote($creditNoteId, $accountId) ?? throw new InvoicePdfRefused(InvoicePdfRefused::NOT_FOUND);

        return new PdfFile($note->number . '.pdf', DocumentLayout::creditNote($note, $seller));
    }

    /**
     * @throws InvoicePdfRefused
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function staffInvoice(string $staffId, string $orderId, ClientContext $client): PdfFile
    {
        $seller = $this->staffChecks($staffId, $orderId, $client);
        $invoice = $this->documents->invoiceForOrder($orderId, null) ?? throw new InvoicePdfRefused(InvoicePdfRefused::NOT_FOUND);
        $this->recordStaff(AuditEventType::INVOICE_DOWNLOADED, $staffId, 'invoice', $invoice->id, $client);

        return new PdfFile($invoice->number . '.pdf', DocumentLayout::invoice($invoice, $seller));
    }

    /**
     * @throws InvoicePdfRefused
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function staffCreditNote(string $staffId, string $creditNoteId, ClientContext $client): PdfFile
    {
        $seller = $this->staffChecks($staffId, $creditNoteId, $client);
        $note = $this->documents->creditNote($creditNoteId, null) ?? throw new InvoicePdfRefused(InvoicePdfRefused::NOT_FOUND);
        $this->recordStaff(AuditEventType::CREDIT_NOTE_DOWNLOADED, $staffId, 'credit_note', $note->id, $client);

        return new PdfFile($note->number . '.pdf', DocumentLayout::creditNote($note, $seller));
    }

    /** Whether the seller's details are set, so the screens can offer the downloads. */
    public function available(): bool
    {
        return $this->seller() !== null;
    }

    /** The stored details, validated on every read (PD-4, PT-69); null when unset or invalid. */
    private function seller(): ?SellerDetails
    {
        $stored = $this->seller->current();
        if ($stored === null) {
            return null;
        }
        unset($stored['updated_at']);

        return SellerDetails::fromSettings($stored);
    }

    private function customerChecks(string $accountId, string $id): SellerDetails
    {
        $retry = $this->limiter->hit('invoice-pdf:' . $accountId, self::CUSTOMER_DOWNLOADS, self::CUSTOMER_WINDOW_SECONDS);
        if ($retry > 0) {
            throw new InvoicePdfRefused(InvoicePdfRefused::THROTTLED, $retry);
        }

        return $this->ready($id);
    }

    private function staffChecks(string $staffId, string $id, ClientContext $client): SellerDetails
    {
        $this->authorizer->authorize($staffId, Permission::CustomerView, $client);
        // The same budget as the Orders screen it is opened from (PD-8).
        $retry = $this->limiter->hit('admin-orders:' . $staffId, AdminOrders::REQUESTS_PER_MINUTE, 60);
        if ($retry > 0) {
            throw new InvoicePdfRefused(InvoicePdfRefused::THROTTLED, $retry);
        }

        return $this->ready($id);
    }

    private function ready(string $id): SellerDetails
    {
        $seller = $this->seller();
        if ($seller === null) {
            throw new InvoicePdfRefused(InvoicePdfRefused::UNAVAILABLE);
        }
        if (preg_match(self::ID, $id) !== 1) {
            throw new InvoicePdfRefused(InvoicePdfRefused::NOT_FOUND);
        }

        return $seller;
    }

    private function recordStaff(string $type, string $staffId, string $kind, string $documentId, ClientContext $client): void
    {
        if ($this->limiter->hit('document-downloaded:' . $staffId . ':' . $documentId, 1, AdminOrders::VIEW_RECORD_WINDOW_SECONDS) === 0) {
            $this->audit->record($type, AuditEvent::SUCCESS, $client, details: ['subject' => $staffId, $kind => $documentId]);
        }
    }
}
