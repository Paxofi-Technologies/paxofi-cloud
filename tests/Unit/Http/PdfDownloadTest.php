<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Billing\Documents\InvoicePdfRefused;
use PaxofiCloud\Application\Billing\Documents\PdfFile;
use PaxofiCloud\Http\PdfDownload;
use PHPUnit\Framework\TestCase;

/** The PDF response (payments threat model PD-7, PT-61). */
final class PdfDownloadTest extends TestCase
{
    public function testAPdfIsAnUncachedAttachment(): void
    {
        $response = PdfDownload::response(new PdfFile('PXC-2026-000042.pdf', '%PDF-1.4 test'));

        self::assertSame(200, $response->status());
        self::assertSame('%PDF-1.4 test', $response->body());
        $headers = array_change_key_case($response->headers());
        self::assertSame('application/pdf', $headers['content-type'][0]);
        self::assertSame('attachment; filename="PXC-2026-000042.pdf"', $headers['content-disposition'][0]);
        self::assertSame('no-store', $headers['cache-control'][0]);
        self::assertSame('nosniff', $headers['x-content-type-options'][0]);
        self::assertSame('13', $headers['content-length'][0]);
    }

    public function testAFileNameOutsideTheNumberFormatIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PdfFile("x\"; filename=evil.html\r\n.pdf", '%PDF');
    }

    public function testRefusalsMapToTheirStatuses(): void
    {
        $request = new Request('GET', '/api/v1/orders/invoice/pdf');

        self::assertSame(404, PdfDownload::refused(new InvoicePdfRefused(InvoicePdfRefused::NOT_FOUND), $request)->status());
        self::assertSame(503, PdfDownload::refused(new InvoicePdfRefused(InvoicePdfRefused::UNAVAILABLE), $request)->status());
        $throttled = PdfDownload::refused(new InvoicePdfRefused(InvoicePdfRefused::THROTTLED, 42), $request);
        self::assertSame(429, $throttled->status());
        self::assertSame('42', array_change_key_case($throttled->headers())['retry-after'][0]);
        self::assertStringContainsString('invoice_pdf_unavailable', PdfDownload::refused(new InvoicePdfRefused(InvoicePdfRefused::UNAVAILABLE), $request)->body());
    }
}
