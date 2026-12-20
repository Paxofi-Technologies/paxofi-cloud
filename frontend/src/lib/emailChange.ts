import { postJson, type ApiResult } from './api';
import type { SecondFactor } from './mfa';

/**
 * Change of sign-in email (SRS IAM-015; THREAT-MODEL-IDENTITY §6.34).
 * The request needs the password (and a code when two-step is on); the
 * confirm and undo links carry their token in the URL fragment and are
 * sent only when the customer presses the button (T-25).
 */
export function requestEmailChange(email: string, password: string, factor: SecondFactor | null, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> {
  const body: Record<string, string> = { email, password };
  if (factor) body[factor.kind === 'code' ? 'code' : 'recovery_code'] = factor.value;
  return postJson('/api/v1/account/email', body, fetchImpl, { 'X-CSRF-Token': csrfToken });
}

export const confirmEmailChange = (token: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/auth/email-change/confirm', { token }, fetchImpl);

export const revertEmailChange = (token: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/auth/email-change/revert', { token }, fetchImpl);

/** Plain-language text for a refused email-change call. */
export function emailChangeProblem(result: ApiResult): string {
  switch (result.kind) {
    case 'throttled':
      return 'Too many attempts. Please wait a while and try again.';
    case 'rejected':
      switch (result.code) {
        case 'email_change_cooldown':
          return 'Your sign-in email changed recently. You can change it again once the 48-hour undo period has ended.';
        case 'email_change_link_invalid':
          return 'This link has already been used or has expired.';
        case 'email_unavailable':
          return 'That address can no longer be used for this account. Nothing was changed.';
        case 'account_unavailable':
          return 'This account cannot be changed right now. Please contact support.';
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
