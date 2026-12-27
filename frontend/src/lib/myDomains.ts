import { parseContactChange, type ContactChange } from './domainContacts';
import { postJson, type ApiResult } from './api';
import { parseNameServers, type NameServerInfo } from './nameServers';

/**
 * The customer's registered domains and their WHOIS privacy
 * (THREAT-MODEL-PROVISIONING.md PV-114 to PV-122). Changes are queued on the
 * server and applied by the provider worker; the page shows them as waiting.
 */
export type Privacy = 'private' | 'public';
export type ChangeState = 'queued' | 'running' | 'retry_wait' | 'succeeded' | 'failed' | 'needs_staff';
export type UnchangeableReason = 'registry' | 'registrar' | 'extension';

export interface PrivacyChange {
  privacy: Privacy;
  state: ChangeState;
  requestedAt: string;
}

export interface OwnedDomain {
  id: string;
  name: string;
  expiresAt: string;
  privacy: Privacy;
  /** False while the setting was made outside PaxofiCloud, so we cannot say which it is. */
  privacyKnown: boolean;
  change: PrivacyChange | null;
  changeable: boolean;
  unchangeableReason: UnchangeableReason | null;
  /** PV-142: the end of the registry's grace period; equal to expiresAt when the server sent none. */
  graceEndsAt: string;
  /** PV-227: the end of redemption; equal to graceEndsAt when the server sent none. */
  redemptionEndsAt: string;
  /** PV-228, PV-230: whether the registrar renews online after expiry, and when a restore was asked for. */
  restore: RestoreInfo;
  /** PV-143: the renewal order waiting for payment or being fulfilled. */
  renewalOrder: OpenRenewal | null;
  /** PV-173: the domain's name servers and any change waiting. */
  nameServers: NameServerInfo;
  /** PV-305: the registrar's own expiry, when it was read in the last 72 hours. */
  registryExpiresAt: string | null;
  /** PV-306: the daily check found the domain is no longer at its registrar; staff look first. */
  goneAtRegistrar: boolean;
  /** PV-339: on abuse hold, with the report's category; null when not suspended. */
  suspended: AbuseCategory | null;
  /** §4.38: the newest owner contact change; its state only (PV-327). */
  contactChange: ContactChange | null;
  /** PV-331: whether the domain owner confirmed the registrar's email; null when there is nothing to say. */
  verification: RegistrantVerification | null;
  transferLock: TransferLock;
}

/** PV-276: the transfer lock as the list knows it; `unknown` until it was set here once. */
export interface TransferLock {
  state: 'locked' | 'unlocked' | 'unknown';
  pending: 'lock' | 'unlock' | null;
}

export type RegistrantVerification =
  | { state: 'confirmed' }
  | { state: 'waiting' | 'not_confirmed'; confirmBy: string };

/** PV-331: an unknown state, or a waiting one without its date, shows nothing rather than a wrong message. */
export function parseVerification(raw: unknown): RegistrantVerification | null {
  const v = obj(raw);
  if (v === null) return null;
  if (v.state === 'confirmed') return { state: 'confirmed' };
  if ((v.state === 'waiting' || v.state === 'not_confirmed') && typeof v.confirm_by === 'string') {
    return { state: v.state, confirmBy: v.confirm_by };
  }
  return null;
}

export type AbuseCategory = 'phishing' | 'malware' | 'botnet' | 'spam' | 'illegal_content' | 'fraud' | 'other';
const ABUSE_CATEGORIES: readonly AbuseCategory[] = ['phishing', 'malware', 'botnet', 'spam', 'illegal_content', 'fraud', 'other'];

/** PV-339: the category in plain words, as in the email; never the reporter or the evidence. */
export const ABUSE_CATEGORY_TEXT: Readonly<Record<AbuseCategory, string>> = {
  phishing: 'phishing',
  malware: 'malware',
  botnet: 'a botnet',
  spam: 'spam',
  illegal_content: 'illegal content',
  fraud: 'fraud',
  other: 'a breach of our Acceptable Use Policy',
};

export interface RestoreInfo {
  renewsAfterExpiry: boolean;
  requestedAt: string | null;
}

export interface OpenRenewal {
  orderId: string;
  orderNumber: string;
  invoiceNumber: string;
}

const STATES: readonly ChangeState[] = ['queued', 'running', 'retry_wait', 'succeeded', 'failed', 'needs_staff'];
const REASONS: readonly UnchangeableReason[] = ['registry', 'registrar', 'extension'];

function obj(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

const privacyOf = (value: unknown): Privacy | null => (value === 'private' || value === 'public' ? value : null);

/** One domain from the API, or null when it is not the expected shape. */
export function parseDomain(value: unknown): OwnedDomain | null {
  const r = obj(value);
  const privacy = privacyOf(r?.privacy);
  if (!r || typeof r.id !== 'string' || !/^[0-9a-f]{32}$/.test(r.id) || typeof r.name !== 'string' || typeof r.expires_at !== 'string' || privacy === null) return null;
  const c = obj(r.change);
  const changePrivacy = privacyOf(c?.privacy);
  const state = STATES.find((s) => s === c?.state);
  const change = c && changePrivacy && state && typeof c.requested_at === 'string' ? { privacy: changePrivacy, state, requestedAt: c.requested_at } : null;
  const reason = REASONS.find((s) => s === r.unchangeable_reason) ?? null;
  const o = obj(r.renewal_order);
  const renewalOrder =
    o && typeof o.order_id === 'string' && typeof o.order_number === 'string' && typeof o.invoice_number === 'string'
      ? { orderId: o.order_id, orderNumber: o.order_number, invoiceNumber: o.invoice_number }
      : null;
  const graceEndsAt = typeof r.grace_ends_at === 'string' ? r.grace_ends_at : r.expires_at;
  const restore = obj(r.restore);
  const lock = obj(r.transfer_lock);
  return {
    id: r.id,
    name: r.name,
    expiresAt: r.expires_at,
    privacy,
    privacyKnown: r.privacy_known !== false,
    change,
    changeable: r.changeable === true && reason === null,
    unchangeableReason: reason,
    graceEndsAt,
    redemptionEndsAt: typeof r.redemption_ends_at === 'string' ? r.redemption_ends_at : graceEndsAt,
    restore: {
      // An older server sends nothing: assume online renewal in grace, so no restore is offered by mistake.
      renewsAfterExpiry: restore?.renews_after_expiry !== false,
      requestedAt: typeof restore?.requested_at === 'string' ? restore.requested_at : null,
    },
    renewalOrder,
    nameServers: parseNameServers(r.nameservers),
    registryExpiresAt: typeof r.registry_expires_at === 'string' ? r.registry_expires_at : null,
    goneAtRegistrar: r.gone_at_registrar === true,
    // An unknown category from a newer server still shows as suspended.
    suspended: typeof r.suspended === 'string' ? (ABUSE_CATEGORIES.find((c) => c === r.suspended) ?? 'other') : null,
    contactChange: parseContactChange(r.contact_change),
    verification: parseVerification(r.verification),
    transferLock: {
      state: lock?.state === 'locked' || lock?.state === 'unlocked' ? lock.state : 'unknown',
      pending: lock?.pending === 'lock' || lock?.pending === 'unlock' ? lock.pending : null,
    },
  };
}

/** PV-117: a change is waiting while it is queued, running or between retries. */
export const changeOpen = (d: OwnedDomain): boolean => d.change !== null && ['queued', 'running', 'retry_wait'].includes(d.change.state);

/** PV-122: the last change did not go through, so the old privacy still stands. */
export const changeFailed = (d: OwnedDomain): boolean => d.change !== null && (d.change.state === 'failed' || d.change.state === 'needs_staff');

/** null when the list could not be loaded. */
export async function fetchMyDomains(fetchImpl: typeof fetch = fetch): Promise<OwnedDomain[] | null> {
  const domains: OwnedDomain[] = [];
  // The server gives 50 at a time; the limit only stops an endless loop.
  for (let page = 1; page <= MAX_PAGES; page++) {
    const next = await fetchDomainPage(page, fetchImpl);
    if (next === null) return null;
    domains.push(...next.domains);
    if (!next.more) break;
  }
  return domains;
}

const MAX_PAGES = 40;

async function fetchDomainPage(page: number, fetchImpl: typeof fetch): Promise<{ domains: OwnedDomain[]; more: boolean } | null> {
  let response: Response;
  try {
    response = await fetchImpl(`/api/v1/domains?page=${page}`, { method: 'GET', credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
  } catch {
    return null;
  }
  if (!response.ok) return null;
  let data: unknown;
  try {
    data = await response.json();
  } catch {
    return null;
  }
  const rows = obj(data)?.domains;
  if (!Array.isArray(rows)) return null;
  return { domains: rows.map(parseDomain).filter((d): d is OwnedDomain => d !== null), more: obj(data)?.more === true };
}

/** PV-115: public is sent only with the customer's consent ticked. */
export const requestPrivacyChange = (domainId: string, privacy: Privacy, consent: boolean, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/domains/privacy', { domain_id: domainId, privacy, consent: privacy === 'public' && consent }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** PV-115: the statement the customer ticks, worded for one domain. */
export const publicConsentText = (domain: string): string =>
  `I agree that the name, organisation, postal address, email address and phone number in my billing details will be published in the public WHOIS and RDAP directory for ${domain}.`;

/** R-29: the .ng registry still publishes the organisation and country. */
export const NG_STILL_PUBLIC = 'Your organisation name and country stay public.';

export const UNCHANGEABLE_TEXT: Readonly<Record<UnchangeableReason, string>> = {
  registry: 'Hidden by the .ng registry',
  registrar: 'Not available for this domain yet',
  extension: 'Not offered for this extension',
};

export const PRIVACY_ERRORS: Readonly<Record<string, string>> = {
  whois_consent_required: 'Please tick the statement to publish your details, or keep the domain private.',
  privacy_change_pending: 'A change for this domain is already waiting. Please wait for it to finish.',
  domain_suspended: 'This domain is suspended after an abuse report. Contact support and quote the domain name.',
  privacy_unchanged: 'This domain already has that setting.',
  privacy_change_unavailable: 'Privacy cannot be changed for this domain.',
  domain_not_found: 'We could not find that domain in your account.',
};

/** PV-229: ask staff to restore an expired domain. Nothing is charged; staff reply with the price. */
export const requestRestore = (domainId: string, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/domains/restore', { domain_id: domainId }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const RESTORE_ERRORS: Readonly<Record<string, string>> = {
  restore_not_offered: 'This domain cannot be restored from here. Contact support.',
  domain_not_found: 'We could not find that domain in your account.',
};
