import { describeWait, postJson } from './api';
import type { Currency } from './money';
import type { OwnedDomain } from './myDomains';

/**
 * Renewing a registered domain for one year (THREAT-MODEL-PROVISIONING.md
 * PV-140 to PV-151). The server prices and checks everything; the page shows
 * the state from the two dates, the quote it is given and the server's refusals.
 */
export type RenewalState = 'active' | 'expiring' | 'grace' | 'redemption' | 'expired';

/** PV-148: the same 30 days the server uses for "expiring". */
export const EXPIRING_DAYS = 30;

const DAY_MS = 86_400_000;

type Dates = Pick<OwnedDomain, 'expiresAt' | 'graceEndsAt'> & { redemptionEndsAt?: string };

/** PV-227: the same states as the server's RenewalWindow, from the dates it sends. */
export function renewalState(d: Dates, now: Date = new Date()): RenewalState {
  const expires = Date.parse(d.expiresAt);
  const graceEnds = Date.parse(d.graceEndsAt);
  const redemptionEnds = Date.parse(d.redemptionEndsAt ?? d.graceEndsAt);
  const at = now.getTime();
  if (Number.isNaN(expires)) return 'active';
  if (at >= expires) {
    if (!Number.isNaN(graceEnds) && at < graceEnds) return 'grace';
    return !Number.isNaN(redemptionEnds) && at < redemptionEnds ? 'redemption' : 'expired';
  }
  return expires - at <= EXPIRING_DAYS * DAY_MS ? 'expiring' : 'active';
}

/** PV-228: Renew is offered until the end of grace, unless the registrar does not renew online after expiry. */
export function renewalOffered(d: Dates & Pick<OwnedDomain, 'restore'>, now: Date = new Date()): boolean {
  const state = renewalState(d, now);
  if (state === 'redemption' || state === 'expired') return false;
  return state !== 'grace' || d.restore.renewsAfterExpiry;
}

/** PV-228: a restore can be asked for in redemption, and in grace where online renewal has stopped. */
export function restoreOffered(d: Dates & Pick<OwnedDomain, 'restore'>, now: Date = new Date()): boolean {
  const state = renewalState(d, now);
  return state === 'redemption' || (state === 'grace' && !d.restore.renewsAfterExpiry);
}

/** PV-165, PV-228: name server and privacy changes stop when grace ends. */
export const changesClosed = (d: Dates, now: Date = new Date()): boolean => {
  const state = renewalState(d, now);
  return state === 'redemption' || state === 'expired';
};

/** From this many days before expiry (and in grace) Renew is a button; earlier it is a quiet "Renew early" link. */
export const RENEW_PROMINENT_DAYS = 60;

/** Renewal is pushed only near expiry or in grace; an early renewal stays possible as a link. */
export function renewalProminent(d: Dates, now: Date = new Date()): boolean {
  const state = renewalState(d, now);
  if (state === 'grace' || state === 'expiring') return true;
  if (state === 'redemption' || state === 'expired') return false;
  const expires = Date.parse(d.expiresAt);
  return !Number.isNaN(expires) && expires - now.getTime() <= RENEW_PROMINENT_DAYS * DAY_MS;
}

export const RENEWAL_STATE_LABELS: Readonly<Record<RenewalState, string>> = {
  active: 'Active',
  expiring: 'Expires soon',
  grace: 'Expired: in grace period',
  redemption: 'Expired: can be restored',
  expired: 'No longer registered',
};

export interface RenewalQuote {
  domainId: string;
  domain: string;
  renewable: boolean;
  reason: string | null;
  expiresAt: string;
  newExpiresAt: string;
  currency: Currency;
  termsVersion: string;
  /** Present only when the server could price the renewal. */
  price: { renew: number; graceFee: number; subtotal: number; taxName: string; taxRateBp: number; tax: number; total: number } | null;
}

function obj(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

const int = (v: unknown): number | null => (typeof v === 'number' && Number.isSafeInteger(v) && v >= 0 ? v : null);

export function parseQuote(value: unknown): RenewalQuote | null {
  const r = obj(obj(value)?.renewal);
  if (!r) return null;
  const currency = r.currency === 'NGN' || r.currency === 'USD' ? r.currency : null;
  if (
    typeof r.domain_id !== 'string' ||
    typeof r.domain !== 'string' ||
    typeof r.expires_at !== 'string' ||
    typeof r.new_expires_at !== 'string' ||
    typeof r.terms_version !== 'string' ||
    currency === null
  )
    return null;
  const tax = obj(r.tax);
  const [renew, graceFee, subtotal, taxAmount, total, rate] = [int(r.price), int(r.grace_fee), int(r.subtotal), int(tax?.amount), int(r.total), int(tax?.rate_bp)];
  const price =
    renew !== null && graceFee !== null && subtotal !== null && taxAmount !== null && total !== null && rate !== null && typeof tax?.name === 'string'
      ? { renew, graceFee, subtotal, taxName: tax.name, taxRateBp: rate, tax: taxAmount, total }
      : null;
  return {
    domainId: r.domain_id,
    domain: r.domain,
    renewable: r.renewable === true && price !== null,
    reason: typeof r.reason === 'string' ? r.reason : null,
    expiresAt: r.expires_at,
    newExpiresAt: r.new_expires_at,
    currency,
    termsVersion: r.terms_version,
    price,
  };
}

export const RENEWAL_ERRORS: Readonly<Record<string, string>> = {
  domain_not_found: 'We could not find that domain in your account.',
  not_permitted: 'Your role in this account cannot place orders.',
  billing_details_required: 'Add your billing details first: they go on your invoice and decide your currency and tax.',
  renewal_unavailable: 'Online renewal is not available for this domain yet. Contact support and we will renew it for you.',
  renewal_window_closed: 'This domain is past its grace period and can no longer be renewed online. Contact support.',
  renewal_term_limit: 'This domain is already registered for the longest term the registry allows.',
  renewal_pending: 'A renewal for this domain is already waiting. Pay its invoice in Billing.',
  terms_not_accepted: 'Please accept the Terms of Service.',
  idempotency_key_reused: 'This renewal was already submitted. Refresh the page to see it.',
  renewal_busy: 'We are already placing a renewal for this domain. One moment.',
  contact_support: 'We need to check this domain with its registrar before it can be renewed. Contact support and we will sort it out.',
};

export const renewalMessage = (code: string | null): string => (code !== null ? RENEWAL_ERRORS[code] : undefined) ?? 'We could not renew this domain. Please try again.';

export async function fetchRenewalQuote(
  domainId: string,
  fetchImpl: typeof fetch = fetch,
): Promise<{ kind: 'ok'; quote: RenewalQuote } | { kind: 'error'; message: string }> {
  let response: Response;
  try {
    response = await fetchImpl(`/api/v1/domains/renewal?domain_id=${encodeURIComponent(domainId)}`, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      cache: 'no-store',
    });
  } catch {
    return { kind: 'error', message: 'We could not reach PaxofiCloud. Check your connection and try again.' };
  }
  let data: unknown;
  try {
    data = await response.json();
  } catch {
    data = null;
  }
  if (!response.ok) {
    const code = obj(data)?.code;
    return { kind: 'error', message: renewalMessage(typeof code === 'string' ? code : null) };
  }
  const quote = parseQuote(data);
  return quote ? { kind: 'ok', quote } : { kind: 'error', message: renewalMessage(null) };
}

export type RenewResult = { kind: 'ok'; orderId: string; orderNumber: string; invoiceNumber: string } | { kind: 'error'; message: string };

/** PV-147: one key per dialog, so a second click replays the same order. */
export async function placeRenewal(
  domainId: string,
  acceptTerms: boolean,
  idempotencyKey: string,
  csrfToken: string,
  fetchImpl: typeof fetch = fetch,
): Promise<RenewResult> {
  const result = await postJson('/api/v1/domains/renewal', { domain_id: domainId, accept_terms: acceptTerms }, fetchImpl, {
    'X-CSRF-Token': csrfToken,
    'Idempotency-Key': idempotencyKey,
  });
  if (result.kind === 'ok') {
    const d = obj(result.data);
    const str = (v: unknown): string => (typeof v === 'string' ? v : '');
    return { kind: 'ok', orderId: str(d?.order_id), orderNumber: str(d?.order_number), invoiceNumber: str(d?.invoice_number) };
  }
  if (result.kind === 'throttled') return { kind: 'error', message: `Too many orders. Try again in ${describeWait(result.retryAfterSeconds)}.` };
  if (result.kind === 'unavailable') return { kind: 'error', message: 'We could not reach PaxofiCloud. Check your connection and try again.' };
  return { kind: 'error', message: renewalMessage(result.kind === 'rejected' ? result.code : null) };
}
