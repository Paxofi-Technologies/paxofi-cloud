<?php

declare(strict_types=1);

namespace PaxofiCloud\Http;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Billing\Documents\InvoicePdfRefused;
use PaxofiCloud\Application\Billing\Documents\PdfFile;

/**
 * The response for an invoice or credit note PDF (payments threat model
 * PD-7): always a download, never shown inline, never cached, never sniffed.
 * The file name is checked by PdfFile, so it needs no quoting beyond the
 * double quotes.
 */
final class PdfDownload
{
    public static function response(PdfFile $file): HttpResponse
    {
        return new Response(200, [
            'content-type' => 'application/pdf',
            'content-disposition' => 'attachment; filename="' . $file->filename . '"',
            'content-length' => (string) strlen($file->bytes),
            'cache-control' => 'no-store',
            'x-content-type-options' => 'nosniff',
        ], $file->bytes);
    }

    public static function refused(InvoicePdfRefused $e, HttpRequest $request): HttpResponse
    {
        return match ($e->reason) {
            InvoicePdfRefused::THROTTLED => ProblemDetails::response(429, 'throttled', RequestId::of($request), headers: ['retry-after' => (string) max(1, $e->retryAfter)]),
            InvoicePdfRefused::UNAVAILABLE => ProblemDetails::response(503, 'invoice_pdf_unavailable', RequestId::of($request)),
            default => ProblemDetails::response(404, 'not_found', RequestId::of($request)),
        };
    }
}
