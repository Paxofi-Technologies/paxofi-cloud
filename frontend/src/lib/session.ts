import { postJson, type ApiResult } from './api';

/**
 * The customer's server-side session (threat model D-6, §6.11). The session
 * cookie is HttpOnly, so this code never sees it; it only learns who is signed
 * in and the CSRF token that later writes must send (T-21). The token lives in
 * memory only, never in localStorage.
 */
export interface SignedIn {
  fullName: string;
  email: string;
  csrfToken: string;
  /** The role in the session's account, or null with no membership (THREAT-MODEL-IDENTITY §6.33). */
  role: string | null;
  /** What the role allows. The server checks every request; this only hides what it would refuse. */
  permissions: readonly string[];
}

export type CustomerPermission =
  | 'orders.view'
  | 'domains.view'
  | 'billing.view'
  | 'payments.make'
  | 'orders.place'
  | 'orders.cancel'
  | 'domains.manage'
  | 'account.billing_details'
  | 'hosting.view'
  | 'hosting.manage'
  | 'support.view'
  | 'support.manage';

export function can(session: SignedIn, permission: CustomerPermission): boolean {
  return session.permissions.includes(permission);
}

export type SessionState = { kind: 'signed_in'; session: SignedIn } | { kind: 'signed_out' } | { kind: 'unavailable' };

export async function fetchSession(fetchImpl: typeof fetch = fetch): Promise<SessionState> {
  let response: Response;
  try {
    response = await fetchImpl('/api/v1/auth/session', {
      method: 'GET',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      cache: 'no-store',
    });
  } catch {
    return { kind: 'unavailable' };
  }
  if (response.status === 401) return { kind: 'signed_out' };
  if (!response.ok) return { kind: 'unavailable' };

  try {
    const session = parseSession((await response.json()) as unknown);
    return session === null ? { kind: 'unavailable' } : { kind: 'signed_in', session };
  } catch {
    return { kind: 'unavailable' };
  }
}

export function signIn(email: string, password: string, fetchImpl: typeof fetch = fetch, challengeToken: string | null = null): Promise<ApiResult> {
  const body = challengeToken === null ? { email, password } : { email, password, turnstile_token: challengeToken };
  return postJson('/api/v1/auth/sign-in', body, fetchImpl);
}

export function signOut(csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> {
  return postJson('/api/v1/auth/sign-out', {}, fetchImpl, { 'X-CSRF-Token': csrfToken });
}

function parseSession(data: unknown): SignedIn | null {
  if (typeof data !== 'object' || data === null) return null;
  const record = data as Record<string, unknown>;
  const identity = record.identity;
  if (typeof identity !== 'object' || identity === null || typeof record.csrf_token !== 'string') return null;
  const { full_name: fullName, email } = identity as Record<string, unknown>;
  if (typeof fullName !== 'string' || typeof email !== 'string') return null;

  // Deny by default: a missing or malformed list shows no actions.
  const role = typeof record.role === 'string' ? record.role : null;
  const permissions = Array.isArray(record.permissions) ? record.permissions.filter((p): p is string => typeof p === 'string') : [];

  return { fullName, email, csrfToken: record.csrf_token, role, permissions };
}
