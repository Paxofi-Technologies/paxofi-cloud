import { postJson, type ApiResult } from './api';
import { stepUpBody, type StepUp } from './sessions';

/**
 * A domain's name servers and the change waiting for the registrar
 * (THREAT-MODEL-PROVISIONING.md §4.21, PV-165 to PV-173). A change needs the
 * member's password (and code) again (PV-166); the server checks every rule
 * below again, so these checks only save a round trip.
 */
export type NameServerChangeState = 'queued' | 'running' | 'retry_wait' | 'succeeded' | 'failed' | 'needs_staff';

export interface NameServerChange {
  nameservers: string[];
  state: NameServerChangeState;
  code: string | null;
  requestedAt: string;
}

export interface NameServerInfo {
  /** PV-173: null when not changed here since registration. */
  current: string[] | null;
  change: NameServerChange | null;
  changeable: boolean;
  /** PV-397: the domain uses our name servers, or is being moved to them, so its DNS records are kept here. */
  ours: boolean;
}

/** Our own name servers (ADR-003 rule 4), the same for every customer. */
export const OUR_HOSTS: readonly string[] = ['ns1.paxofi.cloud', 'ns2.paxofi.cloud', 'ns3.paxofi.cloud'];

export const MIN_HOSTS = 2;
export const MAX_HOSTS = 4;

const STATES: readonly NameServerChangeState[] = ['queued', 'running', 'retry_wait', 'succeeded', 'failed', 'needs_staff'];

/** Matches the server's rule (PV-167): lower-case LDH or punycode labels, at least two, no all-digit last label. */
const HOST = /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;

export const NOT_CHANGEABLE: NameServerInfo = { current: null, change: null, changeable: false, ours: false };

function obj(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

function hostList(value: unknown): string[] | null {
  return Array.isArray(value) && value.every((h): h is string => typeof h === 'string') ? value : null;
}

/** The `nameservers` object of one domain from the API; anything unexpected is "not changeable". */
export function parseNameServers(value: unknown): NameServerInfo {
  const r = obj(value);
  if (!r) return NOT_CHANGEABLE;
  const c = obj(r.change);
  const state = STATES.find((s) => s === c?.state);
  const hosts = hostList(c?.nameservers);
  const change =
    c && state && hosts && typeof c.requested_at === 'string'
      ? { nameservers: hosts, state, code: typeof c.code === 'string' ? c.code : null, requestedAt: c.requested_at }
      : null;
  return { current: hostList(r.current), change, changeable: r.changeable === true && r.unchangeable_reason == null, ours: r.ours === true };
}

/** PV-169: a change is waiting while it is queued, running or between retries. */
export const nameServerChangeOpen = (info: NameServerInfo): boolean => info.change !== null && ['queued', 'running', 'retry_wait'].includes(info.change.state);

/** PV-173: what the page says about the newest change, when it did not go through. */
export function nameServerProblem(info: NameServerInfo): string | null {
  if (info.change?.state === 'failed') {
    return 'The registry refused these name servers. Check that each one exists, then try again; contact support if it keeps failing.';
  }
  if (info.change?.state === 'needs_staff') return 'We could not change this; our team has been told.';
  return null;
}

/**
 * PV-167 in the browser: the filled-in fields, trimmed and lower-cased, or an
 * error to show. Empty fields are left out.
 */
export function checkHosts(fields: string[], domain: string): { hosts: string[] } | { error: string } {
  const hosts = fields.map((f) => f.trim().toLowerCase()).filter((f) => f !== '');
  if (hosts.length < MIN_HOSTS) return { error: `Enter at least ${MIN_HOSTS} name servers.` };
  if (hosts.length > MAX_HOSTS) return { error: `Enter at most ${MAX_HOSTS} name servers.` };
  for (const host of hosts) {
    if (host.length > 253 || !HOST.test(host) || /\.[0-9]+$/.test(host)) return { error: `${host} is not a valid name server. Enter a host name such as ns1.example.net.` };
    if (host === domain || host.endsWith(`.${domain}`)) return { error: `${host} is inside ${domain}. Name servers inside the domain itself are not supported; use your DNS provider's name servers.` };
  }
  if (new Set(hosts).size !== hosts.length) return { error: 'Each name server can be entered only once.' };
  return { hosts };
}

export const requestNameServerChange = (domainId: string, hosts: string[], proof: StepUp, csrfToken: string, fetchImpl: typeof fetch = fetch): Promise<ApiResult> =>
  postJson('/api/v1/domains/nameservers', { domain_id: domainId, nameservers: hosts, ...stepUpBody(proof) }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const NAMESERVER_ERRORS: Readonly<Record<string, string>> = {
  validation_failed: 'One of the name servers is not valid. Enter host names such as ns1.example.net.',
  nameserver_needs_glue: 'Name servers inside the domain itself are not supported; use your DNS provider’s name servers.',
  nameservers_change_pending: 'A change for this domain is already waiting. Please wait for it to finish.',
  recent_email_change: 'The account owner’s sign-in email changed in the last 48 hours. For safety, name server changes are paused until then.',
  recent_sign_in_recovery: 'Support turned off two-step verification for the account owner in the last 48 hours. For safety, name server changes are paused until then.',
  two_step_required: 'To keep your domain safe, turn on two-step verification under Security before you change name servers.',
  domain_suspended: 'This domain is suspended after an abuse report. Contact support and quote the domain name.',
  nameservers_unchanged: 'This domain already uses these name servers.',
  nameservers_change_unavailable: 'Name servers cannot be changed for this domain.',
  domain_not_found: 'We could not find that domain in your account.',
  mfa_unavailable: 'We cannot check your verification code right now. Please try again later.',
};
