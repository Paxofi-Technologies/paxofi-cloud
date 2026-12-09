/**
 * Invoice and credit note PDFs (INV-005; payments threat model PD-1, PD-7).
 * The PDF is fetched with the session cookie, checked to be a PDF, and saved
 * under the document number; a refusal shows a message instead of saving an
 * error body as a file.
 */
export type PdfDownloadResult = { kind: 'saved' } | { kind: 'error'; message: string };

const NUMBER = /^(PXC|CN)-[0-9]{4}-[0-9]{6,}$/;

export function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  a.rel = 'noopener';
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

export async function downloadPdf(path: string, number: string, fetchImpl: typeof fetch = fetch, save: (blob: Blob, filename: string) => void = saveBlob): Promise<PdfDownloadResult> {
  try {
    const response = await fetchImpl(path, { method: 'GET', credentials: 'same-origin', headers: { Accept: 'application/pdf' }, cache: 'no-store' });
    if (response.status === 404) return { kind: 'error', message: 'This document was not found.' };
    if (response.status === 403) return { kind: 'error', message: 'You do not have permission to download this document.' };
    if (response.status === 429) return { kind: 'error', message: 'Too many downloads. Please wait a few minutes and try again.' };
    if (response.status === 503) return { kind: 'error', message: 'PDF downloads are not available yet. Please try again later.' };
    if (!response.ok || !(response.headers.get('content-type') ?? '').startsWith('application/pdf')) {
      return { kind: 'error', message: 'The PDF could not be downloaded. Please try again.' };
    }
    const blob = await response.blob();
    save(new Blob([blob], { type: 'application/pdf' }), `${NUMBER.test(number) ? number : 'document'}.pdf`);
    return { kind: 'saved' };
  } catch {
    return { kind: 'error', message: 'We could not reach PaxofiCloud. Check your connection and try again.' };
  }
}

export const invoicePdfPath = (orderId: string): string => `/api/v1/orders/invoice/pdf?id=${encodeURIComponent(orderId)}`;
export const creditNotePdfPath = (creditNoteId: string): string => `/api/v1/orders/credit-note/pdf?id=${encodeURIComponent(creditNoteId)}`;
export const adminInvoicePdfPath = (orderId: string): string => `/admin-api/v1/orders/invoice/pdf?id=${encodeURIComponent(orderId)}`;
export const adminCreditNotePdfPath = (creditNoteId: string): string => `/admin-api/v1/orders/credit-note/pdf?id=${encodeURIComponent(creditNoteId)}`;
