import { describeWait, postJson } from './api';

/**
 * Domains registered with another company whose DNS is kept with us
 * (THREAT-MODEL-PROVISIONING.md §4.51). Their records use the same routes and
 * dialog as every other domain.
 */
export type OutsideState = 'waiting' | 'checking' | 'record_missing' | 'no_answer' | 'held_here' | 'verified' | 'suspended' | 'registered_here';

const STATES: readonly OutsideState[] = ['waiting', 'checking', 'record_missing', 'no_answer', 'held_here', 'verified', 'suspended', 'registered_here'];

export interface OutsideDomain {
  id: string;
  name: string;
  state: OutsideState;
  recordName: string;
  recordValue: string;
  /** Null until its name servers were read. */
  usesOurs: boolean | null;
  /** When it is removed if it does not use our name servers by then. */
  removedAfter: string | null;
}

export interface OutsideDomains {
  canAdd: boolean;
  /** Whether a transfer to us can be ordered now. */
  canTransfer: boolean;
  limit: number;
  nameServers: string[];
  domains: OutsideDomain[];
}

export type OutsideResult = { kind: 'ok'; data: OutsideDomains } | { kind: 'error'; message: string };

function obj(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

function parseDomain(value: unknown): OutsideDomain | null {
  const d = obj(value);
  const record = obj(d?.record);
  const state = STATES.find((s) => s === d?.state);
  if (!d || !record || !state || typeof d.id !== 'string' || typeof d.domain !== 'string' || typeof record.name !== 'string' || typeof record.value !== 'string') return null;
  return {
    id: d.id,
    name: d.domain,
    state,
    recordName: record.name,
    recordValue: record.value,
    usesOurs: typeof d.uses_our_nameservers === 'boolean' ? d.uses_our_nameservers : null,
    removedAfter: typeof d.removed_after === 'string' ? d.removed_after : null,
  };
}

export function parseOutside(value: unknown): OutsideDomains | null {
  const data = obj(value);
  if (!data || !Array.isArray(data.domains) || !Array.isArray(data.nameservers)) return null;
  return {
    canAdd: data.can_add === true,
    canTransfer: data.can_transfer === true,
    limit: typeof data.limit === 'number' ? data.limit : 10,
    nameServers: data.nameservers.filter((h): h is string => typeof h === 'string'),
    domains: data.domains.map(parseDomain).filter((d): d is OutsideDomain => d !== null),
  };
}

export async function fetchOutside(fetchImpl: typeof fetch = fetch): Promise<OutsideDomains | null> {
  try {
    const response = await fetchImpl('/api/v1/domains/outside', { method: 'GET', credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
    return response.ok ? parseOutside(await response.json()) : null;
  } catch {
    return null;
  }
}

const ERRORS: Readonly<Record<string, string>> = {
  invalid_domain: 'Enter a domain name, such as example.com.',
  outside_subdomain: 'Enter the main domain, such as example.com, not a part of it such as shop.example.com. You add records for its parts afterwards.',
  domain_not_allowed: 'That name cannot be added.',
  outside_dns_closed: 'Adding domains registered elsewhere is not available right now.',
  outside_exists: 'That domain is on your list already.',
  outside_limit: 'You have reached the limit. Remove a domain before you add another.',
  outside_own_domain: 'That domain is registered with us already. You find it in the list above.',
  outside_suspended: 'This domain is suspended. Please contact support.',
  domain_not_found: 'That domain is no longer on your list. Please refresh the page.',
};

async function send(action: '' | '/check' | '/remove', body: Record<string, string>, csrfToken: string, fetchImpl: typeof fetch): Promise<OutsideResult> {
  const result = await postJson(`/api/v1/domains/outside${action}`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });
  if (result.kind === 'ok') {
    const data = parseOutside(result.data);
    return data ? { kind: 'ok', data } : { kind: 'error', message: 'Something went wrong. Please refresh the page.' };
  }
  if (result.kind === 'throttled') return { kind: 'error', message: `That was many tries in a short time. Please try again in ${describeWait(result.retryAfterSeconds)}.` };
  if (result.kind === 'rejected') {
    if (result.code === 'not_signed_in' || result.code === 'csrf_token_invalid') return { kind: 'error', message: 'Your session has ended. Please sign in again.' };
    return { kind: 'error', message: ERRORS[result.code] ?? 'Something went wrong. Please try again.' };
  }
  return { kind: 'error', message: 'We could not reach PaxofiCloud. Check your connection and try again.' };
}

export const addOutside = (domain: string, csrfToken: string, fetchImpl: typeof fetch = fetch) => send('', { domain }, csrfToken, fetchImpl);
export const checkOutside = (id: string, csrfToken: string, fetchImpl: typeof fetch = fetch) => send('/check', { id }, csrfToken, fetchImpl);
export const removeOutside = (id: string, csrfToken: string, fetchImpl: typeof fetch = fetch) => send('/remove', { id }, csrfToken, fetchImpl);
