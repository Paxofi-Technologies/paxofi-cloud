import { postJson, type ApiResult } from './api';

/**
 * The customer's side of a support-led two-step reset (SRS IAM-013;
 * THREAT-MODEL-IDENTITY §6.35). The cancel link carries its token in the URL
 * fragment and is sent only when the customer presses the button (T-25).
 */
export const cancelMfaResetByLink = (token: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/auth/mfa-reset/cancel', { token }, fetchImpl);

export const cancelMfaReset = (csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/account/mfa/reset/cancel', {}, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** When a reset that support scheduled takes effect, or null when there is none (or it cannot be read). */
export async function mfaResetScheduledFor(fetchImpl: typeof fetch = fetch): Promise<string | null> {
  try {
    const response = await fetchImpl('/api/v1/account/mfa/reset', { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
    if (!response.ok) return null;
    const data = (await response.json()) as Record<string, unknown>;
    return typeof data.reset_scheduled_for === 'string' ? data.reset_scheduled_for : null;
  } catch {
    return null;
  }
}

/** Plain-language text for a refused cancel. */
export function mfaResetProblem(result: ApiResult): string {
  switch (result.kind) {
    case 'throttled':
      return 'Too many attempts. Please wait a while and try again.';
    case 'rejected':
      switch (result.code) {
        case 'mfa_reset_link_invalid':
          return 'This link has already been used, or the removal was already cancelled or done.';
        case 'mfa_reset_not_found':
          return 'There is nothing to cancel: no removal of two-step verification is scheduled.';
        case 'not_signed_in':
        case 'csrf_token_invalid':
          return 'Your session has ended. Please sign in again.';
        default:
          return 'Something went wrong. Please try again.';
      }
    default:
      return 'We could not reach PaxofiCloud. Check your connection and try again.';
  }
}
