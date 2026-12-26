import { describeWait, postJson } from './api';
import type { Currency } from './money';

/**
 * Auto-renew from account credit (THREAT-MODEL-PROVISIONING.md PV-235 to
 * PV-246). The server decides everything: whether a domain is offered auto-renew,
 * when it runs, and whether the credit covers it. The page shows the state it
 * is given and asks for the terms when the customer turns it on (PV-236).
 */
export type AutoRenewOutcome = 'renewed' | 'insufficient_credit' | 'consent_lapsed' | 'not_renewable' | 'failed';

export interface DomainAutoRenew {
  domainId: string;
  enabled: boolean;
  /** Whether the domain can be set to renew by itself (PV-241); turning it off is always allowed. */
  offered: boolean;
  lastOutcome: AutoRenewOutcome | null;
  lastOrderNumber: string | null;
  lastRunAt: string | null;
}

export interface AutoRenewView {
  /** The credit in minor units, and whether staff have put it on hold; null until billing details are saved. */
  credit: { amount: number; currency: Currency; onHold: boolean } | null;
  termsVersion: string;
  domains: Readonly<Record<string, DomainAutoRenew>>;
}

/** PV-243: the exact line the customer reads before turning it on. */
export const AUTO_RENEW_TEXT =
  'We renew this domain 30 days before it expires, using your account credit. If your credit is too low we email you and you renew it yourself.';

const OUTCOMES: readonly AutoRenewOutcome[] = ['renewed', 'insufficient_credit', 'consent_lapsed', 'not_renewable', 'failed'];

function obj(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

const str = (v: unknown): string | null => (typeof v === 'string' && v !== '' ? v : null);

export function parseAutoRenew(value: unknown): AutoRenewView | null {
  const view = obj(obj(value)?.auto_renew);
  if (!view || typeof view.terms_version !== 'string' || !Array.isArray(view.domains)) return null;
  const credit = obj(view.credit);
  const amount = credit?.amount;
  const currency = credit?.currency === 'NGN' || credit?.currency === 'USD' ? credit.currency : null;
  const domains: Record<string, DomainAutoRenew> = {};
  for (const row of view.domains) {
    const d = obj(row);
    if (!d || typeof d.domain_id !== 'string' || typeof d.enabled !== 'boolean' || typeof d.offered !== 'boolean') continue;
    const outcome = OUTCOMES.find((o) => o === d.last_outcome) ?? null;
    domains[d.domain_id] = {
      domainId: d.domain_id,
      enabled: d.enabled,
      offered: d.offered,
      lastOutcome: outcome,
      lastOrderNumber: str(d.last_order_number),
      lastRunAt: str(d.last_run_at),
    };
  }
  return {
    credit: typeof amount === 'number' && Number.isSafeInteger(amount) && amount >= 0 && currency !== null ? { amount, currency, onHold: credit?.on_hold === true } : null,
    termsVersion: view.terms_version,
    domains,
  };
}

/** Null when the state cannot be read; the page then shows no auto-renew controls. */
export async function fetchAutoRenew(fetchImpl: typeof fetch = fetch): Promise<AutoRenewView | null> {
  let response: Response;
  try {
    response = await fetchImpl('/api/v1/domains/auto-renew?page=1', {
      method: 'GET',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      cache: 'no-store',
    });
  } catch {
    return null;
  }
  if (!response.ok) return null;
  try {
    return parseAutoRenew(await response.json());
  } catch {
    return null;
  }
}

export const AUTO_RENEW_ERRORS: Readonly<Record<string, string>> = {
  domain_not_found: 'We could not find that domain in your account.',
  not_permitted: 'Your role in this account cannot spend account credit.',
  terms_not_accepted: 'Please accept the Terms of Service.',
  auto_renew_unavailable: 'Auto-renew is not available for this domain. You can still renew it yourself.',
};

export type AutoRenewChange = { kind: 'ok'; enabled: boolean } | { kind: 'error'; message: string };

/** PV-236: turning it on sends the terms; turning it off needs nothing more. */
export async function changeAutoRenew(
  domainId: string,
  enabled: boolean,
  acceptTerms: boolean,
  csrfToken: string,
  fetchImpl: typeof fetch = fetch,
): Promise<AutoRenewChange> {
  const body = enabled ? { domain_id: domainId, enabled, accept_terms: acceptTerms } : { domain_id: domainId, enabled };
  const result = await postJson('/api/v1/domains/auto-renew', body, fetchImpl, {
    'X-CSRF-Token': csrfToken,
  });
  if (result.kind === 'ok') {
    const d = obj(result.data);
    return {
      kind: 'ok',
      enabled: typeof d?.enabled === 'boolean' ? d.enabled : enabled,
    };
  }
  if (result.kind === 'throttled')
    return {
      kind: 'error',
      message: `Too many changes. Try again in ${describeWait(result.retryAfterSeconds)}.`,
    };
  if (result.kind === 'unavailable')
    return {
      kind: 'error',
      message: 'We could not reach PaxofiCloud. Check your connection and try again.',
    };
  const code = result.kind === 'rejected' ? result.code : null;
  return {
    kind: 'error',
    message: (code !== null ? AUTO_RENEW_ERRORS[code] : undefined) ?? 'We could not change auto-renew. Please try again.',
  };
}

/** The line under the switch about the latest run for the current term. */
export function lastRunText(d: DomainAutoRenew): string | null {
  switch (d.lastOutcome) {
    case 'renewed':
      return d.lastOrderNumber ? `Renewed from your credit (order ${d.lastOrderNumber}).` : 'Renewed from your credit.';
    case 'insufficient_credit':
      return 'Your credit was too low to renew it. Add credit or renew it yourself.';
    case 'consent_lapsed':
      return 'Not renewed: the person who turned this on can no longer pay from credit. Turn it on again.';
    case 'not_renewable':
      return 'This domain cannot be renewed automatically right now. Renew it yourself.';
    case 'failed':
      return 'We could not renew it today. We will try again tomorrow.';
    default:
      return null;
  }
}
