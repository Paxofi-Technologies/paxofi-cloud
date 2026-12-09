<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Billing\Documents\InvoicePdfRefused;
use PaxofiCloud\Application\Billing\Documents\InvoicePdfs;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\PdfDownload;

/**
 * The customer's invoice and credit note PDFs (INV-005; payments threat model
 * PD-1): GET /api/v1/orders/invoice/pdf?id=<order id> and
 * GET /api/v1/orders/credit-note/pdf?id=<credit note id>. Scoped by the
 * session's account in SQL; another account's ID is 404.
 */
final readonly class DocumentsController
{
    public function __construct(private InvoicePdfs $pdfs, private Sessions $sessions)
    {
    }

    public function invoice(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return PdfDownload::response($this->pdfs->customerInvoice($session->accountId, self::id($request)));
        } catch (InvoicePdfRefused $e) {
            return PdfDownload::refused($e, $request);
        }
    }

    public function creditNote(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return PdfDownload::response($this->pdfs->customerCreditNote($session->accountId, self::id($request)));
        } catch (InvoicePdfRefused $e) {
            return PdfDownload::refused($e, $request);
        }
    }

    private static function id(HttpRequest $request): string
    {
        $id = $request->query()['id'] ?? null;

        return is_string($id) ? $id : '';
    }
}
