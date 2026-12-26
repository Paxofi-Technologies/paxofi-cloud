import { describeWait, postJson } from './api';
import type { Currency } from './money';
import type { Privacy } from './myDomains';

/**
 * Transferring a domain in with its transfer code (THREAT-MODEL-PROVISIONING.md
 * PV-258 to PV-270). The server prices and checks everything; the page shows
 * the quote it is given, sends the code once and never keeps it.
 */
export interface TransferQuote {
  domain: string;
  transferable: boolean;
  reason: string | null;
  currency: Currency;
  termsVersion: string;
  /** Present only when the server could price the transfer. */
  price: { price: number; taxName: string; taxRateBp: number; tax: number; total: number; renewal: number } | null;
  privacy: { offered: boolean; byRegistry: boolean };
}

export type TransferState = 'awaiting_payment' | 'checking' | 'starting' | 'at_registrar' | 'completed' | 'refused' | 'with_staff' | 'cancelled';

export interface TransferItem {
  domain: string;
  orderId: string;
  orderNumber: string;
  state: TransferState;
  placedAt: string;
  sentAt: string | null;
  completedAt: string | null;
}

/** PV-261: printable ASCII without spaces, 6 to 64 characters, as the server checks. */
export const AUTH_CODE = /^[\x21-\x7E]{6,64}$/;

export const TRANSFER_STATE_LABELS: Readonly<Record<TransferState, string>> = {
  awaiting_payment: 'Waiting for payment',
  checking: 'Being checked',
  starting: 'Starting',
  at_registrar: 'Waiting for the current registrar',
  completed: 'Transferred',
  refused: 'Refused and refunded',
  with_staff: 'With our team',
  cancelled: 'Cancelled',
};

/** PV-270: what the customer can do while a transfer waits, or what happened. */
export const TRANSFER_STATE_HELP: Readonly<Record<TransferState, string>> = {
  awaiting_payment: 'Pay the invoice in Billing to start the transfer.',
  checking: 'We check every transfer before it starts. You do not need to do anything, and we will start it once the check is done.',
  starting: 'We are sending the transfer to the registry.',
  at_registrar:
    'Make sure the domain is unlocked at your current registrar, and approve the transfer if they email you. Most transfers finish within 5 days; we check every 6 hours.',
  completed: 'The domain is now in your list of domains.',
  refused: 'The transfer was refused, so nothing was moved and the payment is refunded. Check the transfer code and that the domain is unlocked, then try again.',
  with_staff: 'Our team is looking at this transfer and will contact you.',
  cancelled: 'The invoice was not paid in time, so the transfer was not started.',
};

export const TRANSFER_ERRORS: Readonly<Record<string, string>> = {
  validation_failed: 'Check the domain name and the transfer code. The code is 6 to 64 characters with no spaces.',
  not_permitted: 'Your role in this account cannot place orders.',
  billing_details_required: 'Add your billing details first: they go on your invoice and decide your currency and tax.',
  billing_postcode_required: 'Add a postcode to your billing details first: registries need it for the domain contact.',
  transfer_unavailable: 'We cannot take a transfer of this domain online yet. Contact support and we will help.',
  already_with_us: 'This domain is already in your account.',
  transfer_pending: 'A transfer of this domain is already waiting. Pay its invoice in Billing, or wait for it to finish.',
  contact_consent_required: 'Please agree to sharing the contact details. If you do not see the tick box, reload the page.',
  terms_not_accepted: 'Please accept the Terms of Service.',
  whois_consent_required: 'Tick the statement to agree to publish your contact details, or keep them private.',
  whois_privacy_unavailable: 'Privacy is not available for this extension, so the domain can only be transferred with public contact details.',
  whois_choice_invalid: 'The registry keeps contact details for this domain private, so there is nothing to choose.',
  idempotency_key_reused: 'This transfer was already submitted. Refresh the page to see it.',
  transfer_busy: 'We are already placing a transfer of this domain. One moment.',
};

export const transferMessage = (code: string | null): string =>
  (code !== null ? TRANSFER_ERRORS[code] : undefined) ?? 'We could not start this transfer. Please try again.';

function obj(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

const int = (v: unknown): number | null => (typeof v === 'number' && Number.isSafeInteger(v) && v >= 0 ? v : null);

export function parseTransferQuote(value: unknown): TransferQuote | null {
  const t = obj(obj(value)?.transfer);
  if (!t) return null;
  const currency = t.currency === 'NGN' || t.currency === 'USD' ? t.currency : null;
  if (typeof t.domain !== 'string' || typeof t.terms_version !== 'string' || currency === null) return null;
  const tax = obj(t.tax);
  const [price, taxAmount, total, rate, renewal] = [int(t.price), int(tax?.amount), int(t.total), int(tax?.rate_bp), int(t.renewal_price)];
  const priced =
    price !== null && taxAmount !== null && total !== null && rate !== null && renewal !== null && typeof tax?.name === 'string'
      ? { price, taxName: tax.name, taxRateBp: rate, tax: taxAmount, total, renewal }
      : null;
  const privacy = obj(t.privacy);
  return {
    domain: t.domain,
    transferable: t.transferable === true && priced !== null,
    reason: typeof t.reason === 'string' ? t.reason : null,
    currency,
    termsVersion: t.terms_version,
    price: priced,
    privacy: { offered: privacy?.offered === true, byRegistry: privacy?.by_registry === true },
  };
}

const STATES = Object.keys(TRANSFER_STATE_LABELS) as TransferState[];

export function parseTransfers(value: unknown): TransferItem[] | null {
  const list = obj(value)?.transfers;
  if (!Array.isArray(list)) return null;
  const items: TransferItem[] = [];
  for (const entry of list) {
    const t = obj(entry);
    const state = STATES.find((s) => s === t?.state);
    if (!t || !state || typeof t.domain !== 'string' || typeof t.order_id !== 'string' || typeof t.order_number !== 'string' || typeof t.placed_at !== 'string') continue;
    items.push({
      domain: t.domain,
      orderId: t.order_id,
      orderNumber: t.order_number,
      state,
      placedAt: t.placed_at,
      sentAt: typeof t.sent_at === 'string' ? t.sent_at : null,
      completedAt: typeof t.completed_at === 'string' ? t.completed_at : null,
    });
  }
  return items;
}

async function getJson(path: string, fetchImpl: typeof fetch): Promise<{ ok: boolean; data: unknown } | null> {
  try {
    const response = await fetchImpl(path, { method: 'GET', credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
    let data: unknown = null;
    try {
      data = await response.json();
    } catch {
      data = null;
    }
    return { ok: response.ok, data };
  } catch {
    return null;
  }
}

export async function fetchTransferQuote(
  domain: string,
  fetchImpl: typeof fetch = fetch,
): Promise<{ kind: 'ok'; quote: TransferQuote } | { kind: 'error'; message: string }> {
  const result = await getJson(`/api/v1/domains/transfer-in?domain=${encodeURIComponent(domain)}`, fetchImpl);
  if (result === null) return { kind: 'error', message: 'We could not reach PaxofiCloud. Check your connection and try again.' };
  if (!result.ok) {
    const code = obj(result.data)?.code;
    return { kind: 'error', message: transferMessage(typeof code === 'string' ? code : null) };
  }
  const quote = parseTransferQuote(result.data);
  return quote ? { kind: 'ok', quote } : { kind: 'error', message: transferMessage(null) };
}

export async function fetchTransfers(fetchImpl: typeof fetch = fetch): Promise<TransferItem[] | null> {
  const result = await getJson('/api/v1/domains/transfers', fetchImpl);
  return result?.ok ? parseTransfers(result.data) : null;
}

export type TransferResult = { kind: 'ok'; orderId: string; orderNumber: string; invoiceNumber: string } | { kind: 'error'; message: string };

export interface TransferOrder {
  domain: string;
  authCode: string;
  privacy: Privacy;
  publicConsent: boolean;
  acceptTerms: boolean;
  /** PV-383 */
  contactConsent: boolean;
}

/** PV-258: one key per dialog, so a second click replays the same order. The code is sent once and not kept. */
export async function placeTransfer(order: TransferOrder, idempotencyKey: string, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<TransferResult> {
  const result = await postJson(
    '/api/v1/domains/transfer-in',
    { domain: order.domain, auth_code: order.authCode, privacy: order.privacy, public_consent: order.publicConsent, accept_terms: order.acceptTerms, contact_consent: order.contactConsent },
    fetchImpl,
    { 'X-CSRF-Token': csrfToken, 'Idempotency-Key': idempotencyKey },
  );
  if (result.kind === 'ok') {
    const d = obj(result.data);
    const str = (v: unknown): string => (typeof v === 'string' ? v : '');
    return { kind: 'ok', orderId: str(d?.order_id), orderNumber: str(d?.order_number), invoiceNumber: str(d?.invoice_number) };
  }
  if (result.kind === 'throttled') return { kind: 'error', message: `Too many orders. Try again in ${describeWait(result.retryAfterSeconds)}.` };
  if (result.kind === 'unavailable') return { kind: 'error', message: 'We could not reach PaxofiCloud. Check your connection and try again.' };
  if (result.kind === 'invalid') return { kind: 'error', message: transferMessage('validation_failed') };
  return { kind: 'error', message: transferMessage(result.kind === 'rejected' ? result.code : null) };
}
