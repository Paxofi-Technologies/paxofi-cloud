import { describeWait, postJson } from './api';
import { hostingLabel } from './hosting';
import type { Currency } from './money';

/** Checkout and orders (THREAT-MODEL-COMMERCE.md CD-23…CD-26). Only server figures are shown; nothing here sends a price. */
export type LineStatus = 'checking' | 'available' | 'taken' | 'unknown' | 'premium' | 'try_later' | 'not_for_sale';

export interface ReviewLine {
  domain: string;
  status: LineStatus;
  price: number | null;
  tax: number | null;
  total: number | null;
  renewalPrice: number | null;
  /** PV-104: the registrar gives free WHOIS privacy for this line and staff have not switched it off. */
  privacyOffered: boolean;
  /** PV-112: private by the .ng registry; there is nothing to choose. */
  privacyByRegistry: boolean;
}

/** A hosting plan in the order (THREAT-MODEL-HOSTING.md HO-7); `problem` stops the order. */
export interface ReviewHosting {
  domain: string;
  plan: string;
  cycle: string;
  problem: string | null;
  price: number;
  renewalPrice: number;
}

export interface Review {
  id: string;
  status: 'pending' | 'ready';
  currency: Currency;
  lines: ReviewLine[];
  hosting: ReviewHosting[];
  subtotal: number;
  tax: { name: string; rateBp: number; amount: number };
  total: number;
  blocked: boolean;
  confirmBillingCountry: boolean;
  billingCountry: string;
  termsVersion: string;
  expiresAt: string;
}

export interface OrderLine {
  domain: string;
  years: number;
  price: number;
  tax: number;
  total: number;
  renewalPrice: number;
  /** PV-109: what the domain is registered with. Anything but `public` reads as private (PV-102). */
  whoisPrivacy: 'private' | 'public';
  /** HO-7: the plan and period of a hosting line; null for a domain. */
  hosting: { plan: string; cycle: string; change: boolean; renew: boolean } | null;
}

export interface Order {
  id: string;
  number: string;
  status: string;
  currency: Currency;
  subtotal: number;
  tax: number;
  total: number;
  taxName: string;
  taxRateBp: number;
  placedAt: string;
  invoiceNumber: string;
  invoiceStatus: string;
  lines: OrderLine[];
  /** PV-66: staging's simulated registrar handled at least one line; no real domain was registered. */
  simulated: boolean;
}

export type ReviewResult = { kind: 'ok'; review: Review } | { kind: 'error'; code: string; message: string };
export type PlaceResult = { kind: 'ok'; orderId: string; orderNumber: string; invoiceNumber: string } | { kind: 'error'; code: string; message: string };

const STATUSES: readonly LineStatus[] = ['checking', 'available', 'taken', 'unknown', 'premium', 'try_later', 'not_for_sale'];
const int = (v: unknown): number | null => (typeof v === 'number' && Number.isSafeInteger(v) ? v : null);
const str = (v: unknown): string => (typeof v === 'string' ? v : '');
const rec = (v: unknown): Record<string, unknown> => (typeof v === 'object' && v !== null ? (v as Record<string, unknown>) : {});

export function readReview(data: unknown): Review | null {
  const b = rec(data);
  const tax = rec(b.tax);
  if (typeof b.id !== 'string' || !/^[a-f0-9]{32}$/.test(b.id) || (b.currency !== 'NGN' && b.currency !== 'USD')) return null;
  return {
    id: b.id,
    status: b.status === 'ready' ? 'ready' : 'pending',
    currency: b.currency,
    lines: (Array.isArray(b.lines) ? b.lines : []).map((raw) => {
      const l = rec(raw);
      const status = STATUSES.includes(l.status as LineStatus) ? (l.status as LineStatus) : 'unknown';
      return {
        domain: str(l.domain),
        status,
        price: int(l.price),
        tax: int(l.tax),
        total: int(l.total),
        renewalPrice: int(l.renewal_price),
        privacyOffered: l.privacy_offered === true,
        privacyByRegistry: l.privacy_by_registry === true,
      };
    }),
    hosting: (Array.isArray(b.hosting) ? b.hosting : []).map((raw) => {
      const h = rec(raw);
      return { domain: str(h.domain), plan: str(h.plan), cycle: str(h.cycle), problem: typeof h.problem === 'string' ? h.problem : null, price: int(h.price) ?? 0, renewalPrice: int(h.renewal_price) ?? 0 };
    }),
    subtotal: int(b.subtotal) ?? 0,
    tax: { name: str(tax.name), rateBp: int(tax.rate_bp) ?? 0, amount: int(tax.amount) ?? 0 },
    total: int(b.total) ?? 0,
    blocked: b.blocked === true,
    confirmBillingCountry: b.confirm_billing_country === true,
    billingCountry: str(b.billing_country),
    termsVersion: str(b.terms_version),
    expiresAt: str(b.expires_at),
  };
}

export function readOrder(data: unknown): Order | null {
  const o = rec(data);
  if (typeof o.id !== 'string' || !/^[a-f0-9]{32}$/.test(o.id) || (o.currency !== 'NGN' && o.currency !== 'USD')) return null;
  return {
    id: o.id,
    number: str(o.number),
    status: str(o.status),
    currency: o.currency,
    subtotal: int(o.subtotal) ?? 0,
    tax: int(o.tax) ?? 0,
    total: int(o.total) ?? 0,
    taxName: str(o.tax_name),
    taxRateBp: int(o.tax_rate_bp) ?? 0,
    placedAt: str(o.placed_at),
    invoiceNumber: str(o.invoice_number),
    invoiceStatus: str(o.invoice_status),
    lines: (Array.isArray(o.lines) ? o.lines : []).map((raw) => {
      const l = rec(raw);
      const h = rec(l.hosting);
      return {
        domain: str(l.domain),
        years: int(l.years) ?? 1,
        price: int(l.price) ?? 0,
        tax: int(l.tax) ?? 0,
        total: int(l.total) ?? 0,
        renewalPrice: int(l.renewal_price) ?? 0,
        whoisPrivacy: l.whois_privacy === 'public' ? 'public' : 'private',
        hosting: typeof h.plan === 'string' ? { plan: h.plan, cycle: str(h.cycle), change: h.change === true, renew: h.renew === true } : null,
      } satisfies OrderLine;
    }),
    simulated: o.simulated === true,
  };
}

const MESSAGES: Record<string, string> = {
  cart_empty: 'Your cart is empty.',
  cart_too_large: 'An order holds 20 items at most. Remove some from your cart, then review again.',
  billing_details_required: 'Add your billing details first: they go on your invoice and decide your currency and tax.',
  billing_postcode_required: 'Add a postcode to your billing details first: domain registrars need it for every domain.',
  not_account_owner: 'Only the account owner can place orders.',
  review_not_found: 'This checkout has expired. Start again to see current prices.',
  review_pending: 'We are still checking your domains with the registry. One moment.',
  review_blocked: 'Remove the items that cannot be ordered, then review again.',
  contact_consent_required: 'Please agree to sharing the contact details. If you do not see the tick box, reload the page.',
  terms_not_accepted: 'Please accept the Terms of Service.',
  billing_country_confirmation_required: 'Please confirm your billing country.',
  price_changed: 'A price changed since you started. Review your order again to see the new total.',
  idempotency_key_reused: 'This order was already submitted with different details. Start checkout again.',
  checkout_busy: 'Checkout is busy right now. Please try again in a moment.',
  whois_consent_required: 'Please agree to publishing your contact details for the domains without privacy, or keep them private.',
  whois_privacy_unavailable: 'WHOIS privacy is no longer available for one of your domains. Review your order again.',
  whois_choice_invalid: 'Your privacy choices did not match this order. Review your order again.',
};

function failure(result: Awaited<ReturnType<typeof postJson>>): { kind: 'error'; code: string; message: string } {
  if (result.kind === 'throttled') return { kind: 'error', code: 'too_many_requests', message: `Too many attempts. Try again ${describeWait(result.retryAfterSeconds)}.` };
  if (result.kind === 'rejected') return { kind: 'error', code: result.code, message: MESSAGES[result.code] ?? 'Checkout could not continue. Please try again.' };
  if (result.kind === 'unavailable') return { kind: 'error', code: 'unavailable', message: 'We could not reach PaxofiCloud. Check your connection and try again.' };
  return { kind: 'error', code: 'invalid', message: 'Checkout could not continue. Please try again.' };
}

export async function startReview(csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ReviewResult> {
  const result = await postJson('/api/v1/checkout/review', {}, fetchImpl, { 'X-CSRF-Token': csrfToken });
  if (result.kind === 'ok') {
    const review = readReview(result.data);
    return review ? { kind: 'ok', review } : { kind: 'error', code: 'invalid', message: 'Checkout could not continue. Please try again.' };
  }
  return failure(result);
}

export async function fetchReview(id: string, fetchImpl: typeof fetch = fetch): Promise<ReviewResult> {
  try {
    const response = await fetchImpl(`/api/v1/checkout/review?id=${encodeURIComponent(id)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (response.status === 404) return { kind: 'error', code: 'review_not_found', message: MESSAGES.review_not_found ?? '' };
    if (!response.ok) return { kind: 'error', code: `http_${response.status}`, message: 'Checkout could not continue. Please try again.' };
    const review = readReview(await response.json());
    return review ? { kind: 'ok', review } : { kind: 'error', code: 'invalid', message: 'Checkout could not continue. Please try again.' };
  } catch {
    return { kind: 'error', code: 'unavailable', message: 'We could not reach PaxofiCloud. Check your connection and try again.' };
  }
}

export async function placeOrder(
  reviewId: string,
  acceptTerms: boolean,
  /** PV-383: the customer agrees to their contact details going to the registrar and registry. */
  contactConsent: boolean,
  confirmBillingCountry: boolean | null,
  idempotencyKey: string,
  csrfToken: string,
  fetchImpl: typeof fetch = fetch,
  /** PV-103: the domains to register without WHOIS privacy, and the customer's consent to publishing them. */
  whois: { publicDomains: string[]; consent: boolean } = { publicDomains: [], consent: false },
): Promise<PlaceResult> {
  const body: Record<string, unknown> = { review_id: reviewId, accept_terms: acceptTerms, contact_consent: contactConsent };
  if (confirmBillingCountry !== null) body.confirm_billing_country = confirmBillingCountry;
  if (whois.publicDomains.length > 0) {
    body.whois_public = whois.publicDomains;
    body.whois_public_consent = whois.consent;
  }
  const result = await postJson('/api/v1/checkout/orders', body, fetchImpl, { 'X-CSRF-Token': csrfToken, 'Idempotency-Key': idempotencyKey });
  if (result.kind === 'ok') {
    const d = rec(result.data);
    return { kind: 'ok', orderId: str(d.order_id), orderNumber: str(d.order_number), invoiceNumber: str(d.invoice_number) };
  }
  return failure(result);
}

export async function fetchOrders(page = 1, fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; orders: Order[]; hasMore: boolean } | { kind: 'error'; message: string }> {
  try {
    const response = await fetchImpl(`/api/v1/orders?page=${page}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!response.ok) return { kind: 'error', message: 'Your orders could not be loaded. Please try again.' };
    const body = rec(await response.json());
    const orders = (Array.isArray(body.orders) ? body.orders : []).map(readOrder).filter((o): o is Order => o !== null);
    return { kind: 'ok', orders, hasMore: body.has_more === true };
  } catch {
    return { kind: 'error', message: 'We could not reach PaxofiCloud. Check your connection and try again.' };
  }
}

export const CANCEL_ERRORS: Record<string, string> = {
  payment_in_progress: 'A payment for this order is still being processed, so it cannot be cancelled yet. If you did not finish paying, try again later (this can take up to 24 hours).',
  order_not_cancellable: 'This order can no longer be cancelled.',
  order_not_found: 'This order could not be found.',
  not_account_owner: 'Only the account owner can cancel orders.',
};

/** The owner cancels an unpaid order (payments PY-16). The server refuses while a payment is still in progress. */
export async function cancelOrder(csrfToken: string, orderId: string, fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok' } | { kind: 'error'; message: string }> {
  const result = await postJson('/api/v1/orders/cancel', { order_id: orderId }, fetchImpl, { 'X-CSRF-Token': csrfToken });
  if (result.kind === 'ok') return { kind: 'ok' };
  if (result.kind === 'throttled') return { kind: 'error', message: `Too many cancellations. Please wait ${describeWait(result.retryAfterSeconds)} and try again.` };
  if (result.kind === 'unavailable') return { kind: 'error', message: 'We could not reach PaxofiCloud. Check your connection and try again.' };
  return { kind: 'error', message: (result.kind === 'rejected' ? CANCEL_ERRORS[result.code] : undefined) ?? 'The order could not be cancelled. Please try again.' };
}

/** A fresh key per checkout attempt; repeated clicks reuse it, so the server makes one order (CRT-005). */
export function newIdempotencyKey(): string {
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

/** What an order row shows for a line: the domain, or the hosting plan and its domain. */
export const orderItem = (line: OrderLine): string => (line.hosting === null ? line.domain : line.hosting.change ? `Change to ${line.hosting.plan} hosting (${line.domain})` : `${line.hosting.renew ? 'Renewal of ' : ''}${hostingLabel(line.hosting.plan, line.hosting.cycle)} (${line.domain})`);

/** HO-48: a hosting renewal is not cancelled as an order; the server refuses it too. */
export const isHostingRenewal = (order: Order): boolean => order.lines.some((l) => l.hosting?.renew === true);

export const ORDER_STATUS_LABELS: Record<string, string> = {
  pending_payment: 'Awaiting payment',
  paid: 'Paid',
  cancelled: 'Cancelled',
  expired: 'Expired',
  fraud_review: 'Under review',
  fulfilling: 'Setting up',
  fulfilled: 'Complete',
  partially_fulfilled: 'Partly complete',
  failed: 'Failed',
};
