import { postJson } from './api';
import type { Currency } from './money';
import { isGateway, type Gateway } from './payments';

/**
 * Topping up account credit (THREAT-MODEL-PAYMENTS.md §18). The browser
 * sends the amount the customer chose and a gateway; the currency, the fee,
 * the limits and the account are the server's.
 */
export interface TopUpOptions {
  enabled: boolean;
  currency: Currency;
  credit: number;
  minimum: number;
  /** The most that may be added now; 0 when nothing more may be added. */
  maximum: number;
  gateways: Gateway[];
  /** Per gateway, for the amount asked about; empty without one. */
  fees: Partial<Record<Gateway, { fee: number; total: number }>>;
}

/** Shown wherever credit is on hold (TF-11): the customer sees that it cannot be used and whom to ask, never why. */
export const CREDIT_ON_HOLD = 'Your credit cannot be used right now. Please contact our support team.';

export interface TopUp {
  number: string;
  gateway: string;
  state: string;
  credit: number;
  fee: number;
  /** What went back to the card or bank account it came from. */
  refunded: number;
  currency: Currency;
  createdAt: string;
  paidAt: string | null;
}

const rec = (v: unknown): Record<string, unknown> => (typeof v === 'object' && v !== null ? (v as Record<string, unknown>) : {});
const int = (v: unknown): number => (typeof v === 'number' && Number.isSafeInteger(v) ? v : 0);
const currency = (v: unknown): Currency | null => (v === 'NGN' || v === 'USD' ? v : null);

const ERRORS: Record<string, string> = {
  top_up_off: 'Topping up is not available right now. Please try again later.',
  top_up_amount: 'That amount is outside the limits. Enter another one.',
  credit_on_hold: CREDIT_ON_HOLD,
  credit_limit: 'That would take you over the most credit an account can hold or add in a day. Enter a smaller amount.',
  gateway_unavailable: 'That payment method is not available right now. Choose another one.',
  billing_details_required: 'Save your billing details first, then top up.',
  email_unconfirmed: 'Confirm your email address first, then top up.',
  not_account_owner: 'Your role in this account cannot make payments.',
};

/** Whole or two-decimal amounts as typed ("10,000" or "10000.50") to minor units, without floating point. Null when it is not an amount. */
export function parseAmount(text: string): number | null {
  const match = /^(\d{1,10})(?:\.(\d{1,2}))?$/.exec(text.replace(/[,\s]/g, ''));
  if (!match) return null;
  return Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'));
}

export async function fetchTopUpOptions(amount: number | null, fetchImpl: typeof fetch = fetch): Promise<TopUpOptions | null> {
  try {
    const response = await fetchImpl(`/api/v1/credit/top-ups/options${amount === null ? '' : `?amount=${amount}`}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!response.ok) return null;
    const o = rec(await response.json());
    const code = currency(o.currency);
    if (code === null) return null;
    const gateways = (Array.isArray(o.gateways) ? o.gateways : []).filter((g): g is Gateway => typeof g === 'string' && isGateway(g));
    const fees: TopUpOptions['fees'] = {};
    for (const entry of Array.isArray(o.fees) ? o.fees : []) {
      const f = rec(entry);
      const fee = int(f.fee);
      const total = int(f.total);
      // Only a price that adds up is shown.
      if (amount !== null && gateways.includes(f.gateway as Gateway) && fee >= 0 && total === amount + fee) fees[f.gateway as Gateway] = { fee, total };
    }
    return { enabled: o.enabled === true, currency: code, credit: int(o.credit), minimum: int(o.minimum), maximum: int(o.maximum), gateways, fees };
  } catch {
    return null;
  }
}

export async function startTopUp(
  csrfToken: string,
  amount: number,
  gateway: Gateway,
  idempotencyKey: string,
  fetchImpl: typeof fetch = fetch,
): Promise<{ kind: 'ok'; paymentId: string } | { kind: 'error'; message: string }> {
  const general = 'The payment could not be started. Please try again.';
  const result = await postJson('/api/v1/credit/top-ups', { amount, gateway }, fetchImpl, { 'X-CSRF-Token': csrfToken, 'Idempotency-Key': idempotencyKey });
  if (result.kind === 'ok') {
    const id = rec(result.data).payment_id;
    return typeof id === 'string' ? { kind: 'ok', paymentId: id } : { kind: 'error', message: general };
  }
  if (result.kind === 'throttled') return { kind: 'error', message: 'You have started several top-ups in the last hour. Please wait an hour, then try again.' };
  if (result.kind === 'rejected') return { kind: 'error', message: ERRORS[result.code] ?? general };
  return { kind: 'error', message: result.kind === 'unavailable' ? 'We could not reach PaxofiCloud. Check your connection and try again.' : general };
}

/** What the account added, newest first. Null when it could not be read. */
export async function fetchTopUps(fetchImpl: typeof fetch = fetch): Promise<TopUp[] | null> {
  try {
    const response = await fetchImpl('/api/v1/credit/top-ups', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!response.ok) return null;
    const list = rec(await response.json()).top_ups;
    return (Array.isArray(list) ? list : []).flatMap((entry) => {
      const t = rec(entry);
      const code = currency(t.currency);
      if (typeof t.number !== 'string' || typeof t.state !== 'string' || typeof t.created_at !== 'string' || code === null) return [];
      return [
        {
          number: t.number,
          gateway: typeof t.gateway === 'string' ? t.gateway : '',
          state: t.state,
          credit: int(t.credit),
          fee: int(t.fee),
          refunded: Math.max(0, int(t.refunded)),
          currency: code,
          createdAt: t.created_at,
          paidAt: typeof t.paid_at === 'string' ? t.paid_at : null,
        },
      ];
    });
  } catch {
    return null;
  }
}
