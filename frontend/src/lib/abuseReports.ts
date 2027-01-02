import type { Tone } from '../components/Badge';
import { describeWait, postJson, type ApiResult } from './api';
import { challengeProblem } from './challenge';

/** Abuse reports (THREAT-MODEL-ABUSE-REPORTS.md): what the public form and the staff page share. */
export const ABUSE_EMAIL = 'abuse@paxofi.com';
export const DETAILS_MAX = 5000;
export const ADDRESS_MAX = 1000;

export const ABUSE_KINDS: readonly (readonly [string, string])[] = [
  ['phishing', 'Fake website or phishing'],
  ['malware', 'Harmful software'],
  ['child_safety', 'A child at risk'],
  ['spam', 'Spam'],
  ['content', 'Stolen content or trademark'],
  ['other', 'Something else'],
];

export const ABUSE_STATES: Readonly<Record<string, { label: string; tone: Tone }>> = {
  open: { label: 'New', tone: 'warning' },
  taken: { label: 'Being looked into', tone: 'info' },
  closed: { label: 'Closed', tone: 'neutral' },
};

export interface NewAbuseReport {
  kind: string;
  address: string;
  details: string;
  name: string;
  email: string;
}

export const EMPTY_REPORT: NewAbuseReport = { kind: '', address: '', details: '', name: '', email: '' };

const FIELD_ERRORS: Readonly<Record<string, Readonly<Record<string, string>>>> = {
  kind: { required: 'Choose what it is about.' },
  address: { required: 'Enter the address you want to report.', invalid: 'Enter a web address, domain or email address, such as https://example.com/page.', too_long: 'This address is too long. The first part is enough.' },
  details: { required: 'Tell us what happened.', too_long: 'This is too long. Please shorten it.', card_number: 'This looks like a card number. Please remove it: nobody should see it.' },
  name: { required: 'Enter a name.' },
  email: { invalid: 'Enter an email address, such as name@example.com.' },
};

export interface AbuseFailure {
  message: string;
  fields: Partial<Record<keyof NewAbuseReport, string>>;
}

/** The words for a report that was refused; what was typed stays in the form. */
export function abuseFailure(result: ApiResult): AbuseFailure {
  if (result.kind === 'invalid') {
    return { message: 'Please check the marked fields.', fields: Object.fromEntries(Object.entries(result.errors).map(([field, code]) => [field, FIELD_ERRORS[field]?.[code] ?? 'Please check this.'])) };
  }
  if (result.kind === 'throttled') return { message: `Too many reports in a short time. Please try again in ${describeWait(result.retryAfterSeconds)}, or write to ${ABUSE_EMAIL}.`, fields: {} };
  const known = result.kind === 'rejected' ? challengeProblem(result.code) : null;
  return { message: known ?? `We could not take your report. Please try again in a moment, or write to ${ABUSE_EMAIL}.`, fields: {} };
}

/** Whether the form can be used. Anything but a clear yes is no: the page then shows the email address (AB-1). */
export async function abuseFormOpen(fetchImpl: typeof fetch = fetch): Promise<boolean> {
  try {
    const response = await fetchImpl('/api/v1/abuse-reports', { headers: { Accept: 'application/json' }, cache: 'no-store' });
    const data: unknown = response.ok ? await response.json() : null;
    return typeof data === 'object' && data !== null && (data as Record<string, unknown>).open === true;
  } catch {
    return false;
  }
}

export async function sendAbuseReport(report: NewAbuseReport, token: string | null, fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; reference: string } | { kind: 'error'; failure: AbuseFailure }> {
  const result = await postJson('/api/v1/abuse-reports', token === null ? report : { ...report, turnstile_token: token }, fetchImpl);
  const data = result.kind === 'ok' && typeof result.data === 'object' ? (result.data as Record<string, unknown> | null) : null;
  return typeof data?.reference === 'string' ? { kind: 'ok', reference: data.reference } : { kind: 'error', failure: abuseFailure(result) };
}
