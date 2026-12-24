import { postJson, type ApiResult } from './api';
import { DNS_ERRORS, parseRecord, type DnsRecord } from './dns';

/**
 * Setting up an email service on a domain in one step
 * (THREAT-MODEL-PROVISIONING.md PV-366 to PV-373). The server decides every
 * record: this asks for what only the service can give, shows the server's
 * plan and sends it back to be applied.
 */
export type EmailProvider = 'google' | 'microsoft' | 'zoho';
export type EmailField = 'mail_host' | 'region' | 'spf' | 'verification' | 'dkim_selector' | 'dkim_value' | 'dkim_target_1' | 'dkim_target_2';
export type EmailValues = Partial<Record<EmailField, string>>;

export interface FieldSpec {
  field: EmailField;
  label: string;
  hint: string;
  required: boolean;
  options?: readonly { value: string; label: string }[];
}

const VERIFICATION = 'Only if it asked you to prove you own the domain.';
const KEY = 'You can add this later. Paste the whole value, starting v=DKIM1.';

export const PROVIDERS: Readonly<Record<EmailProvider, { label: string; fields: readonly FieldSpec[] }>> = {
  google: {
    label: 'Google Workspace',
    fields: [
      { field: 'verification', label: 'Verification code (optional)', hint: `${VERIFICATION} It starts google-site-verification=`, required: false },
      { field: 'dkim_value', label: 'DKIM key (optional)', hint: `Proves your emails are really from you. ${KEY}`, required: false },
      { field: 'dkim_selector', label: 'DKIM name (optional)', hint: 'Leave empty unless Google shows a name other than google._domainkey.', required: false },
    ],
  },
  microsoft: {
    label: 'Microsoft 365',
    fields: [
      { field: 'mail_host', label: 'Mail server (MX)', hint: 'Microsoft shows this when you add the domain. It ends in mail.protection.outlook.com or mx.microsoft.', required: true },
      { field: 'verification', label: 'Verification code (optional)', hint: `${VERIFICATION} It starts MS=ms`, required: false },
      { field: 'dkim_target_1', label: 'DKIM selector1 points to (optional)', hint: 'Proves your emails are really from you. You can add both DKIM names later.', required: false },
      { field: 'dkim_target_2', label: 'DKIM selector2 points to (optional)', hint: 'Needed together with selector1.', required: false },
    ],
  },
  zoho: {
    label: 'Zoho Mail',
    fields: [
      {
        field: 'region',
        label: 'Where is your Zoho account?',
        hint: 'Look at the address when you are signed in: mail.zoho.com or mail.zoho.eu. For any other ending, add the records by hand.',
        required: true,
        options: [
          { value: 'com', label: 'mail.zoho.com' },
          { value: 'eu', label: 'mail.zoho.eu' },
        ],
      },
      { field: 'spf', label: 'SPF record', hint: 'Copy it from Zoho’s admin console. For example v=spf1 include:zohomail.com ~all', required: true },
      { field: 'verification', label: 'Verification code (optional)', hint: `${VERIFICATION} It starts zoho-verification=`, required: false },
      { field: 'dkim_selector', label: 'DKIM name (optional)', hint: 'The part before ._domainkey. Needed with the DKIM key.', required: false },
      { field: 'dkim_value', label: 'DKIM key (optional)', hint: `Proves your emails are really from you. ${KEY}`, required: false },
    ],
  },
};

export type PlannedRecord = Omit<DnsRecord, 'id'>;

export interface EmailPlan {
  added: PlannedRecord[];
  removed: PlannedRecord[];
  changed: { before: PlannedRecord; after: PlannedRecord } | null;
  upToDate: boolean;
  /** Names exactly this plan; the server applies it only if it still holds. */
  plan: string;
}

const isObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value);
const record = (value: unknown): PlannedRecord | null => (isObject(value) ? parseRecord({ ...value, id: '' }) : null);

/** The server's plan, or null when any part cannot be read: a plan is never shown with something missing. */
export function parseEmailPlan(data: unknown): EmailPlan | null {
  const e = isObject(data) ? data.email : null;
  if (!isObject(e) || !Array.isArray(e.added) || !Array.isArray(e.removed) || typeof e.plan !== 'string') return null;
  const added = e.added.map(record);
  const removed = e.removed.map(record);
  let changed: EmailPlan['changed'] = null;
  if (e.changed !== null) {
    const before = isObject(e.changed) ? record(e.changed.before) : null;
    const after = isObject(e.changed) ? record(e.changed.after) : null;
    if (!before || !after) return null;
    changed = { before, after };
  }
  if (added.includes(null) || removed.includes(null)) return null;
  return { added: added as PlannedRecord[], removed: removed as PlannedRecord[], changed, upToDate: e.up_to_date === true, plan: e.plan };
}

/** The request fields: only what this provider takes and the customer filled in. */
export function emailBody(provider: EmailProvider, values: EmailValues): Record<string, string> {
  const body: Record<string, string> = { provider };
  for (const { field } of PROVIDERS[provider].fields) {
    const value = (values[field] ?? '').trim();
    if (value !== '') body[field] = value;
  }
  return body;
}

export const previewEmail = (domainId: string, body: Record<string, string>, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/domains/dns/email/preview', { domain_id: domainId, ...body }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const setUpEmail = (domainId: string, body: Record<string, string>, plan: string, replace: boolean, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/domains/dns/email', { domain_id: domainId, ...body, plan, replace }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export function emailFieldErrors(errors: Record<string, string>, provider: EmailProvider): Partial<Record<EmailField, string>> {
  const result: Partial<Record<EmailField, string>> = {};
  for (const { field } of PROVIDERS[provider].fields) {
    const code = errors[field];
    if (code) result[field] = code === 'required' ? 'This is required.' : code === 'too_long' ? 'This is too long.' : `This does not look like a value from ${PROVIDERS[provider].label}. Copy it again.`;
  }
  return result;
}

export const EMAIL_ERRORS: Readonly<Record<string, string>> = {
  ...DNS_ERRORS,
  dns_record_unchanged: 'These records are already in place.',
  dns_email_plan_changed: 'This domain’s records changed while you were looking. Check the new list below.',
  dns_email_confirm_removal: 'Tick the box to agree to the records being removed.',
  dns_spf_multiple: 'This domain has more than one SPF record (text that starts v=spf1). Only one is allowed. Combine them into one below, then try again.',
  dns_spf_too_many: 'This domain’s SPF record already lists too many senders. Remove one you no longer use, then try again.',
  dns_zone_full: 'There is not enough room for these records. Remove some, then try again.',
};
