import { describeWait, postJson } from './api';
import type { Currency } from './money';

/** Paying hosting renewals from account credit (THREAT-MODEL-HOSTING.md HO-46). The server decides when it is tried and whether the credit covers it. */
export interface HostingCredit {
  credit: { amount: number; currency: Currency; onHold: boolean } | null;
  termsVersion: string;
  services: Readonly<Record<string, { enabled: boolean; lastOutcome: string | null }>>;
}

const rec = (v: unknown): Record<string, unknown> => (typeof v === 'object' && v !== null ? (v as Record<string, unknown>) : {});

/** Null when it cannot be read; the page then shows no control for it. */
export async function fetchHostingCredit(fetchImpl: typeof fetch = fetch): Promise<HostingCredit | null> {
  try {
    const response = await fetchImpl('/api/v1/hosting/renewal-credit', { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
    if (!response.ok) return null;
    const body = rec(await response.json());
    if (typeof body.terms_version !== 'string' || !Array.isArray(body.services)) return null;
    const { amount, currency, on_hold: onHold } = rec(body.credit);
    const services: Record<string, { enabled: boolean; lastOutcome: string | null }> = {};
    for (const raw of body.services) {
      const s = rec(raw);
      if (typeof s.service_id === 'string') services[s.service_id] = { enabled: s.enabled === true, lastOutcome: typeof s.last_outcome === 'string' ? s.last_outcome : null };
    }
    return {
      credit: typeof amount === 'number' && Number.isSafeInteger(amount) && amount >= 0 && (currency === 'NGN' || currency === 'USD') ? { amount, currency, onHold: onHold === true } : null,
      termsVersion: body.terms_version,
      services,
    };
  } catch {
    return null;
  }
}

const PROBLEMS: Record<string, string> = {
  service_not_found: 'This hosting is no longer in your account. Refresh the page.',
  not_permitted: 'Your role in this account cannot spend account credit.',
  terms_not_accepted: 'Please accept the Terms of Service.',
  renewal_off: 'Renewal is turned off for this hosting. Turn it on first.',
};

export async function changeHostingCredit(serviceId: string, enabled: boolean, acceptTerms: boolean, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok' } | { kind: 'error'; message: string }> {
  const body = enabled ? { service_id: serviceId, enabled, accept_terms: acceptTerms } : { service_id: serviceId, enabled };
  const result = await postJson('/api/v1/hosting/renewal-credit', body, fetchImpl, { 'X-CSRF-Token': csrfToken });
  if (result.kind === 'ok') return { kind: 'ok' };
  if (result.kind === 'throttled') return { kind: 'error', message: `Too many changes. Try again ${describeWait(result.retryAfterSeconds)}.` };
  if (result.kind === 'unavailable') return { kind: 'error', message: 'We could not reach PaxofiCloud. Check your connection and try again.' };
  return { kind: 'error', message: (result.kind === 'rejected' ? PROBLEMS[result.code] : undefined) ?? 'This could not be changed. Please try again.' };
}

/** What the last try did, while the renewal is unpaid. */
export const CREDIT_OUTCOMES: Record<string, string> = {
  insufficient_credit: 'Your credit did not cover the invoice. We try again every day, or you can pay it in Billing.',
  consent_lapsed: 'The person who turned this on can no longer pay for this account. Turn it off and on again.',
  failed: 'It did not work today. We try again tomorrow, or you can pay in Billing.',
};
