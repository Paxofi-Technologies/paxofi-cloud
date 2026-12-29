import { postJson, type ApiResult } from './api';
import { stepUpBody, type StepUp } from './sessions';

/**
 * A domain's lock and transfer out (THREAT-MODEL-PROVISIONING.md §4.33,
 * PV-273 to PV-285). The page never receives the transfer code: it is
 * emailed to the account owner. Unlocking and asking for the code need the
 * member's password (and code) again; locking does not.
 */
export type LockState = 'locked' | 'unlocked' | 'unknown';

export interface TransferOutInfo {
  domainId: string;
  domain: string;
  available: boolean;
  lock: LockState;
  lockChangedAt: string | null;
  pendingLock: 'lock' | 'unlock' | null;
  codePending: boolean;
  codeEmailsLeft: number;
  relockAt: string | null;
  transferPending: boolean;
  transferStartedAt: string | null;
}

function obj(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

const str = (v: unknown): string | null => (typeof v === 'string' ? v : null);

export function parseTransferOut(value: unknown): TransferOutInfo | null {
  const t = obj(obj(value)?.transfer_out);
  if (!t || typeof t.domain_id !== 'string' || typeof t.domain !== 'string') return null;
  const lock: LockState = t.lock === 'locked' || t.lock === 'unlocked' ? t.lock : 'unknown';
  const left = typeof t.code_emails_left === 'number' && Number.isSafeInteger(t.code_emails_left) && t.code_emails_left >= 0 ? t.code_emails_left : 0;
  return {
    domainId: t.domain_id,
    domain: t.domain,
    available: t.available === true,
    lock,
    lockChangedAt: str(t.lock_changed_at),
    pendingLock: t.pending_lock === 'lock' || t.pending_lock === 'unlock' ? t.pending_lock : null,
    codePending: t.code_pending === true,
    codeEmailsLeft: left,
    relockAt: str(t.relock_at),
    transferPending: t.transfer_out === 'pending',
    transferStartedAt: str(t.transfer_started_at),
  };
}

export async function fetchTransferOut(domainId: string, fetchImpl: typeof fetch = fetch): Promise<TransferOutInfo | null> {
  try {
    const response = await fetchImpl(`/api/v1/domains/transfer-out?domain_id=${encodeURIComponent(domainId)}`, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      cache: 'no-store',
    });
    return response.ok ? parseTransferOut(await response.json()) : null;
  } catch {
    return null;
  }
}

/** PV-273: locking sends no password; unlocking sends the step-up. */
export const setDomainLock = (domainId: string, locked: boolean, proof: StepUp | null, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/domains/lock', { domain_id: domainId, locked, ...(proof ? stepUpBody(proof) : {}) }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const requestTransferCode = (domainId: string, proof: StepUp, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/domains/transfer-code', { domain_id: domainId, ...stepUpBody(proof) }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const LOCK_LABELS: Readonly<Record<LockState, string>> = {
  locked: 'Locked',
  unlocked: 'Unlocked',
  unknown: 'Being locked',
};

export const TRANSFER_OUT_ERRORS: Readonly<Record<string, string>> = {
  transfer_out_pending: 'A request for this domain is already waiting. Please wait a few minutes for it to finish.',
  lock_unchanged: 'The domain is already in that state.',
  transfer_out_unavailable: 'Transfer out is handled by our support team for this domain. Contact support and we will help.',
  too_many_requests: 'You have reached today’s limit for this domain. Please try again tomorrow.',
  domain_not_found: 'We could not find that domain in your account.',
  contact_support: 'We need to check this domain with its registrar before it can be unlocked or moved. Contact support and we will sort it out.',
  domain_suspended: 'This domain is suspended after an abuse report, so it cannot be unlocked or moved. You can still lock it. Contact support and quote the domain name.',
  recently_linked: 'This domain was added to your account in the last 7 days. To keep it safe, unlocking and transfer codes are paused until then.',
  mfa_unavailable: 'We cannot check your verification code right now. Please try again later.',
  recent_email_change: 'The account owner’s sign-in email changed in the last 48 hours. For safety, unlocking and transfer codes are paused until then.',
  recent_sign_in_recovery: 'Support turned off two-step verification for the account owner in the last 48 hours. For safety, unlocking and transfer codes are paused until then.',
  two_step_required: 'To keep your domain safe, turn on two-step verification under Security before you unlock a domain or get its transfer code.',
};
