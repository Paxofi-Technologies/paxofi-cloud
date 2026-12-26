import { describeWait, postJson, type ApiResult } from './api';
import type { Currency } from './money';

/** Changing a hosting plan (THREAT-MODEL-HOSTING.md HO-40 to HO-43). The server works out every amount. */
export interface PlanOption {
  plan: string;
  name: string;
  description: string;
  /** The plan's price for a whole period, before tax. */
  price: number;
  /** To pay now, tax included; 0 when nothing is due. */
  pay: number;
  tax: number;
  /** Goes to account credit, tax included. */
  credit: number;
}

export type ChangeState = 'checking' | 'fits' | 'refused' | 'ordered' | 'applying' | 'crediting' | 'done' | 'failed';

export interface PlanChange {
  id: string;
  plan: string;
  state: ChangeState;
  code: string | null;
  invoiceNumber: string | null;
  credit: { amount: number; waiting: boolean } | null;
  quote: { pay: number; tax: number; credit: number } | null;
}

export interface PlanOptions {
  plan: string;
  currency: Currency;
  paidUntil: string;
  daysLeft: number;
  problem: string | null;
  plans: PlanOption[];
  termsVersion: string;
  change: PlanChange | null;
}

type Failure = { kind: 'error'; message: string };

const STATES: readonly ChangeState[] = ['checking', 'fits', 'refused', 'ordered', 'applying', 'crediting', 'done', 'failed'];
const FAILED = 'The plan could not be changed. Please try again.';
const OFFLINE = 'We could not reach PaxofiCloud. Check your connection and try again.';

export const CHANGE_PROBLEMS: Record<string, string> = {
  service_not_found: 'This hosting is no longer in your account. Refresh the page.',
  not_permitted: 'Your role in this account cannot place orders. Ask the owner.',
  plan_change_unavailable: 'This hosting cannot move to that plan now. Contact support if you need it changed.',
  term_ending: 'This hosting is within 7 days of the end of its paid period, so its plan cannot be changed now.',
  renewal_paid: 'The next period is already paid, so the plan can be changed once that period starts.',
  renewal_payment_pending: 'A payment for the renewal of this hosting is still being processed. Try again when it is finished (this can take up to 24 hours).',
  plan_change_pending: 'Another change of plan is under way for this hosting.',
  plan_change_not_ready: 'This check has run out. Choose the plan again.',
  price_changed: 'The amount has changed since you opened this window. Look at the new amount and confirm again.',
  terms_not_accepted: 'Please accept the Terms of Service.',
  plan_change_busy: 'We are already changing this plan. One moment.',
  // Why the worker said no.
  over_disk: 'Your files, mail and databases take more space than that plan has. Delete what you no longer need, then try again.',
  over_traffic: 'Your website has used more traffic this month than that plan includes.',
  over_mailboxes: 'You have more mailboxes than that plan includes. Delete some, then try again.',
  over_websites: 'You have more websites than that plan includes. Remove the extra domains in cPanel, then try again.',
  over_databases: 'You have more databases than that plan includes. Delete some, then try again.',
  server_unreachable: 'The hosting server did not answer, so we could not check your usage. Please try again in a few minutes.',
  service_not_active: 'This hosting is not active, so its plan cannot be changed.',
};

export const changeProblem = (code: string | null): string => (code === null ? undefined : CHANGE_PROBLEMS[code]) ?? FAILED;

const rec = (v: unknown): Record<string, unknown> => (typeof v === 'object' && v !== null ? (v as Record<string, unknown>) : {});
const amount = (v: unknown): number | null => (typeof v === 'number' && Number.isSafeInteger(v) && v >= 0 ? v : null);
const text = (v: unknown): string | null => (typeof v === 'string' ? v : null);

function readChange(v: unknown): PlanChange | null {
  const c = rec(v);
  const state = STATES.find((s) => s === c.state);
  if (typeof c.id !== 'string' || typeof c.plan !== 'string' || state === undefined) return null;
  const q = rec(c.quote);
  const [pay, tax, credit, given] = [amount(q.pay), amount(q.tax), amount(q.credit), amount(rec(c.credit).amount)];
  const quote = pay === null || tax === null || credit === null ? null : { pay, tax, credit };
  if (state === 'fits' && quote === null) return null;
  return { id: c.id, plan: c.plan, state, code: text(c.code), invoiceNumber: text(c.invoice_number), credit: given === null ? null : { amount: given, waiting: rec(c.credit).waiting === true }, quote };
}

export function readOptions(data: unknown): PlanOptions | null {
  const d = rec(data);
  const currency = d.currency === 'NGN' || d.currency === 'USD' ? d.currency : null;
  if (typeof d.plan !== 'string' || currency === null || typeof d.paid_until !== 'string') return null;
  const plans: PlanOption[] = [];
  for (const raw of Array.isArray(d.plans) ? d.plans : []) {
    const p = rec(raw);
    const [price, pay, tax, credit] = [amount(p.price), amount(p.pay), amount(p.tax), amount(p.credit)];
    if (typeof p.plan === 'string' && typeof p.name === 'string' && price !== null && pay !== null && tax !== null && credit !== null) {
      plans.push({ plan: p.plan, name: p.name, description: text(p.description) ?? '', price, pay, tax, credit });
    }
  }
  return { plan: d.plan, currency, paidUntil: d.paid_until, daysLeft: amount(d.days_left) ?? 0, problem: text(d.problem), plans, termsVersion: text(d.terms_version) ?? '', change: readChange(d.change) };
}

export async function fetchPlanOptions(serviceId: string, fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; options: PlanOptions } | Failure> {
  try {
    const response = await fetchImpl(`/api/v1/hosting/change?${new URLSearchParams({ service_id: serviceId }).toString()}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
    const options = response.ok ? readOptions(await response.json()) : null;
    return options === null ? { kind: 'error', message: 'The plans could not be loaded. Please try again.' } : { kind: 'ok', options };
  } catch {
    return { kind: 'error', message: OFFLINE };
  }
}

const refusal = (r: Exclude<ApiResult, { kind: 'ok' }>): Failure => {
  if (r.kind === 'throttled') return { kind: 'error', message: `Too many attempts. Try again ${describeWait(r.retryAfterSeconds)}.` };
  return { kind: 'error', message: r.kind === 'rejected' ? changeProblem(r.code) : OFFLINE };
};

/** Asks whether what the account uses fits the plan; the answer arrives with the next fetchPlanOptions(). */
export async function askForPlan(serviceId: string, plan: string, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok' } | Failure> {
  const r = await postJson('/api/v1/hosting/change', { service_id: serviceId, plan }, fetchImpl, { 'X-CSRF-Token': csrfToken });
  return r.kind === 'ok' ? { kind: 'ok' } : refusal(r);
}

/** Sends back the amounts that were shown, so the server refuses if they have changed. */
export async function confirmPlan(serviceId: string, change: PlanChange, acceptTerms: boolean, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok' } | Failure> {
  const r = await postJson(
    '/api/v1/hosting/change/confirm',
    { service_id: serviceId, change: change.id, pay: change.quote?.pay ?? 0, credit: change.quote?.credit ?? 0, accept_terms: acceptTerms },
    fetchImpl,
    { 'X-CSRF-Token': csrfToken },
  );
  return r.kind === 'ok' ? { kind: 'ok' } : refusal(r);
}
