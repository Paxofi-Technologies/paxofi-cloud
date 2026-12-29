import { postJson, type ApiResult } from './api';
import { stepUpBody, type StepUp } from './sessions';

/**
 * A domain's registrant contact (THREAT-MODEL-PROVISIONING.md §4.38, PV-322
 * to PV-332). The same contact is sent as admin, tech and billing contact.
 * A change needs the member's password (and code) again (PV-323); the server
 * checks every field again (PV-324).
 */
export type ContactField = 'full_name' | 'company' | 'email' | 'phone' | 'address_line1' | 'address_line2' | 'city' | 'region' | 'postcode' | 'country';

export type DomainContactValues = Record<ContactField, string>;

export type ContactChangeState = 'queued' | 'running' | 'retry_wait' | 'succeeded' | 'failed' | 'needs_staff';

export interface ContactChange {
  state: ContactChangeState;
  code: string | null;
  requestedAt: string;
}

export interface ContactPage {
  domainId: string;
  name: string;
  /** Null when we hold no contact to show (the form starts empty). */
  contact: DomainContactValues | null;
  /** True when this is the invoice contact of the registration, never changed here. */
  fromInvoice: boolean;
  change: ContactChange | null;
  changeable: boolean;
  /** contact_support (no confirmed call, or a .ng name) or domain_suspended. */
  unchangeableReason: 'contact_support' | 'domain_suspended' | 'recently_linked' | null;
  /** PV-322: the member is the account owner or an admin. */
  mayChange: boolean;
  countries: { code: string; name: string }[];
}

export const CONTACT_FIELDS: readonly ContactField[] = ['full_name', 'company', 'email', 'phone', 'address_line1', 'address_line2', 'city', 'region', 'postcode', 'country'];

export const CONTACT_LABELS: Readonly<Record<ContactField, string>> = {
  full_name: 'Full name',
  company: 'Organisation (optional)',
  email: 'Email address',
  phone: 'Phone',
  address_line1: 'Address',
  address_line2: 'Address line 2 (optional)',
  city: 'City',
  region: 'State or region',
  postcode: 'Postcode',
  country: 'Country',
};

/** The same limits as checkout (PV-324). */
export const CONTACT_MAX: Readonly<Record<ContactField, number>> = {
  full_name: 100,
  company: 100,
  email: 254,
  phone: 16,
  address_line1: 120,
  address_line2: 120,
  city: 80,
  region: 80,
  postcode: 20,
  country: 2,
};

export const OPTIONAL_FIELDS: ReadonlySet<ContactField> = new Set<ContactField>(['company', 'address_line2']);

const STATES: readonly ContactChangeState[] = ['queued', 'running', 'retry_wait', 'succeeded', 'failed', 'needs_staff'];

function obj(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

export const emptyContact = (): DomainContactValues => Object.fromEntries(CONTACT_FIELDS.map((f) => [f, ''])) as DomainContactValues;

function parseContact(value: unknown): DomainContactValues | null {
  const c = obj(value);
  if (!c) return null;
  const out = emptyContact();
  for (const field of CONTACT_FIELDS) {
    const v = c[field];
    if (v !== null && v !== undefined && typeof v !== 'string') return null;
    out[field] = v ?? '';
  }
  return out;
}

export function parseContactChange(value: unknown): ContactChange | null {
  const c = obj(value);
  const state = STATES.find((s) => s === c?.state);
  return c && state && typeof c.requested_at === 'string' ? { state, code: typeof c.code === 'string' ? c.code : null, requestedAt: c.requested_at } : null;
}

/** The API's `{contact, countries}`; anything unexpected is null. */
export function parseContactPage(value: unknown): ContactPage | null {
  const body = obj(value);
  const p = obj(body?.contact);
  if (!p || typeof p.domain_id !== 'string' || typeof p.name !== 'string') return null;
  const reason = p.unchangeable_reason === 'contact_support' || p.unchangeable_reason === 'domain_suspended' || p.unchangeable_reason === 'recently_linked' ? p.unchangeable_reason : null;
  const countries = Array.isArray(body?.countries)
    ? body.countries.flatMap((c) => {
        const r = obj(c);
        return r && typeof r.code === 'string' && typeof r.name === 'string' ? [{ code: r.code, name: r.name }] : [];
      })
    : [];
  return {
    domainId: p.domain_id,
    name: p.name,
    contact: parseContact(p.contact),
    fromInvoice: p.from_invoice === true,
    change: parseContactChange(p.change),
    changeable: p.changeable === true && p.unchangeable_reason == null,
    unchangeableReason: reason ?? (p.unchangeable_reason == null ? null : 'contact_support'),
    mayChange: p.may_change === true,
    countries,
  };
}

export async function fetchContactPage(domainId: string, fetchImpl: typeof fetch = fetch): Promise<ContactPage | null> {
  try {
    const response = await fetchImpl(`/api/v1/domains/contact?domain_id=${encodeURIComponent(domainId)}`, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      cache: 'no-store',
    });
    return response.ok ? parseContactPage(await response.json()) : null;
  } catch {
    return null;
  }
}

/** A change waits while it is queued, running or between retries. */
export const contactChangeOpen = (change: ContactChange | null): boolean => change !== null && ['queued', 'running', 'retry_wait'].includes(change.state);

/** What the page says about the newest change, when it did not go through. */
export function contactProblem(change: ContactChange | null): string | null {
  if (change?.state === 'failed') return 'The registrar refused the last change. Check the details and try again; contact support if it keeps failing.';
  if (change?.state === 'needs_staff') return 'We could not make the last change; our team has been told.';
  return null;
}

/** PV-324 in the browser: only what saves a round trip; the server checks everything again. */
export function checkContact(values: DomainContactValues): Partial<Record<ContactField, string>> {
  const errors: Partial<Record<ContactField, string>> = {};
  for (const field of CONTACT_FIELDS) {
    const v = values[field].trim();
    if (v === '' && !OPTIONAL_FIELDS.has(field)) errors[field] = 'Required.';
    else if (v.length > CONTACT_MAX[field]) errors[field] = `Use ${CONTACT_MAX[field]} characters or fewer.`;
    else if (/[<>]/.test(v)) errors[field] = 'Contains characters that are not allowed.';
  }
  if (!errors.email && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(values.email.trim())) errors.email = 'Enter an email address like name@example.com.';
  if (!errors.phone && !/^\+[1-9][0-9]{6,14}$/.test(values.phone.trim())) errors.phone = 'Use the international format, e.g. +2348012345678.';
  if (!errors.postcode && !/^[A-Za-z0-9 -]{1,20}$/.test(values.postcode.trim())) errors.postcode = 'Use letters, digits, spaces and hyphens only.';
  return errors;
}

export function requestContactChange(domainId: string, values: DomainContactValues, contactConsent: boolean, proof: StepUp, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> {
  const contact: Partial<DomainContactValues> = {};
  for (const field of CONTACT_FIELDS) {
    const v = values[field].trim();
    if (v !== '' || !OPTIONAL_FIELDS.has(field)) contact[field] = v;
  }
  return postJson('/api/v1/domains/contact', { domain_id: domainId, contact, contact_consent: contactConsent, ...stepUpBody(proof) }, fetchImpl, { 'X-CSRF-Token': csrfToken });
}

/** PV-326: shown before the confirm button. ICANN is revising the 60 days, so the registrar's own rule is what counts. */
export const TRANSFER_LOCK_WARNING =
  'Changing the name, organisation or email address can count as a change of owner. The registrar may then block transfers of this domain to another registrar for a while (currently up to 60 days).';

/** PV-330: the registrar, not us, asks the new address to confirm. */
export const VERIFICATION_NOTE =
  'If you change the email address, the registrar will email it a link to confirm. It must be clicked within 15 days or the domain will be suspended. We will remind you.';

export const CONTACT_ERRORS: Readonly<Record<string, string>> = {
  owner_or_admin_only: 'Only the account owner or an admin can change the owner contact.',
  contact_consent_required: 'Please agree to sharing the contact details. If you do not see the tick box, reload the page.',
  recent_email_change: 'The account owner’s sign-in email changed in the last 48 hours. To keep your domain safe, you can change this after that.',
  recent_sign_in_recovery: 'Support turned off two-step verification for the account owner in the last 48 hours. To keep your domain safe, you can change this after that.',
  two_step_required: 'To keep your domain safe, turn on two-step verification under Security before you change the owner contact.',
  contact_support: 'Contact support to change the owner contact of this domain.',
  recently_linked: 'This domain was added to your account in the last 7 days. To keep it safe, the owner contact can be changed after that.',
  contacts_change_unavailable: 'Contact support to change the owner contact of this domain.',
  contacts_change_pending: 'A change for this domain is already waiting. Please wait for it to finish.',
  contacts_unchanged: 'These are already the contact details for this domain.',
  domain_suspended: 'This domain is suspended after an abuse report. Contact support and quote the domain name.',
  too_many_requests: 'Too many changes for this domain today. Please try again tomorrow.',
  domain_not_found: 'We could not find that domain in your account.',
  mfa_unavailable: 'We cannot check your verification code right now. Please try again later.',
};
