import { describeWait, postJson, type ApiResult } from './api';
import { readCart, type CartResult } from './cart';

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
    if (cycles.length > 0) plans.push({ slug: p.slug, name: p.name, description: typeof p.description === 'string' ? p.description : '', cycles });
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
