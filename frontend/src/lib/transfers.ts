import { postJson } from './api';

/**
 * Paying into account credit by bank transfer (THREAT-MODEL-PAYMENTS.md §21).
 * The browser only asks; the account, the person and everything sent to
 * Paystack are the server's. The account number is ours to show, never the
 * customer's own bank details.
 */
export interface TransferAccount {
  /** New account numbers can be asked for. */
  enabled: boolean;
  state: 'none' | 'requested' | 'active' | 'failed';
  accountNumber: string | null;
  accountName: string | null;
  bankName: string | null;
  /** The account bills in naira; transfer accounts are naira only. */
  currencyOk: boolean;
}

const rec = (v: unknown): Record<string, unknown> => (typeof v === 'object' && v !== null ? (v as Record<string, unknown>) : {});
const text = (v: unknown): string | null => (typeof v === 'string' && v.length > 0 && v.length <= 120 ? v : null);
const STATES = ['none', 'requested', 'active', 'failed'] as const;

const ERRORS: Record<string, string> = {
  transfer_accounts_off: 'Bank transfer accounts are not available right now. Please try again later.',
  transfer_currency: 'Bank transfer accounts take naira only, and your account is billed in another currency.',
  transfer_account_exists: 'Your account number is already on its way.',
  billing_details_required: 'Save your billing details first, then ask for an account number.',
  email_unconfirmed: 'Confirm your email address first, then ask for an account number.',
  not_account_owner: 'Your role in this account cannot make payments.',
};

/** Null when it could not be read. */
export async function fetchTransferAccount(fetchImpl: typeof fetch = fetch): Promise<TransferAccount | null> {
  try {
    const response = await fetchImpl('/api/v1/credit/transfer-account', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!response.ok) return null;
    const o = rec(await response.json());
    const state = STATES.find((s) => s === o.state);
    if (state === undefined) return null;
    const number = typeof o.account_number === 'string' && /^\d{10}$/.test(o.account_number) ? o.account_number : null;
    // An active account is shown only with a real number.
    if (state === 'active' && number === null) return null;
    return { enabled: o.enabled === true, state, accountNumber: number, accountName: text(o.account_name), bankName: text(o.bank_name), currencyOk: o.currency_ok === true };
  } catch {
    return null;
  }
}

export async function requestTransferAccount(csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok' } | { kind: 'error'; message: string }> {
  const general = 'We could not ask for your account number. Please try again.';
  const result = await postJson('/api/v1/credit/transfer-account', {}, fetchImpl, { 'X-CSRF-Token': csrfToken });
  if (result.kind === 'ok') return { kind: 'ok' };
  if (result.kind === 'throttled') return { kind: 'error', message: 'You have asked several times in the last hour. Please wait an hour, then try again.' };
  if (result.kind === 'rejected') return { kind: 'error', message: ERRORS[result.code] ?? general };
  return { kind: 'error', message: result.kind === 'unavailable' ? 'We could not reach PaxofiCloud. Check your connection and try again.' : general };
}
