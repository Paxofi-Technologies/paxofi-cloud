import { describeWait, postJson, type ApiResult } from './api';
import { readCart, type CartResult } from './cart';
import { parseSite, parseUsage, type HostingSite, type HostingUsage } from './hostingSite';
import type { Currency } from './money';

/** Choosing a hosting plan (THREAT-MODEL-HOSTING.md HO-7, HO-8). Prices are shown, never sent. */
export type Cycle = 'monthly' | 'annual' | 'biennial' | 'triennial';
export type DomainSource = 'cart' | 'account' | 'outside';

export interface PlanPrice {
  cycle: Cycle;
  ngn: { first: number; renewal: number };
  usd: { first: number; renewal: number };
}

export interface HostingPlan {
  slug: string;
  name: string;
  description: string;
  /** What staff call out, such as popular (HO-98). */
  label: string;
  cycles: PlanPrice[];
}

export interface HostingPlans {
  available: boolean;
  plans: HostingPlan[];
  /** The account's own domains with us. */
  domains: string[];
}

export type ProofState = 'waiting' | 'checking' | 'verified' | 'record_missing' | 'no_answer';

export interface DomainProof {
  domain: string;
  recordName: string;
  recordValue: string;
  state: ProofState;
}

export type ProofResult = { kind: 'ok'; proof: DomainProof } | { kind: 'error'; message: string };

export const CYCLES: readonly Cycle[] = ['monthly', 'annual', 'biennial', 'triennial'];
export const CYCLE_LABELS: Record<Cycle, string> = { monthly: '1 month', annual: '1 year', biennial: '2 years', triennial: '3 years' };
/** "Starter hosting, 1 year"; an unknown period shows the plan alone. */
export const hostingLabel = (plan: string, cycle: string): string => {
  const period = CYCLES.find((c) => c === cycle);
  return period === undefined ? `${plan} hosting` : `${plan} hosting, ${CYCLE_LABELS[period]}`;
};

export const HOSTING_PROBLEMS: Record<string, string> = {
  hosting_unavailable: 'Web hosting is not on sale yet.',
  plan_not_for_sale: 'This plan is no longer sold. Remove it and choose another.',
  invalid_domain: 'Enter a domain such as example.com, without http:// or www.',
  domain_not_allowed: 'Hosting cannot be ordered for this name.',
  domain_not_in_cart: 'The domain for this plan is not in your cart. Add the domain again, or remove the plan.',
  domain_not_yours: 'This domain is not active in your account.',
  domain_unproven: 'We need to see the TXT record again. Check it on the Hosting page, then come back.',
  already_hosted: 'This domain already has hosting with us, or is in an order that is waiting for payment.',
  cart_full: 'Your cart is full. Remove an item to add another.',
};

const rec = (v: unknown): Record<string, unknown> => (typeof v === 'object' && v !== null ? (v as Record<string, unknown>) : {});
const minor = (v: unknown): number | null => (typeof v === 'number' && Number.isSafeInteger(v) && v > 0 ? v : null);
const OFFLINE = 'We could not reach PaxofiCloud. Check your connection and try again.';

function price(v: unknown): { first: number; renewal: number } | null {
  const p = rec(v);
  const first = minor(p.first);
  const renewal = minor(p.renewal);
  return first === null || renewal === null ? null : { first, renewal };
}

export function readPlans(data: unknown): HostingPlans {
  const body = rec(data);
  const plans: HostingPlan[] = [];
  for (const raw of Array.isArray(body.plans) ? body.plans : []) {
    const p = rec(raw);
    if (typeof p.slug !== 'string' || typeof p.name !== 'string') continue;
    const cycles: PlanPrice[] = [];
    for (const row of Array.isArray(p.cycles) ? p.cycles : []) {
      const c = rec(row);
      const cycle = CYCLES.find((x) => x === c.cycle);
      const ngn = price(c.ngn);
      const usd = price(c.usd);
      if (cycle !== undefined && ngn && usd) cycles.push({ cycle, ngn, usd });
    }
    if (cycles.length > 0) plans.push({ slug: p.slug, name: p.name, description: typeof p.description === 'string' ? p.description : '', label: typeof p.label === 'string' ? p.label : 'none', cycles });
  }
  return {
    available: body.available === true,
    plans,
    domains: (Array.isArray(body.domains) ? body.domains : []).filter((d): d is string => typeof d === 'string'),
  };
}

export async function fetchPlans(fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; plans: HostingPlans } | { kind: 'error'; message: string }> {
  try {
    const response = await fetchImpl('/api/v1/hosting/plans', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!response.ok) return { kind: 'error', message: 'The hosting plans could not be loaded. Please try again.' };
    return { kind: 'ok', plans: readPlans(await response.json()) };
  } catch {
    return { kind: 'error', message: OFFLINE };
  }
}

const STATES: readonly ProofState[] = ['waiting', 'checking', 'verified', 'record_missing', 'no_answer'];

function readProof(data: unknown): ProofResult {
  const p = rec(rec(data).proof);
  const r = rec(p.record);
  const state = STATES.find((s) => s === p.state);
  if (typeof p.domain !== 'string' || typeof r.name !== 'string' || typeof r.value !== 'string' || state === undefined) {
    return { kind: 'error', message: 'The domain could not be checked. Please try again.' };
  }
  return { kind: 'ok', proof: { domain: p.domain, recordName: r.name, recordValue: r.value, state } };
}

function refusal(result: Exclude<ApiResult, { kind: 'ok' }>, fallback: string): { kind: 'error'; message: string } {
  if (result.kind === 'throttled') return { kind: 'error', message: `Too many attempts. Try again ${describeWait(result.retryAfterSeconds)}.` };
  if (result.kind === 'unavailable') return { kind: 'error', message: OFFLINE };
  return { kind: 'error', message: (result.kind === 'rejected' ? HOSTING_PROBLEMS[result.code] : undefined) ?? fallback };
}

/** Makes the TXT record for a domain, or asks for a new reading of it. */
export async function proveDomain(domain: string, check: boolean, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ProofResult> {
  const result = await postJson('/api/v1/hosting/domain-proof', { domain, check }, fetchImpl, { 'X-CSRF-Token': csrfToken });
  return result.kind === 'ok' ? readProof(result.data) : refusal(result, 'The domain could not be checked. Please try again.');
}

export async function fetchProof(domain: string, fetchImpl: typeof fetch = fetch): Promise<ProofResult> {
  try {
    const response = await fetchImpl(`/api/v1/hosting/domain-proof?${new URLSearchParams({ domain }).toString()}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!response.ok) return { kind: 'error', message: 'The domain could not be checked. Please try again.' };
    return readProof(await response.json());
  } catch {
    return { kind: 'error', message: OFFLINE };
  }
}

export async function addHostingToCart(line: { plan: string; cycle: Cycle; domain: string; source: DomainSource }, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<CartResult> {
  const result = await postJson('/api/v1/cart/hosting', line, fetchImpl, { 'X-CSRF-Token': csrfToken });
  return result.kind === 'ok' ? { kind: 'ok', cart: readCart(result.data) } : refusal(result, 'The plan could not be added. Please try again.');
}

/** My hosting (THREAT-MODEL-HOSTING.md HO-16, HO-18, HO-33). */
export type HostingApp = 'cpanel' | 'email';

export interface MyHosting {
  /** Null until a server has been chosen for it. */
  id: string | null;
  domain: string;
  plan: string;
  cycle: string;
  state: 'creating' | 'active' | 'suspended' | 'terminated';
  paidUntil: string | null;
  /** A made-up account on a test site: there is no cPanel behind it. */
  simulated: boolean;
  /** Null until the server was read, or when the hosting is not active. */
  usage: HostingUsage | null;
  site: HostingSite | null;
  /** Set when we answer the domain's DNS, so its records can be set here (HO-38). */
  dnsDomainId: string | null;
  /** A change of plan that was confirmed and is not finished (HO-41). */
  change: { plan: string; state: string } | null;
  /** The unpaid renewal invoice (HO-44); prices are before tax. */
  renewal: { invoiceNumber: string; total: number; price: number; lastPrice: number; currency: Currency; paying: boolean } | null;
  /** The paid period is over and the renewal is not paid. */
  overdue: boolean;
  /** False when the customer turned renewal off (HO-56). */
  renews: boolean;
  /** Renewal can be turned off and on until the paid period ends. */
  canChooseRenewal: boolean;
  /** Why it is suspended: not paid, or something only support can settle. */
  stoppedFor: 'unpaid' | 'other' | null;
  /** Why staff stopped it; completes "because ..." (HO-70). */
  stopText: string | null;
  /** When it is suspended if the renewal stays unpaid (HO-72). */
  suspendsOn: string | null;
  /** Set when it has ended and its files are still kept (HO-82, HO-85). */
  closure: HostingClosure | null;
  /** When the files of ended hosting were deleted for good (HO-91). */
  deletedAt: string | null;
}

export interface HostingClosure {
  keptUntil: string;
  /** How far getting it back is: asked for and not paid, not paid in time, or paid and being switched on. */
  comeback: 'invoiced' | 'lapsed' | 'paid' | null;
  payUntil: string | null;
  canAsk: boolean;
}

function parseClosure(v: unknown): HostingClosure | null {
  const c = rec(v);
  if (typeof c.kept_until !== 'string') return null;
  return {
    keptUntil: c.kept_until,
    comeback: c.comeback === 'invoiced' || c.comeback === 'lapsed' || c.comeback === 'paid' ? c.comeback : null,
    payUntil: typeof c.pay_until === 'string' ? c.pay_until : null,
    canAsk: c.can_ask === true,
  };
}

function parseRenewal(v: unknown): MyHosting['renewal'] {
  const r = rec(v);
  if (typeof r.invoice_number !== 'string' || typeof r.total !== 'number' || typeof r.price !== 'number' || typeof r.last_price !== 'number' || (r.currency !== 'NGN' && r.currency !== 'USD')) return null;
  return { invoiceNumber: r.invoice_number, total: r.total, price: r.price, lastPrice: r.last_price, currency: r.currency, paying: r.paying === true };
}

const SERVICE_STATES: readonly MyHosting['state'][] = ['creating', 'active', 'suspended', 'terminated'];

export async function fetchMyHosting(fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; services: MyHosting[] } | { kind: 'error'; message: string }> {
  try {
    const response = await fetchImpl('/api/v1/hosting/services', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!response.ok) return { kind: 'error', message: 'Your hosting could not be loaded. Please try again.' };
    const list = rec(await response.json()).services;
    const services: MyHosting[] = [];
    for (const raw of Array.isArray(list) ? list : []) {
      const s = rec(raw);
      const state = SERVICE_STATES.find((x) => x === s.state);
      if (typeof s.domain !== 'string' || typeof s.plan !== 'string' || state === undefined) continue;
      services.push({
        id: typeof s.id === 'string' ? s.id : null,
        domain: s.domain,
        plan: s.plan,
        cycle: typeof s.cycle === 'string' ? s.cycle : '',
        state,
        paidUntil: typeof s.paid_until === 'string' ? s.paid_until : null,
        simulated: s.simulated === true,
        usage: parseUsage(s.usage),
        site: parseSite(s.site),
        dnsDomainId: typeof s.dns_domain_id === 'string' ? s.dns_domain_id : null,
        change: typeof rec(s.change).plan === 'string' ? { plan: String(rec(s.change).plan), state: String(rec(s.change).state) } : null,
        renewal: parseRenewal(s.renewal),
        overdue: s.overdue === true,
        renews: s.renews !== false,
        canChooseRenewal: s.can_choose_renewal === true,
        stoppedFor: s.stopped_for === 'unpaid' || s.stopped_for === 'other' ? s.stopped_for : null,
        stopText: typeof s.stop_text === 'string' ? s.stop_text : null,
        suspendsOn: typeof s.suspends_on === 'string' ? s.suspends_on : null,
        closure: parseClosure(s.closure),
        deletedAt: typeof s.deleted_at === 'string' ? s.deleted_at : null,
      });
    }
    return { kind: 'ok', services };
  } catch {
    return { kind: 'error', message: OFFLINE };
  }
}

const RENEWAL_PROBLEMS: Record<string, string> = {
  service_not_found: 'This hosting is no longer in your account. Refresh the page.',
  not_permitted: 'Your role in this account cannot change this. Ask an owner or admin.',
  renewal_payment_pending: 'A payment for the renewal is being processed, so renewal cannot be turned off now. Try again when it has finished.',
  plan_change_busy: 'This hosting is being updated. Please try again in a minute.',
  period_over: 'The paid period is already over. Refresh the page.',
};

/** HO-56: whether the hosting renews when the paid period ends. */
export async function chooseHostingRenewal(serviceId: string, renew: boolean, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok' } | { kind: 'error'; message: string }> {
  const result = await postJson('/api/v1/hosting/renewal', { service_id: serviceId, renew }, fetchImpl, { 'X-CSRF-Token': csrfToken });
  if (result.kind === 'ok') return { kind: 'ok' };
  const { message } = refusal(result, 'This could not be changed. Please try again.');
  return { kind: 'error', message: (result.kind === 'rejected' ? RENEWAL_PROBLEMS[result.code] : undefined) ?? message };
}

/** What getting ended hosting back costs (HO-85). */
export interface ComebackQuote {
  plan: string;
  cycle: string;
  price: number;
  tax: number;
  total: number;
  currency: Currency;
  payDays: number;
}

const COMEBACK_PROBLEMS: Record<string, string> = {
  service_not_found: 'This hosting is no longer in your account. Refresh the page.',
  not_permitted: 'Your role in this account cannot pay for this. Ask an owner or billing member.',
  period_over: 'This hosting can no longer be brought back here. Contact support as soon as you can.',
  plan_change_unavailable: 'We cannot work out the price now. Contact support and quote the domain name.',
  price_changed: 'The price has changed. Close this window and open it again to see the new price.',
  plan_change_busy: 'This hosting is being updated. Please try again in a minute.',
};
const NO_PRICE = 'The price could not be loaded. Please try again.';

export async function fetchComeback(serviceId: string, fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; quote: ComebackQuote } | { kind: 'error'; message: string }> {
  try {
    const response = await fetchImpl(`/api/v1/hosting/comeback?${new URLSearchParams({ service_id: serviceId }).toString()}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
    const q = rec(await response.json());
    if (!response.ok) return { kind: 'error', message: (typeof q.code === 'string' ? COMEBACK_PROBLEMS[q.code] : undefined) ?? NO_PRICE };
    const [price, total] = [minor(q.price), minor(q.total)];
    if (typeof q.plan !== 'string' || typeof q.cycle !== 'string' || price === null || total === null || typeof q.tax !== 'number' || typeof q.pay_days !== 'number' || (q.currency !== 'NGN' && q.currency !== 'USD')) {
      return { kind: 'error', message: NO_PRICE };
    }
    return { kind: 'ok', quote: { plan: q.plan, cycle: q.cycle, price, tax: q.tax, total, currency: q.currency, payDays: q.pay_days } };
  } catch {
    return { kind: 'error', message: OFFLINE };
  }
}

/** Makes the invoice. The total is what the customer was shown; the server refuses when it is not the price any more. */
export async function askComeback(serviceId: string, total: number, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok' } | { kind: 'error'; message: string }> {
  const result = await postJson('/api/v1/hosting/comeback', { service_id: serviceId, total }, fetchImpl, { 'X-CSRF-Token': csrfToken });
  if (result.kind === 'ok') return { kind: 'ok' };
  const { message } = refusal(result, 'The invoice could not be made. Please try again.');
  return { kind: 'error', message: (result.kind === 'rejected' ? COMEBACK_PROBLEMS[result.code] : undefined) ?? message };
}

const OPEN_PROBLEMS: Record<string, string> = {
  service_not_found: 'This hosting is no longer in your account. Refresh the page.',
  service_not_active: 'This hosting is not active now, so it cannot be opened.',
};
const OPEN_FAILED = 'The hosting server did not answer. Please try again in a minute.';

/**
 * Asks for a one-time link and waits for it. The key that opens the sealed
 * link stays in this function: it is never stored or put in an address.
 */
export async function openHosting(
  serviceId: string,
  app: HostingApp,
  csrfToken: string,
  fetchImpl: typeof fetch = fetch,
  pollMs = 1000,
): Promise<{ kind: 'ok'; url: string } | { kind: 'error'; message: string }> {
  const headers = { 'X-CSRF-Token': csrfToken };
  const failed = (r: Exclude<ApiResult, { kind: 'ok' }>): { kind: 'error'; message: string } => {
    const { message } = refusal(r, OPEN_FAILED);
    return { kind: 'error', message: (r.kind === 'rejected' ? OPEN_PROBLEMS[r.code] : undefined) ?? message };
  };
  const asked = await postJson('/api/v1/hosting/open', { service_id: serviceId, app }, fetchImpl, headers);
  if (asked.kind !== 'ok') return failed(asked);
  const { request, key } = rec(asked.data);
  if (typeof request !== 'string' || typeof key !== 'string') return { kind: 'error', message: OPEN_FAILED };
  for (let tries = 0; tries < 45; tries++) {
    await new Promise((resolve) => setTimeout(resolve, pollMs));
    const result = await postJson('/api/v1/hosting/open/result', { request, key }, fetchImpl, headers);
    if (result.kind !== 'ok') return failed(result);
    const { state, url, code } = rec(result.data);
    if (state === 'waiting') continue;
    if (state === 'ready' && typeof url === 'string' && url.startsWith('https://')) return { kind: 'ok', url };
    return { kind: 'error', message: (typeof code === 'string' ? OPEN_PROBLEMS[code] : undefined) ?? OPEN_FAILED };
  }
  return { kind: 'error', message: OPEN_FAILED };
}
