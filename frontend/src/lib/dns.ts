import { postJson, type ApiResult } from './api';

/**
 * A domain's DNS records (domain management threat model DM-2, DM-14,
 * DM-15). The server checks every rule again; the checks here only save a
 * round trip and give each field its own message.
 */
export type RecordType = 'A' | 'AAAA' | 'CNAME' | 'MX' | 'TXT' | 'SRV' | 'CAA';
export type ExtraField = 'priority' | 'weight' | 'port' | 'flags' | 'tag';

export const RECORD_TYPES: readonly RecordType[] = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA'];

/** The fields each type takes besides name, value and TTL, as the API names them. */
export const TYPE_FIELDS: Readonly<Record<RecordType, readonly ExtraField[]>> = {
  A: [],
  AAAA: [],
  CNAME: [],
  MX: ['priority'],
  TXT: [],
  SRV: ['priority', 'weight', 'port'],
  CAA: ['flags', 'tag'],
};

export const MIN_TTL = 300;
export const MAX_TTL = 86400;
export const DEFAULT_TTL = 3600;
export const CAA_TAGS = ['issue', 'issuewild', 'iodef'] as const;

export interface DnsRecord {
  id: string;
  /** Relative to the domain; "@" is the domain itself. */
  name: string;
  type: RecordType;
  ttl: number;
  value: string;
  priority?: number;
  weight?: number;
  port?: number;
  flags?: number;
  tag?: string;
  /** It points at a PaxofiCloud name that is not one of our services (dangling DNS). */
  flagged?: boolean;
}

export interface DnsZone {
  domainId: string;
  domain: string;
  records: DnsRecord[];
  /** A change is still on its way to the DNS servers. */
  pending: boolean;
  /** The newest change of some record set did not reach the DNS servers. */
  problem: 'failed' | 'needs_staff' | null;
  editable: boolean;
  unavailableReason: string | null;
  maxRecords: number;
}

/** What the form holds: every field as typed. */
export interface RecordDraft {
  type: RecordType;
  name: string;
  value: string;
  ttl: string;
  priority: string;
  weight: string;
  port: string;
  flags: string;
  tag: string;
}

export const blankDraft = (type: RecordType = 'A'): RecordDraft => ({
  type,
  name: '',
  value: '',
  ttl: String(DEFAULT_TTL),
  priority: type === 'MX' ? '10' : type === 'SRV' ? '0' : '',
  weight: type === 'SRV' ? '0' : '',
  port: '',
  flags: '0',
  tag: 'issue',
});

export const draftOf = (r: DnsRecord): RecordDraft => ({
  type: r.type,
  name: r.name === '@' ? '' : r.name,
  value: r.value,
  ttl: String(r.ttl),
  priority: r.priority === undefined ? '' : String(r.priority),
  weight: r.weight === undefined ? '' : String(r.weight),
  port: r.port === undefined ? '' : String(r.port),
  flags: r.flags === undefined ? '0' : String(r.flags),
  tag: r.tag ?? 'issue',
});

function obj(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

const int = (value: unknown): number | undefined => (typeof value === 'number' && Number.isInteger(value) ? value : undefined);

export function parseRecord(value: unknown): DnsRecord | null {
  const r = obj(value);
  const type = RECORD_TYPES.find((t) => t === r?.type);
  if (!r || !type || typeof r.id !== 'string' || typeof r.name !== 'string' || typeof r.value !== 'string' || int(r.ttl) === undefined) return null;
  const record: DnsRecord = { id: r.id, name: r.name, type, ttl: int(r.ttl) ?? DEFAULT_TTL, value: r.value };
  if (r.flagged === true) record.flagged = true;
  for (const field of TYPE_FIELDS[type]) {
    if (field === 'tag') {
      if (typeof r.tag === 'string') record.tag = r.tag;
    } else {
      const n = int(r[field]);
      if (n !== undefined) record[field] = n;
    }
  }
  return record;
}

/** The `zone` object from the API, or null when it is not one. */
export function parseZone(value: unknown): DnsZone | null {
  const z = obj(value);
  if (!z || typeof z.domain_id !== 'string' || typeof z.domain !== 'string' || !Array.isArray(z.records)) return null;
  const problem = z.problem === 'failed' || z.problem === 'needs_staff' ? z.problem : null;
  return {
    domainId: z.domain_id,
    domain: z.domain,
    records: z.records.map(parseRecord).filter((r): r is DnsRecord => r !== null),
    pending: z.pending === true,
    problem,
    editable: z.editable === true && z.unavailable_reason == null,
    unavailableReason: typeof z.unavailable_reason === 'string' ? z.unavailable_reason : null,
    maxRecords: int(z.max_records) ?? 500,
  };
}

export type ZoneResult = { kind: 'ok'; zone: DnsZone } | { kind: 'error'; message: string };

export async function fetchZone(domainId: string, fetchImpl: typeof fetch = fetch): Promise<ZoneResult> {
  const failed: ZoneResult = { kind: 'error', message: 'We could not load the DNS records. Please try again.' };
  let response: Response;
  try {
    response = await fetchImpl(`/api/v1/domains/dns?domain_id=${encodeURIComponent(domainId)}`, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      cache: 'no-store',
    });
  } catch {
    return { kind: 'error', message: 'We could not reach PaxofiCloud. Check your connection and try again.' };
  }
  if (response.status === 404) return { kind: 'error', message: DNS_ERRORS.domain_not_found ?? failed.message };
  if (!response.ok) return failed;
  try {
    const zone = parseZone(obj(await response.json())?.zone);
    return zone ? { kind: 'ok', zone } : failed;
  } catch {
    return failed;
  }
}

/** The full name a record answers for, as people read it. */
export const fullName = (name: string, domain: string): string => (name === '@' || name === '' ? domain : `${name}.${domain}`);

/** The value column: MX and SRV show their numbers first, as zone files do. */
export function valueText(r: DnsRecord): string {
  if (r.type === 'MX') return `${r.priority ?? ''} ${r.value}`;
  if (r.type === 'SRV') return `${r.priority ?? ''} ${r.weight ?? ''} ${r.port ?? ''} ${r.value}`;
  if (r.type === 'CAA') return `${r.flags ?? 0} ${r.tag ?? ''} "${r.value}"`;
  return r.value;
}

const RANGES: Readonly<Record<'ttl' | 'priority' | 'weight' | 'port', readonly [number, number]>> = {
  ttl: [MIN_TTL, MAX_TTL],
  priority: [0, 65535],
  weight: [0, 65535],
  port: [0, 65535],
};

/**
 * The request fields for a draft, or the field errors to show. Only the
 * fields the type takes are sent; the server refuses any other.
 */
export function recordBody(draft: RecordDraft): { body: Record<string, string | number> } | { errors: Partial<Record<keyof RecordDraft, string>> } {
  const errors: Partial<Record<keyof RecordDraft, string>> = {};
  const body: Record<string, string | number> = { type: draft.type, name: draft.name.trim() === '' ? '@' : draft.name.trim() };
  const number = (field: 'ttl' | 'priority' | 'weight' | 'port'): number | null => {
    const raw = draft[field].trim();
    const [min, max] = RANGES[field];
    if (!/^\d{1,6}$/.test(raw) || Number(raw) < min || Number(raw) > max) {
      errors[field] = field === 'ttl' ? `Enter a TTL from ${MIN_TTL} to ${MAX_TTL} seconds.` : `Enter a number from ${min} to ${max}.`;
      return null;
    }
    return Number(raw);
  };
  const ttl = number('ttl');
  if (ttl !== null) body.ttl = ttl;
  // TXT is sent as typed, spaces included; every other value is trimmed.
  const value = draft.type === 'TXT' ? draft.value : draft.value.trim();
  if (value === '') errors.value = 'Enter a value.';
  else body.value = value;
  for (const field of TYPE_FIELDS[draft.type]) {
    if (field === 'tag') body.tag = draft.tag;
    else if (field === 'flags') body.flags = draft.flags === '128' ? 128 : 0;
    else {
      const n = number(field);
      if (n !== null) body[field] = n;
    }
  }
  return Object.keys(errors).length > 0 ? { errors } : { body };
}

/** recordId null adds a record; otherwise that record is replaced. */
export const saveRecord = (domainId: string, recordId: string | null, body: Record<string, string | number>, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  recordId === null
    ? postJson('/api/v1/domains/dns/records', { domain_id: domainId, ...body }, fetchImpl, { 'X-CSRF-Token': csrfToken })
    : postJson('/api/v1/domains/dns/records/update', { domain_id: domainId, record_id: recordId, ...body }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const deleteRecord = (domainId: string, recordId: string, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/domains/dns/records/delete', { domain_id: domainId, record_id: recordId }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** A 422's field codes as messages for the form. */
export function fieldErrors(errors: Record<string, string>): Partial<Record<keyof RecordDraft, string>> {
  const text: Readonly<Record<string, string>> = {
    required: 'This is required.',
    invalid: 'This is not valid for this record type.',
    too_long: 'This is too long.',
    out_of_range: 'This is outside the allowed range.',
    not_allowed: 'This record type does not take this field.',
    outside_zone: 'The name must be inside this domain.',
    not_at_apex: 'A CNAME cannot be on the domain itself. Use a name such as www.',
  };
  const fields: readonly (keyof RecordDraft)[] = ['type', 'name', 'value', 'ttl', 'priority', 'weight', 'port', 'flags', 'tag'];
  const result: Partial<Record<keyof RecordDraft, string>> = {};
  for (const field of fields) {
    const code = errors[field];
    if (code) result[field] = text[code] ?? 'Check this field.';
  }
  return result;
}

export const DNS_ERRORS: Readonly<Record<string, string>> = {
  domain_not_found: 'We could not find that domain in your account.',
  dns_record_not_found: 'That record no longer exists. The list has been refreshed.',
  dns_unavailable: 'DNS records cannot be changed for this domain.',
  dns_record_unchanged: 'Nothing has changed in this record.',
  dns_record_duplicate: 'This domain already has that record.',
  dns_cname_conflict: 'A CNAME cannot share its name with any other record. Choose another name or remove the other record first.',
  dns_zone_full: 'This domain has reached the limit of 500 records. Remove one before adding another.',
};

/** Why a zone cannot be changed, in words. */
export const UNAVAILABLE_TEXT: Readonly<Record<string, string>> = {
  domain_expired: 'This domain has expired, so its DNS records cannot be changed. Renew it to make changes again.',
  outside_unverified: 'Confirm that this domain is yours first.',
  outside_suspended: 'This domain is suspended and its DNS is switched off. Please contact support.',
  outside_registered_here: 'This domain is now registered with us. Manage its records from the list of your domains.',
  dns_elsewhere: 'The DNS records of this domain are kept elsewhere, so they cannot be changed here. Change them where the name servers point, or move the domain to our name servers first.',
};

export function zoneProblem(zone: DnsZone): string | null {
  if (zone.problem === 'failed') return 'Our DNS servers refused one of your latest changes. Check the records below and save them again.';
  if (zone.problem === 'needs_staff') return 'One of your latest changes has not reached our DNS servers yet. Our team has been told.';
  return null;
}
