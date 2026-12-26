import { postJson, type ApiResult } from './api';
import { DNS_ERRORS } from './dns';
import { parseEmailPlan, type EmailPlan } from './emailSetup';

/** What we last read about a hosting account and its domain (THREAT-MODEL-HOSTING.md HO-19 to HO-21, HO-38, HO-79, HO-80). */
export interface HostingUsage {
  diskMb: number;
  /** Null: no limit. */
  diskLimitMb: number | null;
  bandwidthMb: number;
  bandwidthLimitMb: number | null;
  mailboxes: number;
  databases: number;
  /** Null: not counted yet. */
  websites: number | null;
  readAt: string;
  old: boolean;
}

export interface HostingSite {
  address: string;
  dns: 'here' | 'elsewhere' | 'none';
  checkedAt: string | null;
  certificate: 'valid' | 'not_valid' | 'unreachable' | null;
  certificateExpiresAt: string | null;
  /** What email sent from this hosting needs; null until the server has said. */
  mail: { spf: string; dkim: string | null } | null;
}

/** cPanel signs every domain's email under this name. */
export const DKIM_NAME = 'default._domainkey';

const isObject = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);
const text = (v: unknown): string | null => (typeof v === 'string' ? v : null);
const limit = (v: unknown): number | null => (typeof v === 'number' ? v : null);

export function parseUsage(value: unknown): HostingUsage | null {
  if (!isObject(value)) return null;
  const { disk_mb, bandwidth_mb, mailboxes, databases, read_at } = value;
  if (typeof disk_mb !== 'number' || typeof bandwidth_mb !== 'number' || typeof mailboxes !== 'number' || typeof databases !== 'number' || typeof read_at !== 'string') return null;
  return { diskMb: disk_mb, diskLimitMb: limit(value.disk_limit_mb), bandwidthMb: bandwidth_mb, bandwidthLimitMb: limit(value.bandwidth_limit_mb), mailboxes, databases, websites: limit(value.websites), readAt: read_at, old: value.old === true };
}

export function parseSite(value: unknown): HostingSite | null {
  if (!isObject(value) || typeof value.address !== 'string') return null;
  const dns = (['here', 'elsewhere', 'none'] as const).find((d) => d === value.dns);
  if (dns === undefined) return null;
  return {
    address: value.address,
    dns,
    checkedAt: text(value.checked_at),
    certificate: (['valid', 'not_valid', 'unreachable'] as const).find((c) => c === value.certificate) ?? null,
    certificateExpiresAt: text(value.certificate_expires_at),
    mail: isObject(value.mail) && typeof value.mail.spf === 'string' ? { spf: value.mail.spf, dkim: text(value.mail.dkim) } : null,
  };
}

/** 1,024 MB is 1 GB, as cPanel counts. */
export function size(mb: number): string {
  const [value, unit] = mb >= 1_048_576 ? [mb / 1_048_576, 'TB'] : mb >= 1024 ? [mb / 1024, 'GB'] : [mb, 'MB'];
  return `${value.toLocaleString('en-GB', { maximumFractionDigits: 1 })} ${unit}`;
}

export const used = (mb: number, limitMb: number | null): string => (limitMb === null ? `${size(mb)}, no limit` : `${size(mb)} of ${size(limitMb)}`);

export interface HostingDnsPlan extends EmailPlan {
  /** Whether this plan also moves the domain's email here. */
  mail: boolean;
  /** The domain already uses other mail servers. */
  mailElsewhere: boolean;
}

export function parseHostingPlan(data: unknown): HostingDnsPlan | null {
  const h = isObject(data) ? data.hosting : null;
  const plan = parseEmailPlan({ email: h });
  return plan === null || !isObject(h) || typeof h.mail !== 'boolean' ? null : { ...plan, mail: h.mail, mailElsewhere: h.mail_elsewhere === true };
}

/** `mail` left out: the server leaves email that is already set up elsewhere alone. */
export const previewHostingDns = (domainId: string, mail: boolean | null, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/domains/dns/hosting/preview', { domain_id: domainId, ...(mail === null ? {} : { mail }) }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const setUpHostingDns = (domainId: string, plan: HostingDnsPlan, replace: boolean, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/domains/dns/hosting', { domain_id: domainId, mail: plan.mail, plan: plan.plan, replace }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const HOSTING_DNS_ERRORS: Readonly<Record<string, string>> = {
  ...DNS_ERRORS,
  dns_record_unchanged: 'These records are already in place.',
  dns_email_plan_changed: 'This domain’s records changed while you were looking. Check the new list below.',
  dns_email_confirm_removal: 'Tick the box to agree to the records being removed.',
  dns_zone_full: 'There is not enough room for these records. Remove some on the domain’s DNS page, then try again.',
  hosting_not_ready: 'This hosting is not ready yet. Please try again in a few minutes.',
};
