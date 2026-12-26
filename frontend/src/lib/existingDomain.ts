import { describeWait, postJson } from './api';

/**
 * "I already have a domain with Paxofi" (THREAT-MODEL-EXISTING-DOMAINS.md
 * ED-10). The server never says whether we hold a domain, so neither does the page.
 */
export type ClaimResult = { kind: 'ok'; claimId: string } | { kind: 'error'; message: string };

const OFFLINE = 'We could not reach PaxofiCloud. Check your connection and try again.';

export async function requestDomainCode(domain: string, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ClaimResult> {
  const result = await postJson('/api/v1/domains/existing', { domain }, fetchImpl, { 'X-CSRF-Token': csrfToken });
  if (result.kind === 'ok') {
    const id = (result.data as { claim_id?: unknown } | null)?.claim_id;
    return typeof id === 'string' ? { kind: 'ok', claimId: id } : { kind: 'error', message: OFFLINE };
  }
  if (result.kind === 'throttled') return { kind: 'error', message: `You have asked several times. Try again in ${describeWait(result.retryAfterSeconds)}.` };
  return { kind: 'error', message: result.kind === 'unavailable' ? OFFLINE : 'Type the whole domain name, like example.com.' };
}

/** @returns null when the code was right */
export async function confirmDomainCode(claimId: string, code: string, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<string | null> {
  const result = await postJson('/api/v1/domains/existing/code', { claim_id: claimId, code: code.replace(/\s+/g, '') }, fetchImpl, { 'X-CSRF-Token': csrfToken });
  if (result.kind === 'ok') return null;
  if (result.kind === 'throttled') return `Too many tries. Try again in ${describeWait(result.retryAfterSeconds)}.`;
  if (result.kind === 'unavailable') return OFFLINE;
  return 'That code did not work. Check it, or ask for a new one: a code works for 15 minutes and 5 tries.';
}
