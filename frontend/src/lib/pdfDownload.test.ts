import { describe, expect, it, vi } from 'vitest';
import { adminCreditNotePdfPath, creditNotePdfPath, downloadPdf, invoicePdfPath } from './pdfDownload';

function pdf(status: number, type = 'application/pdf'): Response {
  return new Response(status === 200 ? '%PDF-1.4' : '{"code":"x"}', { status, headers: { 'content-type': type } });
}

describe('PDF downloads (INV-005)', () => {
  it('saves the PDF under the document number', async () => {
    const save = vi.fn();
    const fetchImpl = vi.fn(() => Promise.resolve(pdf(200))) as unknown as typeof fetch;

    const result = await downloadPdf(invoicePdfPath('a'.repeat(32)), 'PXC-2026-000001', fetchImpl, save);

    expect(result).toEqual({ kind: 'saved' });
    expect(fetchImpl).toHaveBeenCalledWith(`/api/v1/orders/invoice/pdf?id=${'a'.repeat(32)}`, expect.objectContaining({ credentials: 'same-origin', cache: 'no-store' }));
    expect(save).toHaveBeenCalledWith(expect.any(Blob), 'PXC-2026-000001.pdf');
  });

  it('never saves an error body as a file', async () => {
    const save = vi.fn();
    const cases: [number, string][] = [
      [404, 'This document was not found.'],
      [429, 'Too many downloads. Please wait a few minutes and try again.'],
      [503, 'PDF downloads are not available yet. Please try again later.'],
      [403, 'You do not have permission to download this document.'],
      [500, 'The PDF could not be downloaded. Please try again.'],
    ];
    for (const [status, message] of cases) {
      const result = await downloadPdf(creditNotePdfPath('b'.repeat(32)), 'CN-2026-000001', vi.fn(() => Promise.resolve(pdf(status, 'application/problem+json'))) as unknown as typeof fetch, save);
      expect(result).toEqual({ kind: 'error', message });
    }
    const wrongType = await downloadPdf(creditNotePdfPath('b'.repeat(32)), 'CN-2026-000001', vi.fn(() => Promise.resolve(pdf(200, 'text/html'))) as unknown as typeof fetch, save);
    expect(wrongType.kind).toBe('error');
    expect(save).not.toHaveBeenCalled();
  });

  it('names the file generically if the number is not a document number', async () => {
    const save = vi.fn();
    await downloadPdf(adminCreditNotePdfPath('c'.repeat(32)), '../evil', vi.fn(() => Promise.resolve(pdf(200))) as unknown as typeof fetch, save);
    expect(save).toHaveBeenCalledWith(expect.any(Blob), 'document.pdf');
  });

  it('reports a network failure', async () => {
    const result = await downloadPdf(invoicePdfPath('a'.repeat(32)), 'PXC-2026-000001', vi.fn(() => Promise.reject(new Error('offline'))) as unknown as typeof fetch, vi.fn());
    expect(result).toEqual({ kind: 'error', message: 'We could not reach PaxofiCloud. Check your connection and try again.' });
  });
});
