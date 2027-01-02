import { parseMessages, parseTicket, type SupportMessage, type Ticket } from '../lib/support';
import { postJson, type ApiResult } from '../lib/api';
import { parseRecord, type DnsRecord } from '../lib/dns';
import { parseDomain, type AbuseCategory, type OwnedDomain } from '../lib/myDomains';

/**
 * Client for the staff admin API (identity threat model §6.18). It answers
 * only on the admin host; the staff session cookie is HttpOnly and
 * SameSite=Strict, and the CSRF token is kept in memory only.
 */
export const ADMIN_API = '/admin-api/v1';

export const STAFF_ROLES = [
  { value: 'support', label: 'Support' },
  { value: 'billing', label: 'Billing' },
  { value: 'provisioning_operator', label: 'Provisioning operator' },
  { value: 'abuse', label: 'Abuse' },
  { value: 'catalogue', label: 'Catalogue' },
  { value: 'finance', label: 'Finance' },
  { value: 'security_admin', label: 'Security admin' },
  { value: 'super_admin', label: 'Super admin' },
] as const;

/** Super Admin is never an invitation's starting role (SEC-017: it needs a second approver). */
export const INVITABLE_ROLES = STAFF_ROLES.filter((role) => role.value !== 'super_admin');

export function roleLabel(value: string): string {
  return STAFF_ROLES.find((role) => role.value === value)?.label ?? value;
}

export interface StaffSession {
  id: string;
  fullName: string;
  email: string;
  roles: string[];
  permissions: string[];
  /** §6.20: which sign-in methods the member has set up. */
  signIn: { password: boolean; passkeys: number };
  csrfToken: string;
}

export type StaffSessionState = { kind: 'signed_in'; session: StaffSession } | { kind: 'signed_out' } | { kind: 'unavailable' };

export interface StaffMember {
  id: string;
  fullName: string;
  email: string;
  status: string;
  roles: string[];
  /** §6.36: false for admins and for oneself. */
  signInResettable: boolean;
}

export interface PendingGrant {
  grantId: string;
  staffId: string;
  role: string;
  grantedBy: string;
}

async function getJson(path: string, fetchImpl: typeof fetch): Promise<{ status: number; data: unknown } | null> {
  try {
    const response = await fetchImpl(path, { method: 'GET', credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
    if (!response.ok) return { status: response.status, data: null };
    return { status: response.status, data: (await response.json()) as unknown };
  } catch {
    return null;
  }
}

function obj(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

function strings(value: unknown): string[] {
  return Array.isArray(value) ? value.filter((v): v is string => typeof v === 'string') : [];
}

export async function fetchStaffSession(fetchImpl: typeof fetch = fetch): Promise<StaffSessionState> {
  const result = await getJson(`${ADMIN_API}/auth/session`, fetchImpl);
  if (result === null) return { kind: 'unavailable' };
  if (result.status === 401) return { kind: 'signed_out' };
  const body = obj(result.data);
  const staff = obj(body?.staff);
  if (!body || !staff || typeof staff.id !== 'string' || typeof body.csrf_token !== 'string') return { kind: 'unavailable' };

  return {
    kind: 'signed_in',
    session: {
      id: staff.id,
      fullName: typeof staff.full_name === 'string' ? staff.full_name : '',
      email: typeof staff.email === 'string' ? staff.email : '',
      roles: strings(staff.roles),
      permissions: strings(staff.permissions),
      signIn: {
        password: obj(staff.sign_in)?.password === true,
        passkeys: typeof obj(staff.sign_in)?.passkeys === 'number' ? (obj(staff.sign_in)?.passkeys as number) : 0,
      },
      csrfToken: body.csrf_token,
    },
  };
}

/** One role as the server enforces it (§6.31): read from the code, never edited here. */
export interface RoleCatalogueEntry {
  role: string;
  secondApprover: boolean;
  permissions: string[];
}

/** Plain words for each permission on the "What each role can do" table (§6.31). */
export const PERMISSION_LABELS: Record<string, string> = {
  'customer.view': 'See customers and their orders',
  'customer.view_as': 'See the portal as a customer',
  'customer.mfa_reset': 'Reset a customer\'s two-step verification',
  'ticket.reply': 'Reply to support tickets',
  'billing.refund.issue': 'Request refunds and credit notes',
  'billing.refund.approve': 'Approve large refunds',
  'provisioning.job.manage': 'Retry and fix setup jobs',
  'domains.link': 'Link existing domains to customers',
  'service.suspend.billing': 'Suspend services for non-payment',
  'service.suspend.operations': 'Suspend services for operations',
  'service.suspend.abuse': 'Look into abuse reports and suspend services for abuse',
  'hosting.suspend': 'Stop hosting accounts for abuse or another reason',
  'hosting.delete': 'Approve deleting the files of ended hosting',
  'service.terminate': 'Terminate services',
  'catalogue.manage': 'Change prices, tax and seller details',
  'catalogue.view': 'See prices and the catalogue',
  'reports.view': 'See reports',
  'staff.manage': 'Invite staff and change their roles',
  'provider_credentials.manage': 'Change provider API keys',
  'settings.manage': 'Change platform settings',
  'operations.switches.view': 'See the switches',
  'operations.switches.manage': 'Turn switches on and off',
  'audit.view': 'Read the whole audit log',
  'audit.view_own': 'Read their own audit entries',
};

export function permissionLabel(value: string): string {
  return PERMISSION_LABELS[value] ?? value;
}

export type StaffList = { kind: 'ok'; staff: StaffMember[]; pendingGrants: PendingGrant[]; catalogue: RoleCatalogueEntry[] } | { kind: 'failed' };

export async function fetchStaff(fetchImpl: typeof fetch = fetch): Promise<StaffList> {
  const result = await getJson(`${ADMIN_API}/staff`, fetchImpl);
  const body = obj(result?.data);
  if (!body || !Array.isArray(body.staff)) return { kind: 'failed' };
  const staff: StaffMember[] = [];
  for (const entry of body.staff) {
    const m = obj(entry);
    if (m && typeof m.id === 'string' && typeof m.full_name === 'string' && typeof m.email === 'string' && typeof m.status === 'string') {
      staff.push({ id: m.id, fullName: m.full_name, email: m.email, status: m.status, roles: strings(m.roles), signInResettable: m.sign_in_resettable === true });
    }
  }
  const pendingGrants: PendingGrant[] = [];
  for (const entry of Array.isArray(body.pending_grants) ? body.pending_grants : []) {
    const g = obj(entry);
    if (g && typeof g.grant_id === 'string' && typeof g.staff_id === 'string' && typeof g.role === 'string' && typeof g.granted_by === 'string') {
      pendingGrants.push({ grantId: g.grant_id, staffId: g.staff_id, role: g.role, grantedBy: g.granted_by });
    }
  }
  const catalogue: RoleCatalogueEntry[] = [];
  for (const entry of Array.isArray(body.role_catalogue) ? body.role_catalogue : []) {
    const r = obj(entry);
    if (r && typeof r.role === 'string') catalogue.push({ role: r.role, secondApprover: r.second_approver === true, permissions: strings(r.permissions) });
  }
  return { kind: 'ok', staff, pendingGrants, catalogue };
}

/** A ceremony start: the one-time ceremony ID and the WebAuthn options. */
export function ceremony(result: ApiResult): { ceremonyId: string; options: unknown } | null {
  if (result.kind !== 'ok') return null;
  const body = obj(result.data);
  if (!body || typeof body.ceremony_id !== 'string' || obj(body.options) === null) return null;
  return { ceremonyId: body.ceremony_id, options: body.options };
}

export const signInOptions = (fetchImpl: typeof fetch = fetch) => postJson(`${ADMIN_API}/auth/passkey/options`, {}, fetchImpl);

export const finishSignIn = (ceremonyId: string, credential: unknown, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/auth/passkey`, { ceremony_id: ceremonyId, credential }, fetchImpl);

/*
 * Code sign-in (§6.20): password, then the authenticator code, then the code
 * sent by email. The ticket between steps is an HttpOnly cookie the page never sees.
 */
export const signInWithPassword = (email: string, password: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/auth/password`, { email, password }, fetchImpl);

export const submitAuthenticatorCode = (code: string, fetchImpl: typeof fetch = fetch) => postJson(`${ADMIN_API}/auth/authenticator-code`, { code }, fetchImpl);

export const submitEmailCode = (code: string, fetchImpl: typeof fetch = fetch) => postJson(`${ADMIN_API}/auth/email-code`, { code }, fetchImpl);

export const resendEmailCode = (fetchImpl: typeof fetch = fetch) => postJson(`${ADMIN_API}/auth/email-code/resend`, {}, fetchImpl);

/** A setup start: who is being set up and the new authenticator secret. */
export interface SignInSetup {
  fullName: string;
  email: string;
  secret: string;
  uri: string;
}

export function readSetup(result: ApiResult): SignInSetup | null {
  if (result.kind !== 'ok') return null;
  const body = obj(result.data);
  if (!body || typeof body.secret !== 'string' || typeof body.uri !== 'string' || !body.uri.startsWith('otpauth://totp/')) return null;
  return {
    fullName: typeof body.full_name === 'string' ? body.full_name : '',
    email: typeof body.email === 'string' ? body.email : '',
    secret: body.secret,
    uri: body.uri,
  };
}

export const startEnrolment = (token: string, fetchImpl: typeof fetch = fetch) => postJson(`${ADMIN_API}/enrolment/start`, { token }, fetchImpl);

export const finishEnrolment = (token: string, password: string, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/enrolment`, { token, password, code }, fetchImpl);

/** For members who enrolled with passkeys before codes existed. */
export const startMemberSetup = (csrfToken: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/account/sign-in-setup/start`, {}, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const finishMemberSetup = (csrfToken: string, password: string, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/account/sign-in-setup`, { password, code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** §6.28: the member's own recovery codes: whether the authenticator is on, and how many unused codes are left. */
export interface RecoveryCodeStatus {
  totpEnabled: boolean;
  left: number;
}

export async function fetchRecoveryCodeStatus(fetchImpl: typeof fetch = fetch): Promise<RecoveryCodeStatus | null> {
  const result = await getJson(`${ADMIN_API}/account/recovery-codes`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body) return null;
  return { totpEnabled: body.totp_enabled === true, left: typeof body.recovery_codes_left === 'number' ? body.recovery_codes_left : 0 };
}

/** A new set of 10 recovery codes: needs the password and a current authenticator code or an unused recovery code. */
export const requestNewRecoveryCodes = (csrfToken: string, password: string, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/account/recovery-codes`, { password, code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** §6.29: a passkey in place of the authenticator code at step-up. */
export const stepUpPasskeyOptions = (csrfToken: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/account/step-up/passkey/options`, {}, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const finishStepUpPasskey = (csrfToken: string, ceremonyId: string, credential: unknown, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/account/step-up/passkey`, { ceremony_id: ceremonyId, credential }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** The single-use step-up token, or null. */
export function readStepUpToken(result: ApiResult): string | null {
  if (result.kind !== 'ok') return null;
  const token = obj(result.data)?.step_up_token;
  return typeof token === 'string' && /^[A-Za-z0-9_-]{43}$/.test(token) ? token : null;
}

/** Optional passkeys: a current authenticator code starts the ceremony. */
export const addPasskeyOptions = (csrfToken: string, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/account/passkeys/options`, { code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const addPasskey = (csrfToken: string, ceremonyId: string, credential: unknown, label: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/account/passkeys`, { ceremony_id: ceremonyId, credential, label }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** §6.26: a fresh invitation link to the address stored for an invited member; earlier links stop working. */
export const resendStaffInvitation = (csrfToken: string, staffId: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/staff/invitations/resend`, { staff_id: staffId }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** §6.27: withdraw an unfinished invitation; its links stop working and the member is kept as disabled. */
export const cancelStaffInvitation = (csrfToken: string, staffId: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/staff/invitations/cancel`, { staff_id: staffId }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const inviteStaff = (csrfToken: string, invitation: { email: string; fullName: string; role: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/staff/invitations`, { email: invitation.email, full_name: invitation.fullName, role: invitation.role }, fetchImpl, {
    'X-CSRF-Token': csrfToken,
  });

/** Role changes need a fresh code from the staff manager (§6.31, T-65). */
export const approveGrant = (csrfToken: string, grantId: string, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/staff/roles/approve`, { grant_id: grantId, code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const grantRole = (csrfToken: string, staffId: string, role: string, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/staff/roles/grant`, { staff_id: staffId, role, code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const revokeRole = (csrfToken: string, staffId: string, role: string, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/staff/roles/revoke`, { staff_id: staffId, role, code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Messages for refusals of a role change (§6.31). */
export const ROLE_CHANGE_PROBLEMS: Record<string, string> = {
  self_grant: 'You cannot change your own roles. Ask another staff manager.',
  already_granted: 'They already have this role, or it is waiting for a second approver.',
  not_granted: 'They do not have this role any more. Reload the page.',
  last_admin: 'This would leave nobody who can manage staff. Give the role to someone else first.',
  same_person: 'A different staff manager must approve this grant.',
  not_pending: 'This grant is no longer waiting. Reload the page.',
  unknown_staff: 'This staff member could not be found. Reload the page.',
  permission_denied: 'Your roles do not allow changing staff roles.',
};

export const signOutStaff = (csrfToken: string, fetchImpl: typeof fetch = fetch) => postJson(`${ADMIN_API}/auth/sign-out`, {}, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Provider connections (THREAT-MODEL-PROVIDER-CONNECTIONS.md): status only, never a secret (PC-2). */
export interface ProviderConnectionField {
  name: string;
  label: string;
  secret: boolean;
  /** Where in the provider's own dashboard staff find this value. */
  hint: string | null;
}

export interface ProviderConnectionStatus {
  provider: string;
  label: string;
  /** "domains" or "servers": which page under "API providers" shows it. */
  category: string;
  fields: ProviderConnectionField[];
  configuredAt: string | null;
  reviewDueOn: string | null;
  pendingSince: string | null;
}

export type ProviderConnectionList = { kind: 'ok'; providers: ProviderConnectionStatus[] } | { kind: 'failed' };

function nullableString(value: unknown): string | null {
  return typeof value === 'string' ? value : null;
}

export async function fetchProviderConnections(fetchImpl: typeof fetch = fetch): Promise<ProviderConnectionList> {
  const result = await getJson(`${ADMIN_API}/provider-connections`, fetchImpl);
  const list = obj(result?.data)?.providers;
  if (result === null || result.status !== 200 || !Array.isArray(list)) return { kind: 'failed' };
  const providers: ProviderConnectionStatus[] = [];
  for (const item of list) {
    const p = obj(item);
    if (!p || typeof p.provider !== 'string' || typeof p.label !== 'string' || !Array.isArray(p.fields)) continue;
    const fields = p.fields
      .map(obj)
      .filter((f): f is Record<string, unknown> => f !== null && typeof f.name === 'string' && typeof f.label === 'string' && typeof f.secret === 'boolean')
      .map((f) => ({ name: f.name as string, label: f.label as string, secret: f.secret as boolean, hint: typeof f.hint === 'string' ? f.hint : null }));
    providers.push({
      provider: p.provider,
      label: p.label,
      category: typeof p.category === 'string' ? p.category : 'other',
      fields,
      configuredAt: nullableString(p.configured_at),
      reviewDueOn: nullableString(p.review_due_on),
      pendingSince: nullableString(p.pending_since),
    });
  }
  return { kind: 'ok', providers };
}

export const submitProviderCredential = (csrfToken: string, provider: string, fields: Record<string, string>, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/provider-connections`, { provider, fields, code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Domain costs (THREAT-MODEL-DOMAIN-REGISTRAR.md DR-12, DR-13): internal, integer minor units. */
export interface DomainCostItem {
  tld: string;
  currency: string;
  register: number;
  renew: number;
  transfer: number | null;
  restore: number | null;
  minYears: number;
  maxYears: number;
  status: string;
}

export interface CostSnapshot {
  status: string;
  reason: string | null;
  items: number;
  refused: number;
  fetchedAt: string;
}

export interface CostSyncRun {
  trigger: string;
  outcome: string;
  reason: string | null;
  attempts: number;
  startedAt: string;
  finishedAt: string;
}

/** An extension the last accepted sync could not use, and why (DR-14). */
export interface SkippedExtension {
  name: string | null;
  reason: string;
  detail: string | null;
}

/** A field path the registrar sent, never its text value (DR-16). */
export interface FeedFieldSummary {
  path: string;
  items: number;
  kinds: string[];
  min: number | null;
  max: number | null;
}

export interface DomainCosts {
  provider: string;
  /** Every registrar the page can show, first is the default (NC-9). */
  providers: string[];
  environment: string;
  canSync: boolean;
  dailyAt: string;
  pendingSince: string | null;
  nextRequestAt: string | null;
  latest: CostSnapshot | null;
  quarantined: CostSnapshot | null;
  runs: CostSyncRun[];
  items: DomainCostItem[];
  skipped: SkippedExtension[];
  feedFields: FeedFieldSummary[];
  availabilityCheck: AvailabilityCheck | null;
}

/** The latest registrar availability check (DS-13): a fixed outcome and counts, never names. */
export interface AvailabilityCheck {
  outcome: string;
  asked: number;
  answered: number;
  at: string;
}

function availabilityCheck(value: unknown): AvailabilityCheck | null {
  const a = obj(value);
  const asked = minor(a?.asked);
  const answered = minor(a?.answered);
  if (!a || typeof a.outcome !== 'string' || typeof a.at !== 'string' || asked === null || answered === null) return null;
  return { outcome: a.outcome, asked, answered, at: a.at };
}

export type DomainCostsResult = { kind: 'ok'; costs: DomainCosts } | { kind: 'failed' };

function minor(value: unknown): number | null {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0 ? value : null;
}

function snapshot(value: unknown): CostSnapshot | null {
  const s = obj(value);
  if (!s || typeof s.status !== 'string' || typeof s.fetched_at !== 'string' || minor(s.items) === null || minor(s.refused) === null) return null;
  return { status: s.status, reason: nullableString(s.reason), items: s.items as number, refused: s.refused as number, fetchedAt: s.fetched_at };
}

export async function fetchDomainCosts(fetchImpl: typeof fetch = fetch, provider?: string): Promise<DomainCostsResult> {
  const result = await getJson(`${ADMIN_API}/domain-costs${provider ? `?provider=${encodeURIComponent(provider)}` : ''}`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || typeof body.provider !== 'string' || !Array.isArray(body.items) || !Array.isArray(body.runs)) {
    return { kind: 'failed' };
  }
  const items: DomainCostItem[] = [];
  for (const raw of body.items) {
    const i = obj(raw);
    const register = minor(i?.register);
    const renew = minor(i?.renew);
    if (!i || typeof i.tld !== 'string' || typeof i.currency !== 'string' || register === null || renew === null) continue;
    items.push({
      tld: i.tld,
      currency: i.currency,
      register,
      renew,
      transfer: minor(i.transfer),
      restore: minor(i.restore),
      minYears: minor(i.min_years) ?? 1,
      maxYears: minor(i.max_years) ?? 1,
      status: typeof i.status === 'string' ? i.status : '',
    });
  }
  const runs: CostSyncRun[] = [];
  for (const raw of body.runs) {
    const r = obj(raw);
    if (!r || typeof r.trigger !== 'string' || typeof r.outcome !== 'string' || typeof r.started_at !== 'string' || typeof r.finished_at !== 'string') continue;
    runs.push({ trigger: r.trigger, outcome: r.outcome, reason: nullableString(r.reason), attempts: minor(r.attempts) ?? 1, startedAt: r.started_at, finishedAt: r.finished_at });
  }
  const skipped: SkippedExtension[] = [];
  for (const raw of Array.isArray(body.skipped) ? body.skipped : []) {
    const k = obj(raw);
    if (!k || typeof k.reason !== 'string') continue;
    skipped.push({ name: nullableString(k.name), reason: k.reason, detail: nullableString(k.detail) });
  }
  const feedFields: FeedFieldSummary[] = [];
  for (const raw of Array.isArray(body.feed_fields) ? body.feed_fields : []) {
    const f = obj(raw);
    const count = minor(f?.items);
    if (!f || typeof f.path !== 'string' || count === null) continue;
    feedFields.push({ path: f.path, items: count, kinds: strings(f.kinds), min: minor(f.min), max: minor(f.max) });
  }
  return {
    kind: 'ok',
    costs: {
      provider: body.provider,
      providers: strings(body.providers).length > 0 ? strings(body.providers) : [body.provider],
      environment: typeof body.environment === 'string' ? body.environment : '',
      canSync: body.can_sync === true,
      dailyAt: typeof body.daily_at === 'string' ? body.daily_at : '',
      pendingSince: nullableString(body.pending_since),
      nextRequestAt: nullableString(body.next_request_at),
      latest: snapshot(body.latest),
      quarantined: snapshot(body.quarantined),
      runs,
      items,
      skipped,
      feedFields,
      availabilityCheck: availabilityCheck(body.availability_check),
    },
  };
}

export const requestDomainCostSync = (csrfToken: string, fetchImpl: typeof fetch = fetch, provider?: string) =>
  postJson(`${ADMIN_API}/domain-costs/sync`, provider ? { provider } : {}, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** One read-only call of the go54 API check (GO-10): codes and a value-free shape, never a value. */
export interface ApiCheckCall {
  operation: string;
  status: number;
  outcome: string;
  content: string;
  bytes: number;
  shape: string | null;
}

export interface ApiCheck {
  checkedAt: string;
  trigger: string;
  outcome: string;
  reason: string | null;
  calls: ApiCheckCall[];
}

export interface ApiCheckState {
  connected: boolean;
  canRun: boolean;
  pendingSince: string | null;
  nextRequestAt: string | null;
  latest: ApiCheck | null;
}

export type ApiCheckResult = { kind: 'ok'; state: ApiCheckState } | { kind: 'failed' };

function apiCheck(value: unknown): ApiCheck | null {
  const c = obj(value);
  if (!c || typeof c.checked_at !== 'string' || typeof c.trigger !== 'string' || typeof c.outcome !== 'string' || !Array.isArray(c.calls)) return null;
  const calls: ApiCheckCall[] = [];
  for (const raw of c.calls) {
    const i = obj(raw);
    if (!i || typeof i.operation !== 'string' || typeof i.outcome !== 'string' || typeof i.content !== 'string') continue;
    calls.push({ operation: i.operation, status: minor(i.status) ?? 0, outcome: i.outcome, content: i.content, bytes: minor(i.bytes) ?? 0, shape: nullableString(i.shape) });
  }
  return { checkedAt: c.checked_at, trigger: c.trigger, outcome: c.outcome, reason: nullableString(c.reason), calls };
}

/** The read-only go54 API check (GO-10): the newest result and whether a new one may be asked for. */
export async function fetchGo54ApiCheck(fetchImpl: typeof fetch = fetch): Promise<ApiCheckResult> {
  const result = await getJson(`${ADMIN_API}/go54-api-check`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body) return { kind: 'failed' };
  return {
    kind: 'ok',
    state: {
      connected: body.connected === true,
      canRun: body.can_run === true,
      pendingSince: nullableString(body.pending_since),
      nextRequestAt: nullableString(body.next_request_at),
      latest: apiCheck(body.latest),
    },
  };
}

export const requestGo54ApiCheck = (csrfToken: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/go54-api-check/run`, {}, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** One extension on the Domain extensions page (DX-2 to DX-13). Prices are minor units; null = not sold online. */
export interface ExtensionRow {
  tld: string;
  featuredOrder: number | null;
  label: string;
  pinnedRegistrar: string | null;
  pinUnavailable: boolean;
  chosenRegistrar: string | null;
  /** GO-13: the only registrar allowed to sell this extension (go54 for Nigerian extensions), or null. */
  onlyRegistrar: string | null;
  offers: { registrar: string; register: number; renew: number; currency: string; newOrders: OrderLevel | null }[];
  /** The chosen registrar's one-year cost in USD cents, shown before pricing settings exist. Admin only. */
  cost: Record<string, number | null> | null;
  usd: Record<string, number | null> | null;
  ngn: Record<string, number | null> | null;
  graceDays: number;
  graceFee: number;
  redemptionDays: number;
  redemptionFee: number | null;
  /** Staff-chosen category, or null for the automatic one in categoryShown. */
  category: string | null;
  categoryShown: string;
  /** Staff prices per action in minor units (DX-14); null = markup price. */
  overrides: { usd: Record<string, number | null>; ngn: Record<string, number | null> };
  /** Staff prices not charged right now, e.g. "usd.renew" (below today's floor or not sold). */
  overridesIgnored: string[];
  /** PV-108 (1): staff have not switched WHOIS privacy off for this extension. */
  privacyOffered: boolean;
  /** PV-104: privacy is offered at checkout: switched on and the chosen registrar gives it free. */
  privacyAvailable: boolean;
  /** PV-112: every name under .ng is private by the registry; the switch does not apply. */
  privacyByRegistry: boolean;
}

export interface DomainExtensions {
  canManage: boolean;
  registrars: string[];
  labels: string[];
  categories: string[];
  /** maxProfitUsd: the DX-17 profit cap in US cents, null = no cap. */
  pricing: { markupBp: number; minMarginBp: number; usdStep: number; ngnStep: number; maxProfitUsd: number | null } | null;
  fx: { fetchedAt: string; source: string } | null;
  total: number;
  page: number;
  pageSize: number;
  rows: ExtensionRow[];
}

function priceMap(value: unknown): Record<string, number | null> | null {
  const m = obj(value);
  if (!m) return null;
  const out: Record<string, number | null> = {};
  for (const action of ['register', 'renew', 'transfer', 'restore']) out[action] = minor(m[action]);
  return out;
}

function overrideMap(value: unknown): Record<string, number | null> {
  const m = obj(value);
  const out: Record<string, number | null> = {};
  for (const action of ['register', 'renew', 'transfer']) out[action] = minor(m?.[action]);
  return out;
}

export async function fetchDomainExtensions(
  query: { q?: string; page?: number; featured?: boolean },
  fetchImpl: typeof fetch = fetch,
): Promise<{ kind: 'ok'; data: DomainExtensions } | { kind: 'failed' }> {
  const params = new URLSearchParams();
  if (query.q) params.set('q', query.q);
  if (query.page && query.page > 1) params.set('page', String(query.page));
  if (query.featured) params.set('featured', '1');
  const qs = params.toString();
  const result = await getJson(`${ADMIN_API}/domain-extensions${qs ? `?${qs}` : ''}`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.rows)) return { kind: 'failed' };
  const rows: ExtensionRow[] = [];
  for (const raw of body.rows) {
    const r = obj(raw);
    if (!r || typeof r.tld !== 'string') continue;
    const offers: ExtensionRow['offers'] = [];
    for (const o of Array.isArray(r.offers) ? r.offers : []) {
      const x = obj(o);
      const register = minor(x?.register);
      const renew = minor(x?.renew);
      if (x && typeof x.registrar === 'string' && typeof x.currency === 'string' && register !== null && renew !== null) offers.push({ registrar: x.registrar, register, renew, currency: x.currency, newOrders: orderLevel(x.new_orders) });
    }
    rows.push({
      tld: r.tld,
      featuredOrder: minor(r.featured_order),
      label: typeof r.label === 'string' ? r.label : 'none',
      pinnedRegistrar: nullableString(r.pinned_registrar),
      pinUnavailable: r.pin_unavailable === true,
      chosenRegistrar: nullableString(r.chosen_registrar),
      onlyRegistrar: nullableString(r.only_registrar),
      offers,
      cost: priceMap(r.cost),
      usd: priceMap(r.usd),
      ngn: priceMap(r.ngn),
      graceDays: minor(r.grace_days) ?? 30,
      graceFee: minor(r.grace_fee) ?? 0,
      redemptionDays: minor(r.redemption_days) ?? 30,
      redemptionFee: minor(r.redemption_fee),
      category: nullableString(r.category),
      categoryShown: typeof r.category_shown === 'string' ? r.category_shown : 'other',
      overrides: { usd: overrideMap(obj(r.overrides)?.usd), ngn: overrideMap(obj(r.overrides)?.ngn) },
      overridesIgnored: strings(r.overrides_ignored),
      privacyOffered: r.privacy_offered !== false,
      privacyAvailable: r.privacy_available === true,
      privacyByRegistry: r.privacy_by_registry === true,
    });
  }
  const p = obj(body.pricing);
  const fx = obj(body.fx);
  return {
    kind: 'ok',
    data: {
      canManage: body.can_manage === true,
      registrars: strings(body.registrars),
      labels: strings(body.labels),
      categories: strings(body.categories),
      pricing:
        p && minor(p.markup_bp) !== null
          ? {
              markupBp: minor(p.markup_bp) ?? 0,
              minMarginBp: minor(p.min_margin_bp) ?? 0,
              usdStep: minor(p.usd_step) ?? 1,
              ngnStep: minor(p.ngn_step) ?? 1,
              maxProfitUsd: minor(p.max_profit_usd),
            }
          : null,
      fx: fx && typeof fx.fetched_at === 'string' && typeof fx.source === 'string' ? { fetchedAt: fx.fetched_at, source: fx.source } : null,
      total: minor(body.total) ?? rows.length,
      page: minor(body.page) ?? 1,
      pageSize: minor(body.page_size) ?? 25,
      rows,
    },
  };
}

export type ExtensionPriceInput = { usd: Record<string, number | null>; ngn: Record<string, number | null> };

export const saveExtensionSettings = (csrfToken: string, body: Record<string, string | number | boolean | null | ExtensionPriceInput>, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/domain-extensions/settings`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const saveDomainPricing = (csrfToken: string, body: Record<string, string | number | null>, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/domain-pricing-settings`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Formats integer minor units without floating point, e.g. 123456 USD → "USD 1,234.56". */
export function formatMinor(amount: number, currency: string): string {
  const whole = Math.trunc(amount / 100).toLocaleString('en-NG');
  const cents = String(amount % 100).padStart(2, '0');
  return `${currency} ${whole}.${cents}`;
}

/** One audit event as the staff audit log shows it (identity threat model §6.24). */
export interface AuditLogEvent {
  seq: number;
  occurredAt: string;
  type: string;
  outcome: 'success' | 'failure';
  identityId: string | null;
  accountId: string | null;
  details: Record<string, string | number | boolean>;
  /** Full address: only for staff managers (T-56); others get null. */
  ip: string | null;
  ipNetwork: string | null;
  country: string | null;
  region: string | null;
  city: string | null;
  userAgent: string | null;
  device: string | null;
}

export interface AuditLogFilters {
  outcome?: '' | 'success' | 'failure';
  group?: string;
  subject?: string;
  before?: number | null;
}

export type AuditLogResult =
  | { kind: 'loaded'; head: { seq: number; hash: string }; fullContext: boolean; groups: string[]; nextBefore: number | null; events: AuditLogEvent[] }
  | { kind: 'invalid_filter' }
  | { kind: 'forbidden' }
  | { kind: 'failed' };

function auditEvent(raw: unknown): AuditLogEvent | null {
  const e = obj(raw);
  const seq = minor(e?.seq);
  if (!e || seq === null || typeof e.occurred_at !== 'string' || typeof e.type !== 'string' || (e.outcome !== 'success' && e.outcome !== 'failure')) return null;
  const details: Record<string, string | number | boolean> = {};
  for (const [key, value] of Object.entries(obj(e.details) ?? {})) {
    if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') details[key] = value;
  }
  const d = obj(e.device);
  const device =
    d && typeof d.browser === 'string' && typeof d.os === 'string' && typeof d.device_type === 'string'
      ? `${d.browser}${typeof d.browser_version === 'string' && d.browser_version !== '' ? ` ${d.browser_version}` : ''} on ${d.os} (${d.device_type})`
      : null;
  return {
    seq,
    occurredAt: e.occurred_at,
    type: e.type,
    outcome: e.outcome,
    identityId: nullableString(e.identity_id),
    accountId: nullableString(e.account_id),
    details,
    ip: nullableString(e.ip),
    ipNetwork: nullableString(e.ip_network),
    country: nullableString(e.country),
    region: nullableString(e.region),
    city: nullableString(e.city),
    userAgent: nullableString(e.user_agent),
    device,
  };
}

export async function fetchAuditLog(filters: AuditLogFilters, fetchImpl: typeof fetch = fetch): Promise<AuditLogResult> {
  const query = new URLSearchParams();
  if (filters.outcome) query.set('outcome', filters.outcome);
  if (filters.group) query.set('group', filters.group);
  if (filters.subject) query.set('subject', filters.subject);
  if (filters.before) query.set('before', String(filters.before));
  const qs = query.toString();
  const result = await getJson(`${ADMIN_API}/audit-events${qs === '' ? '' : `?${qs}`}`, fetchImpl);
  if (result?.status === 422) return { kind: 'invalid_filter' };
  if (result?.status === 403) return { kind: 'forbidden' };
  const body = obj(result?.data);
  const head = obj(body?.head);
  const headSeq = minor(head?.seq);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.events) || headSeq === null || typeof head?.hash !== 'string') return { kind: 'failed' };
  return {
    kind: 'loaded',
    head: { seq: headSeq, hash: head.hash },
    fullContext: body.full_context === true,
    groups: strings(body.groups),
    nextBefore: minor(body.next_before),
    events: body.events.map(auditEvent).filter((e): e is AuditLogEvent => e !== null),
  };
}

/** One of the staff member's own signed-in sessions (identity threat model §6.25). */
export interface StaffDeviceSession {
  id: string;
  current: boolean;
  device: string;
  location: string | null;
  ip: string | null;
  signedInAt: string;
  lastActiveAt: string;
}

export async function fetchStaffSessions(fetchImpl: typeof fetch = fetch): Promise<StaffDeviceSession[] | null> {
  const result = await getJson(`${ADMIN_API}/account/sessions`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.sessions)) return null;
  const sessions: StaffDeviceSession[] = [];
  for (const raw of body.sessions) {
    const s = obj(raw);
    if (!s || typeof s.id !== 'string' || typeof s.device !== 'string' || typeof s.signed_in_at !== 'string' || typeof s.last_active_at !== 'string') continue;
    sessions.push({
      id: s.id,
      current: s.current === true,
      device: s.device,
      location: nullableString(s.location),
      ip: nullableString(s.ip),
      signedInAt: s.signed_in_at,
      lastActiveAt: s.last_active_at,
    });
  }
  return sessions;
}

/** Each sign-out needs a fresh authenticator code (§6.25). */
export const revokeStaffSession = (csrfToken: string, session: string, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/account/sessions/revoke`, { session, code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const revokeOtherStaffSessions = (csrfToken: string, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/account/sessions/revoke-others`, { code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** §6.36: the member sets up their sign-in again from a link in their own email. */
export const resetStaffSignIn = (csrfToken: string, staffId: string, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/staff/sign-in/reset`, { staff_id: staffId, code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** T-58: a staff manager signs another member out on every device. */
export const endStaffMemberSessions = (csrfToken: string, staffId: string, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/staff/sessions/end`, { staff_id: staffId, code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** One rate on the Tax rates page (commerce threat model CD-28). */
export interface TaxRateEntry {
  taxName: string;
  rateBp: number;
  starts: string;
}

export interface TaxRates {
  canManage: boolean;
  countries: { country: string; countryName: string; current: TaxRateEntry | null; scheduled: TaxRateEntry[] }[];
  history: (TaxRateEntry & { country: string; addedBy: string })[];
  countryOptions: { code: string; name: string }[];
}

function taxEntry(value: unknown): TaxRateEntry | null {
  const e = obj(value);
  const rateBp = minor(e?.rate_bp);
  if (!e || typeof e.tax_name !== 'string' || rateBp === null || typeof e.starts !== 'string') return null;
  return { taxName: e.tax_name, rateBp, starts: e.starts };
}

export async function fetchTaxRates(fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; data: TaxRates } | { kind: 'failed' }> {
  const result = await getJson(`${ADMIN_API}/tax-rates`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.countries)) return { kind: 'failed' };
  const countries: TaxRates['countries'] = [];
  for (const raw of body.countries) {
    const c = obj(raw);
    if (!c || typeof c.country !== 'string') continue;
    const scheduled: TaxRateEntry[] = [];
    for (const s of Array.isArray(c.scheduled) ? c.scheduled : []) {
      const entry = taxEntry(s);
      if (entry) scheduled.push(entry);
    }
    countries.push({ country: c.country, countryName: typeof c.country_name === 'string' ? c.country_name : c.country, current: taxEntry(c.current), scheduled });
  }
  const history: TaxRates['history'] = [];
  for (const raw of Array.isArray(body.history) ? body.history : []) {
    const h = obj(raw);
    const entry = taxEntry(raw);
    if (h && entry && typeof h.country === 'string') history.push({ ...entry, country: h.country, addedBy: typeof h.added_by === 'string' ? h.added_by : '' });
  }
  const countryOptions: TaxRates['countryOptions'] = [];
  for (const raw of Array.isArray(body.country_options) ? body.country_options : []) {
    const o = obj(raw);
    if (o && typeof o.code === 'string' && typeof o.name === 'string') countryOptions.push({ code: o.code, name: o.name });
  }
  return { kind: 'ok', data: { canManage: body.can_manage === true, countries, history, countryOptions } };
}

export const saveTaxRate = (
  csrfToken: string,
  body: { country: string; tax_name: string; rate_bp: number; starts: string; code: string },
  fetchImpl: typeof fetch = fetch,
) => postJson(`${ADMIN_API}/tax-rates`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** One billing period of a hosting plan; amounts in kobo and cents (THREAT-MODEL-HOSTING.md HO-1). */
export interface HostingCycle {
  cycle: string;
  ngnFirst: number | null;
  ngnRenewal: number | null;
  usdFirst: number | null;
  usdRenewal: number | null;
  cost: number | null;
  costCurrency: 'NGN' | 'USD' | null;
}

export interface HostingPlan {
  id: string;
  version: string;
  slug: string;
  name: string;
  description: string;
  label: string;
  state: string;
  nextStates: string[];
  packageName: string;
  cycles: HostingCycle[];
  missing: string[];
}

export interface HostingPlans {
  canManage: boolean;
  openServers: number;
  packages: string[];
  plans: HostingPlan[];
}

const texts = (value: unknown): string[] => (Array.isArray(value) ? value.filter((v): v is string => typeof v === 'string') : []);

export async function fetchHostingPlans(fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; data: HostingPlans } | { kind: 'failed' }> {
  const result = await getJson(`${ADMIN_API}/hosting-plans`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.plans)) return { kind: 'failed' };
  const plans: HostingPlan[] = [];
  for (const raw of body.plans) {
    const p = obj(raw);
    if (!p || typeof p.id !== 'string' || typeof p.version !== 'string' || typeof p.name !== 'string' || typeof p.state !== 'string') return { kind: 'failed' };
    const cycles: HostingCycle[] = [];
    for (const rawCycle of Array.isArray(p.cycles) ? p.cycles : []) {
      const c = obj(rawCycle);
      if (!c || typeof c.cycle !== 'string') return { kind: 'failed' };
      cycles.push({
        cycle: c.cycle,
        ngnFirst: minor(c.ngn_first_minor),
        ngnRenewal: minor(c.ngn_renewal_minor),
        usdFirst: minor(c.usd_first_minor),
        usdRenewal: minor(c.usd_renewal_minor),
        cost: minor(c.cost_minor),
        costCurrency: c.cost_currency === 'NGN' || c.cost_currency === 'USD' ? c.cost_currency : null,
      });
    }
    plans.push({
      id: p.id,
      version: p.version,
      slug: typeof p.slug === 'string' ? p.slug : '',
      name: p.name,
      description: typeof p.description === 'string' ? p.description : '',
      state: p.state,
      nextStates: texts(p.next_states),
      label: typeof p.label === 'string' ? p.label : 'none',
      packageName: typeof p.package === 'string' ? p.package : '',
      cycles,
      missing: texts(p.missing),
    });
  }
  return { kind: 'ok', data: { canManage: body.can_manage === true, openServers: minor(body.open_servers) ?? 0, packages: texts(body.packages), plans } };
}

export interface HostingPlanBody {
  id: string | null;
  version: string | null;
  name: string;
  description: string;
  label: string;
  package: string;
  cycles: {
    cycle: string;
    ngn_first_minor: number;
    ngn_renewal_minor: number;
    usd_first_minor: number;
    usd_renewal_minor: number;
    cost_minor: number;
    cost_currency: string;
  }[];
  code: string;
}

export const saveHostingPlan = (csrfToken: string, body: HostingPlanBody, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/hosting-plans`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const moveHostingPlan = (csrfToken: string, body: { id: string; version: string; state: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/hosting-plans/state`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** The display order of the plans that are not retired: every ID, before and after (HO-97). */
export const orderHostingPlans = (csrfToken: string, body: { from: string[]; to: string[]; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/hosting-plans/order`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** One hosting server and what it last said about itself (THREAT-MODEL-HOSTING.md HO-2). */
export interface HostingServer {
  id: string;
  name: string;
  hostName: string;
  state: string;
  maxAccounts: number;
  maxDiskPercent: number;
  /** Disk space staff set aside for accounts, in GB (HO-3); null until set. */
  diskGb: number | null;
  accounts: number | null;
  diskPercent: number | null;
  packages: string[];
  readAt: string | null;
  readingFresh: boolean;
  lastCode: string | null;
  hasRoom: boolean;
  /** The day its WHM token runs out (HO-5); null without a token, and on test sites. */
  tokenExpiresOn: string | null;
}

export interface HostingServers {
  simulated: boolean;
  hostSuffix: string;
  servers: HostingServer[];
}

export async function fetchHostingServers(fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; data: HostingServers } | { kind: 'failed' }> {
  const result = await getJson(`${ADMIN_API}/hosting-servers`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.servers)) return { kind: 'failed' };
  const servers: HostingServer[] = [];
  for (const raw of body.servers) {
    const s = obj(raw);
    const maxAccounts = minor(s?.max_accounts);
    const maxDiskPercent = minor(s?.max_disk_percent);
    if (!s || typeof s.id !== 'string' || typeof s.name !== 'string' || typeof s.state !== 'string' || maxAccounts === null || maxDiskPercent === null) return { kind: 'failed' };
    servers.push({
      id: s.id,
      name: s.name,
      hostName: typeof s.host_name === 'string' ? s.host_name : '',
      state: s.state,
      maxAccounts,
      maxDiskPercent,
      diskGb: minor(s.disk_gb),
      accounts: minor(s.accounts),
      diskPercent: minor(s.disk_percent),
      packages: texts(s.packages),
      readAt: typeof s.read_at === 'string' ? s.read_at : null,
      readingFresh: s.reading_fresh === true,
      lastCode: typeof s.last_code === 'string' ? s.last_code : null,
      hasRoom: s.has_room === true,
      tokenExpiresOn: nullableString(s.token_expires_on),
    });
  }
  return { kind: 'ok', data: { simulated: body.simulated === true, hostSuffix: typeof body.host_suffix === 'string' ? body.host_suffix : '', servers } };
}

/** One registrar on the Existing domains page (THREAT-MODEL-EXISTING-DOMAINS.md ED-17). */
export interface RegistrarSync {
  registrar: string;
  supported: boolean;
  waiting: boolean;
  completedAt: string | null;
  lastCode: string | null;
  found: number;
  unreadable: number;
  /** ED-24, ED-28: the registrar's own automatic renewal, by count; `byHand` when it does not tell us. */
  renewals: { on: number; off: number; unknown: number; byHand: boolean; checkedAt: string | null; checkDue: boolean };
}

/** ED-24: a domain its registrar renews by itself, at Paxofi's cost. */
export interface RenewingDomain {
  id: string;
  registrar: string;
  name: string;
  expiresAt: string | null;
  withCustomer: boolean;
  turningOff: boolean;
  code: string | null;
}

/** ED-27: renewed at the registrar, and no paid renewal here explains it. */
export interface UnpaidRenewal {
  id: string;
  registrar: string;
  name: string;
  expiresBefore: string;
  expiresAt: string;
  withCustomer: boolean;
}

/** A domain in a registrar account of ours; the owner's email only masked (ED-3). */
export interface ExistingDomain {
  id: string;
  registrar: string;
  name: string;
  active: boolean;
  expiresAt: string | null;
  ownerHint: string | null;
  ownerRead: boolean;
  renewsItself: boolean | null;
  /** ED-8: a customer's confirmed email looks like the owner's. */
  matched: boolean;
  /** Set for a domain staff assigned. */
  customerName: string | null;
  customerEmail: string | null;
}

/** A domain staff want to give to a customer, or take out again (ED-11, ED-18). */
export interface DomainProposal {
  id: string;
  kind: 'link' | 'unlink';
  state: string;
  domain: string;
  registrar: string;
  expiresAt: string | null;
  ownerHint: string | null;
  customerName: string | null;
  customerEmail: string | null;
  proof: string;
  proposedByName: string | null;
  proposedAt: string;
  mine: boolean;
  code: string | null;
}

/** One domain read by name (ED-22); no result while it waits. */
export interface DomainCheck {
  registrar: string;
  name: string;
  result: string | null;
}

export interface DomainCustomer {
  accountId: string;
  accountName: string;
  ownerName: string;
  ownerEmail: string;
  ready: boolean;
}

export interface ExistingDomains {
  simulated: boolean;
  canManage: boolean;
  canLink: boolean;
  proposals: DomainProposal[];
  checks: DomainCheck[];
  /** ED-9; only for staff who may link. */
  sharedEmails: string[];
  registrars: RegistrarSync[];
  renewing: RenewingDomain[];
  unpaid: UnpaidRenewal[];
  counts: { waiting: number; hidden: number; withEmail: number; alreadyHere: number; assigned: number; matched: number };
  domains: ExistingDomain[];
  limit: number;
}

export async function fetchExistingDomains(
  filter: { state: string; registrar: string; search: string },
  fetchImpl: typeof fetch = fetch,
): Promise<{ kind: 'ok'; data: ExistingDomains } | { kind: 'failed' }> {
  const result = await getJson(`${ADMIN_API}/existing-domains?${new URLSearchParams(filter).toString()}`, fetchImpl);
  const body = obj(result?.data);
  const counts = obj(body?.counts);
  if (result === null || result.status !== 200 || !body || !counts || !Array.isArray(body.registrars) || !Array.isArray(body.domains)) return { kind: 'failed' };
  const rows = (value: unknown) => (Array.isArray(value) ? value.map(obj).flatMap((v) => (v ? [v] : [])) : []);
  const registrars: RegistrarSync[] = [];
  for (const raw of body.registrars) {
    const r = obj(raw);
    if (!r || typeof r.registrar !== 'string') return { kind: 'failed' };
    const own = obj(r.renewals);
    registrars.push({
      registrar: r.registrar,
      supported: r.supported === true,
      waiting: r.waiting === true,
      completedAt: nullableString(r.completed_at),
      lastCode: nullableString(r.last_code),
      found: minor(r.found) ?? 0,
      unreadable: minor(r.unreadable) ?? 0,
      renewals: { on: minor(own?.on) ?? 0, off: minor(own?.off) ?? 0, unknown: minor(own?.unknown) ?? 0, byHand: own?.by_hand === true, checkedAt: nullableString(own?.checked_at), checkDue: own?.check_due === true },
    });
  }
  const domains: ExistingDomain[] = [];
  for (const raw of body.domains) {
    const d = obj(raw);
    if (!d || typeof d.id !== 'string' || typeof d.name !== 'string' || typeof d.registrar !== 'string') return { kind: 'failed' };
    domains.push({
      id: d.id,
      registrar: d.registrar,
      name: d.name,
      active: d.active === true,
      expiresAt: nullableString(d.expires_at),
      ownerHint: nullableString(d.owner_hint),
      ownerRead: d.owner_read === true,
      renewsItself: typeof d.renews_itself === 'boolean' ? d.renews_itself : null,
      matched: d.matched === true,
      customerName: nullableString(d.customer_name),
      customerEmail: nullableString(d.customer_email),
    });
  }
  const list = (value: unknown) => (Array.isArray(value) ? value.map(obj) : []);
  return {
    kind: 'ok',
    data: {
      simulated: body.simulated === true,
      canManage: body.can_manage === true,
      canLink: body.can_link === true,
      proposals: list(body.proposals).flatMap((p) =>
        p && typeof p.id === 'string' && (p.kind === 'link' || p.kind === 'unlink') && typeof p.state === 'string' && typeof p.domain === 'string' && typeof p.registrar === 'string' && typeof p.proof === 'string' && typeof p.proposed_at === 'string'
          ? [
              {
                id: p.id,
                kind: p.kind,
                state: p.state,
                domain: p.domain,
                registrar: p.registrar,
                expiresAt: nullableString(p.expires_at),
                ownerHint: nullableString(p.owner_hint),
                customerName: nullableString(p.customer_name),
                customerEmail: nullableString(p.customer_email),
                proof: p.proof,
                proposedByName: nullableString(p.proposed_by_name),
                proposedAt: p.proposed_at,
                mine: p.mine === true,
                code: nullableString(p.code),
              },
            ]
          : [],
      ),
      checks: list(body.checks).flatMap((c) => (c && typeof c.registrar === 'string' && typeof c.name === 'string' ? [{ registrar: c.registrar, name: c.name, result: nullableString(c.result) }] : [])),
      sharedEmails: Array.isArray(body.shared_emails) ? body.shared_emails.filter((e): e is string => typeof e === 'string') : [],
      registrars,
      renewing: rows(body.renewing).flatMap((r) =>
        typeof r.id === 'string' && typeof r.name === 'string' && typeof r.registrar === 'string'
          ? [{ id: r.id, registrar: r.registrar, name: r.name, expiresAt: nullableString(r.expires_at), withCustomer: r.with_customer === true, turningOff: r.turning_off === true, code: nullableString(r.code) }]
          : [],
      ),
      unpaid: rows(body.unpaid).flatMap((r) =>
        typeof r.id === 'string' && typeof r.name === 'string' && typeof r.registrar === 'string' && typeof r.expires_before === 'string' && typeof r.expires_at === 'string'
          ? [{ id: r.id, registrar: r.registrar, name: r.name, expiresBefore: r.expires_before, expiresAt: r.expires_at, withCustomer: r.with_customer === true }]
          : [],
      ),
      counts: { waiting: minor(counts.waiting) ?? 0, hidden: minor(counts.hidden) ?? 0, withEmail: minor(counts.with_email) ?? 0, alreadyHere: minor(counts.already_here) ?? 0, assigned: minor(counts.assigned) ?? 0, matched: minor(counts.matched) ?? 0 },
      domains,
      limit: minor(body.limit) ?? 200,
    },
  };
}

/** One registrar, or null for all of them. */
export const syncExistingDomains = (csrfToken: string, registrar: string | null, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/existing-domains/sync`, { registrar }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const hideExistingDomain = (csrfToken: string, id: string, hidden: boolean, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/existing-domains/hide`, { id, hidden }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** ED-22: the worker reads this one domain at that registrar. */
export const checkExistingDomain = (csrfToken: string, registrar: string, name: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/existing-domains/check`, { registrar, name }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export async function findDomainCustomers(csrfToken: string, search: string, fetchImpl: typeof fetch = fetch): Promise<DomainCustomer[] | null> {
  const result = await postJson(`${ADMIN_API}/existing-domains/customers`, { search }, fetchImpl, { 'X-CSRF-Token': csrfToken });
  const customers = result.kind === 'ok' ? obj(result.data)?.customers : null;
  if (!Array.isArray(customers)) return null;
  return customers.map(obj).flatMap((c) =>
    c && typeof c.account_id === 'string' && typeof c.account_name === 'string' && typeof c.owner_name === 'string' && typeof c.owner_email === 'string'
      ? [{ accountId: c.account_id, accountName: c.account_name, ownerName: c.owner_name, ownerEmail: c.owner_email, ready: c.ready === true }]
      : [],
  );
}

export const assignExistingDomain = (csrfToken: string, body: { domain_id: string; account_id: string; proof: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/existing-domains/assign`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const unassignExistingDomain = (csrfToken: string, body: { domain_id: string; proof: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/existing-domains/unassign`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const changeSharedEmail = (csrfToken: string, body: { address: string; shared: boolean; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/existing-domains/shared-email`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** ED-26: for a domain without a customer; the worker turns it off and reads it again. */
export const turnOffRenewal = (csrfToken: string, body: { id: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/existing-domains/renewal-off`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const closeUnpaidRenewal = (csrfToken: string, id: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/existing-domains/renewal-closed`, { id }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** ED-28: staff looked on the registrar's own site. */
export const recordRenewalCheck = (csrfToken: string, registrar: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/existing-domains/renewal-checked`, { registrar }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const decideExistingDomain = (csrfToken: string, body: { id: string; approve: boolean; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/existing-domains/decide`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** One hosting account (THREAT-MODEL-HOSTING.md HO-34). */
export interface HostingAccount {
  id: string;
  orderId: string;
  orderNumber: string;
  domain: string;
  plan: string;
  state: string;
  server: string;
  /** A change of plan under way, with why it waits (THREAT-MODEL-HOSTING.md HO-43). */
  change: { plan: string; state: string; code: string | null } | null;
  /** The credit of a smaller plan could not be booked. */
  creditStuck: boolean;
  /** The number of the unpaid renewal invoice (HO-44). */
  renewalInvoice: string | null;
  /** A renewal refunded in full, before or after its period started (HO-57). */
  renewalRefunded: 'before_start' | 'after_start' | null;
  /** False when the customer turned renewal off (HO-56). */
  renews: boolean;
  /** Why it is off: billing, abuse, staff (HO-53). */
  stopReasons: string[];
  /** The server does not match yet, and why the last try failed (HO-64). */
  serverWaits: boolean;
  serverCode: string | null;
  /** The open stop by staff (HO-70). */
  stop: { cause: string; note: string; by: string | null; at: string } | null;
  /** It has ended: until when the files are kept at least, whether staff keep them longer, and whether it is coming back (HO-82, HO-84, HO-85). */
  closure: { keptUntil: string; noticedAt: string | null; hold: { at: string; note: string; by: string | null } | null; comeback: string | null } | null;
  /** When the account and its files were deleted (HO-91). */
  removedAt: string | null;
  /** More days given for this paid period, and whether they still can be (HO-72). */
  extraDays: number;
  canGiveDays: boolean;
  /** Not paid in time, and still running. */
  lateAndRunning: boolean;
  userName: string;
  simulated: boolean;
  createdAt: string;
  paidUntil: string | null;
}

/** HO-51: a day on which too many services were due to be suspended, so none was. */
export interface HostingHold {
  day: string;
  wanted: number;
  running: number;
  services: { domain: string; paidUntil: string }[];
}

function parseHold(raw: unknown): HostingHold | null {
  const h = obj(raw);
  if (!h || typeof h.day !== 'string' || typeof h.wanted !== 'number' || typeof h.running !== 'number' || !Array.isArray(h.services)) return null;
  return { day: h.day, wanted: h.wanted, running: h.running, services: h.services.map((x) => ({ domain: String(obj(x)?.domain), paidUntil: String(obj(x)?.paid_until) })) };
}

function parseStop(value: unknown): HostingAccount['stop'] {
  const s = obj(value);
  return s && typeof s.cause === 'string' ? { cause: s.cause, note: String(s.note), by: nullableString(s.by), at: String(s.at) } : null;
}

function parseHostingClosure(value: unknown): HostingAccount['closure'] {
  const c = obj(value);
  if (!c || typeof c.kept_until !== 'string') return null;
  const hold = obj(c.hold);
  return {
    keptUntil: c.kept_until,
    noticedAt: nullableString(c.noticed_at),
    hold: hold ? { at: String(hold.at), note: String(hold.note), by: nullableString(hold.by) } : null,
    comeback: nullableString(c.comeback),
  };
}

/** HO-84: keeps the files of ended hosting for longer, or no longer. */
export const keepHosting = (csrfToken: string, keep: boolean, body: { service_id: string; note: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/hosting-services/${keep ? 'keep' : 'stop-keeping'}`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const stopHosting = (csrfToken: string, body: { service_id: string; cause: string; note: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/hosting-services/stop`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const liftHostingStop = (csrfToken: string, body: { service_id: string; note: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/hosting-services/lift`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const giveHostingDays = (csrfToken: string, body: { service_id: string; days: number; note: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/hosting-services/extra-days`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const releaseHostingSuspensions = (csrfToken: string, body: { day: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/hosting-suspensions/release`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export async function fetchHostingAccounts(domain: string, fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; accounts: HostingAccount[]; limit: number; hold: HostingHold | null } | { kind: 'failed' }> {
  const result = await getJson(`${ADMIN_API}/hosting-services?${new URLSearchParams({ domain }).toString()}`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.services)) return { kind: 'failed' };
  const accounts: HostingAccount[] = [];
  for (const raw of body.services) {
    const s = obj(raw);
    if (!s || typeof s.id !== 'string' || typeof s.domain !== 'string' || typeof s.state !== 'string') return { kind: 'failed' };
    accounts.push({
      id: s.id,
      orderId: String(s.order_id),
      orderNumber: String(s.order_number),
      domain: s.domain,
      plan: String(s.plan),
      state: s.state,
      change: typeof (s.change as { plan?: unknown } | null | undefined)?.plan === 'string' ? (s.change as { plan: string; state: string; code: string | null }) : null,
      creditStuck: s.credit_stuck === true,
      renewalInvoice: typeof s.renewal_invoice === 'string' ? s.renewal_invoice : null,
      renewalRefunded: s.renewal_refunded === 'before_start' || s.renewal_refunded === 'after_start' ? s.renewal_refunded : null,
      renews: s.renews !== false,
      stopReasons: Array.isArray(s.stop_reasons) ? s.stop_reasons.map(String) : [],
      serverWaits: s.server_waits === true,
      serverCode: nullableString(s.server_code),
      stop: parseStop(s.stop),
      closure: parseHostingClosure(s.closure),
      removedAt: nullableString(s.removed_at),
      extraDays: typeof s.extra_days === 'number' ? s.extra_days : 0,
      canGiveDays: s.can_give_days === true,
      lateAndRunning: s.late_and_running === true,
      server: String(s.server),
      userName: String(s.user_name),
      simulated: s.simulated === true,
      createdAt: String(s.created_at),
      paidUntil: nullableString(s.paid_until),
    });
  }
  return { kind: 'ok', accounts, limit: minor(body.limit) ?? 100, hold: parseHold(body.hold) };
}

/** Ended hosting that may be deleted, and what staff approved lately (THREAT-MODEL-HOSTING.md HO-83). */
export interface HostingDeletions {
  ready: { serviceId: string; domain: string; plan: string; server: string; endedAt: string; noticedAt: string; backupOn: string | null; lastCode: string | null; ownStop: boolean }[];
  recent: { domain: string; state: string; approvedBy: string | null; changedAt: string }[];
  switchedOn: boolean;
  perDay: number;
  leftToday: number;
}

export async function fetchHostingDeletions(fetchImpl: typeof fetch = fetch): Promise<HostingDeletions | null> {
  const result = await getJson(`${ADMIN_API}/hosting-deletions`, fetchImpl);
  const body = obj(result?.data);
  if (result?.status !== 200 || !body || !Array.isArray(body.ready) || !Array.isArray(body.recent)) return null;
  return {
    ready: body.ready.map(obj).flatMap((r) =>
      typeof r?.service_id === 'string'
        ? [{ serviceId: r.service_id, domain: String(r.domain), plan: String(r.plan), server: String(r.server), endedAt: String(r.ended_at), noticedAt: String(r.noticed_at), backupOn: nullableString(r.backup_on), lastCode: nullableString(r.last_code), ownStop: r.own_stop === true }]
        : [],
    ),
    recent: body.recent.map(obj).flatMap((r) => (r ? [{ domain: String(r.domain), state: String(r.state), approvedBy: nullableString(r.approved_by), changedAt: String(r.changed_at) }] : [])),
    switchedOn: body.switched_on === true,
    perDay: minor(body.per_day) ?? 0,
    leftToday: minor(body.left_today) ?? 0,
  };
}

/** HO-83: only stores the approval; the account is looked at again before it is deleted. */
export const approveHostingDeletions = (csrfToken: string, body: { service_ids: string[]; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/hosting-deletions/approve`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const saveHostingServer = (
  csrfToken: string,
  body: { id: string | null; name: string; host_name?: string; max_accounts: number; max_disk_percent: number; disk_gb: number; code: string },
  fetchImpl: typeof fetch = fetch,
) => postJson(`${ADMIN_API}/hosting-servers`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const moveHostingServer = (csrfToken: string, body: { id: string; state: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/hosting-servers/state`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** One gateway and currency on the Payment fees page (THREAT-MODEL-PAYMENTS.md PY-20). */
export interface PaymentFeeSetting {
  gateway: string;
  gatewayLabel: string;
  currency: 'NGN' | 'USD';
  enabled: boolean;
  percentBp: number;
  flatMinor: number;
  flatWaivedBelowMinor: number | null;
  capMinor: number | null;
  updatedAt: string | null;
  examples: { amount: number; fee: number }[];
}

export interface PaymentFees {
  canManage: boolean;
  limits: { maxPercentBp: number; maxFlatMinor: number; maxWaivedBelowMinor: number; maxCapMinor: number };
  settings: PaymentFeeSetting[];
}

export async function fetchPaymentFees(fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; data: PaymentFees } | { kind: 'failed' }> {
  const result = await getJson(`${ADMIN_API}/payment-fees`, fetchImpl);
  const body = obj(result?.data);
  const limits = obj(body?.limits);
  if (result === null || result.status !== 200 || !body || !limits || !Array.isArray(body.settings)) return { kind: 'failed' };
  const settings: PaymentFeeSetting[] = [];
  for (const raw of body.settings) {
    const s = obj(raw);
    const percentBp = minor(s?.percent_bp);
    const flatMinor = minor(s?.flat_minor);
    if (!s || typeof s.gateway !== 'string' || (s.currency !== 'NGN' && s.currency !== 'USD') || percentBp === null || flatMinor === null) continue;
    const examples: PaymentFeeSetting['examples'] = [];
    for (const e of Array.isArray(s.examples) ? s.examples : []) {
      const amount = minor(obj(e)?.amount);
      const fee = minor(obj(e)?.fee);
      if (amount !== null && fee !== null) examples.push({ amount, fee });
    }
    settings.push({
      gateway: s.gateway,
      gatewayLabel: typeof s.gateway_label === 'string' ? s.gateway_label : s.gateway,
      currency: s.currency,
      enabled: s.enabled === true,
      percentBp,
      flatMinor,
      flatWaivedBelowMinor: minor(s.flat_waived_below_minor),
      capMinor: minor(s.cap_minor),
      updatedAt: typeof s.updated_at === 'string' ? s.updated_at : null,
      examples,
    });
  }
  return {
    kind: 'ok',
    data: {
      canManage: body.can_manage === true,
      limits: {
        maxPercentBp: minor(limits.max_percent_bp) ?? 0,
        maxFlatMinor: minor(limits.max_flat_minor) ?? 0,
        maxWaivedBelowMinor: minor(limits.max_waived_below_minor) ?? 0,
        maxCapMinor: minor(limits.max_cap_minor) ?? 0,
      },
      settings,
    },
  };
}

export const savePaymentFee = (
  csrfToken: string,
  body: {
    gateway: string;
    currency: string;
    enabled: boolean;
    percent_bp: number;
    flat_minor: number;
    flat_waived_below_minor: number | null;
    cap_minor: number | null;
    code: string;
  },
  fetchImpl: typeof fetch = fetch,
) => postJson(`${ADMIN_API}/payment-fees`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** The Seller details page (THREAT-MODEL-PAYMENTS.md PD-4, PD-10): printed on every invoice and credit note. */
export interface SellerDetailsValues {
  name: string;
  addressLines: string[];
  rc: string;
  tin: string;
  vat: string;
  email: string;
}

export interface SellerDetailsView {
  canManage: boolean;
  complete: boolean;
  details: SellerDetailsValues | null;
  updatedAt: string | null;
}

export async function fetchSellerDetails(fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; data: SellerDetailsView } | { kind: 'failed' }> {
  const result = await getJson(`${ADMIN_API}/seller-details`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || typeof body.can_manage !== 'boolean' || typeof body.complete !== 'boolean') return { kind: 'failed' };
  const d = obj(body.details);
  let details: SellerDetailsValues | null = null;
  if (d) {
    const text = (v: unknown): string => (typeof v === 'string' ? v : '');
    const lines = Array.isArray(d.address_lines) ? d.address_lines.filter((l): l is string => typeof l === 'string') : [];
    details = { name: text(d.name), addressLines: lines, rc: text(d.rc), tin: text(d.tin), vat: text(d.vat), email: text(d.email) };
  }
  return { kind: 'ok', data: { canManage: body.can_manage, complete: body.complete, details, updatedAt: nullableString(body.updated_at) } };
}

export const saveSellerDetails = (
  csrfToken: string,
  body: { name: string; address_lines: string[]; rc: string; tin: string; vat: string; email: string; code: string },
  fetchImpl: typeof fetch = fetch,
) => postJson(`${ADMIN_API}/seller-details`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** The Domain search page (THREAT-MODEL-DOMAIN-SEARCH.md DS-21 to DS-23). */
export interface DomainSearchLookup {
  tld: string;
  onSale: boolean;
  inSearch: boolean;
  featured: boolean;
  mode: string;
  whoisServer: string | null;
  whoisPhrase: string | null;
}

export interface DomainSearchAdminView {
  canManage: boolean;
  chosen: boolean;
  onSale: number;
  settings: { searchTlds: string[]; maxIdeas: number; prefixes: string[]; suffixes: string[] };
  limits: { searchTlds: number; perSearch: number; maxIdeas: number; words: number };
  modes: string[];
  extensions: DomainSearchLookup[];
}

export async function fetchDomainSearchAdmin(fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; data: DomainSearchAdminView } | { kind: 'failed' }> {
  const result = await getJson(`${ADMIN_API}/domain-search`, fetchImpl);
  const body = obj(result?.data);
  const settings = obj(body?.settings);
  const limits = obj(body?.limits);
  if (result === null || result.status !== 200 || !body || !settings || !limits || !Array.isArray(body.extensions)) return { kind: 'failed' };
  const extensions: DomainSearchLookup[] = [];
  for (const raw of body.extensions) {
    const e = obj(raw);
    if (!e || typeof e.tld !== 'string' || typeof e.mode !== 'string') continue;
    extensions.push({
      tld: e.tld,
      onSale: e.on_sale === true,
      inSearch: e.in_search === true,
      featured: e.featured === true,
      mode: e.mode,
      whoisServer: typeof e.whois_server === 'string' ? e.whois_server : null,
      whoisPhrase: typeof e.whois_phrase === 'string' ? e.whois_phrase : null,
    });
  }
  const num = (v: unknown, fallback: number) => minor(v) ?? fallback;
  return {
    kind: 'ok',
    data: {
      canManage: body.can_manage === true,
      chosen: body.chosen === true,
      onSale: num(body.on_sale, 0),
      settings: { searchTlds: strings(settings.search_tlds), maxIdeas: num(settings.max_ideas, 20), prefixes: strings(settings.prefixes), suffixes: strings(settings.suffixes) },
      limits: { searchTlds: num(limits.search_tlds, 20), perSearch: num(limits.per_search, 12), maxIdeas: num(limits.max_ideas, 30), words: num(limits.words, 12) },
      modes: strings(body.modes),
      extensions,
    },
  };
}

export const saveDomainSearchSettings = (
  csrfToken: string,
  body: { search_tlds: string[]; max_ideas: number; prefixes: string[]; suffixes: string[] },
  fetchImpl: typeof fetch = fetch,
) => postJson(`${ADMIN_API}/domain-search/settings`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const saveDomainLookup = (
  csrfToken: string,
  body: { tld: string; mode: string; whois_server: string | null; whois_phrase: string | null; code?: string },
  fetchImpl: typeof fetch = fetch,
) => postJson(`${ADMIN_API}/domain-search/lookup`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** One source's answer in "Test a lookup" (THREAT-MODEL-DOMAIN-SEARCH.md DS-28). */
export interface LookupTestSource {
  source: string;
  status: string;
  server: string | null;
  reason: string | null;
  ms: number;
  reply: string | null;
}

export type LookupTestResult =
  | { kind: 'pending' }
  | { kind: 'expired' }
  | { kind: 'done'; domain: string; mode: string; sources: LookupTestSource[] }
  | { kind: 'failed' };

export const startLookupTest = (csrfToken: string, domain: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/domain-search/test`, { domain }, fetchImpl, { 'X-CSRF-Token': csrfToken });

export async function fetchLookupTest(id: string, fetchImpl: typeof fetch = fetch): Promise<LookupTestResult> {
  const result = await getJson(`${ADMIN_API}/domain-search/test?id=${encodeURIComponent(id)}`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body) return { kind: 'failed' };
  if (body.status === 'pending') return { kind: 'pending' };
  if (body.status !== 'done') return { kind: 'expired' };
  const sources: LookupTestSource[] = [];
  for (const raw of Array.isArray(body.sources) ? body.sources : []) {
    const r = obj(raw);
    if (!r || typeof r.source !== 'string' || typeof r.status !== 'string') continue;
    sources.push({
      source: r.source,
      status: r.status,
      server: nullableString(r.server),
      reason: nullableString(r.reason),
      ms: minor(r.ms) ?? 0,
      reply: nullableString(r.reply),
    });
  }
  return { kind: 'done', domain: typeof body.domain === 'string' ? body.domain : '', mode: typeof body.mode === 'string' ? body.mode : 'auto', sources };
}

/** Lookup coverage and health (DS-29 to DS-31). */
export interface SelfTestVerdict {
  verdict: string;
  reason: string | null;
  server: string | null;
}

export interface LookupCoverageRow {
  tld: string;
  onSale: boolean;
  mode: string;
  rdapServer: string | null;
  whoisServer: string | null;
  whoisAsked: boolean;
  registrar: boolean;
  /** A private extension (DS-33): the parent registry's RDAP and WHOIS do not cover names under it. */
  private: boolean;
  dnsOnly: boolean;
  last: { source: string; server: string | null; at: string } | null;
  selfTest: { at: string; sources: Record<string, SelfTestVerdict> } | null;
}

export interface LookupHealthRow {
  source: string;
  server: string | null;
  answered: number;
  unknown: number;
  failed: number;
  lastFailure: string | null;
  lastFailureAt: string | null;
}

export interface LookupCoverageView {
  extensions: LookupCoverageRow[];
  health: LookupHealthRow[];
  registrar: { outcome: string; asked: number; answered: number; at: string } | null;
  selfTest: { startedAt: string; total: number; pending: number } | null;
}

export async function fetchLookupCoverage(fetchImpl: typeof fetch = fetch): Promise<{ kind: 'ok'; data: LookupCoverageView } | { kind: 'failed' }> {
  const result = await getJson(`${ADMIN_API}/domain-search/coverage`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.extensions)) return { kind: 'failed' };
  const extensions: LookupCoverageRow[] = [];
  for (const raw of body.extensions) {
    const e = obj(raw);
    if (!e || typeof e.tld !== 'string') continue;
    const last = obj(e.last);
    const self = obj(e.self_test);
    const verdicts: Record<string, SelfTestVerdict> = {};
    for (const [source, rawVerdict] of Object.entries(obj(self?.sources) ?? {})) {
      const v = obj(rawVerdict);
      if (v && typeof v.verdict === 'string') verdicts[source] = { verdict: v.verdict, reason: nullableString(v.reason), server: nullableString(v.server) };
    }
    extensions.push({
      tld: e.tld,
      onSale: e.on_sale === true,
      mode: typeof e.mode === 'string' ? e.mode : 'auto',
      rdapServer: nullableString(e.rdap_server),
      whoisServer: nullableString(e.whois_server),
      whoisAsked: e.whois_asked === true,
      registrar: e.registrar === true,
      private: e.private === true,
      dnsOnly: e.dns_only === true,
      last: last && typeof last.source === 'string' && typeof last.at === 'string' ? { source: last.source, server: nullableString(last.server), at: last.at } : null,
      selfTest: self && typeof self.at === 'string' ? { at: self.at, sources: verdicts } : null,
    });
  }
  const health: LookupHealthRow[] = [];
  for (const raw of Array.isArray(body.health) ? body.health : []) {
    const h = obj(raw);
    if (!h || typeof h.source !== 'string') continue;
    health.push({
      source: h.source,
      server: nullableString(h.server),
      answered: minor(h.answered) ?? 0,
      unknown: minor(h.unknown) ?? 0,
      failed: minor(h.failed) ?? 0,
      lastFailure: nullableString(h.last_failure),
      lastFailureAt: nullableString(h.last_failure_at),
    });
  }
  const registrar = obj(body.registrar);
  const selfTest = obj(body.self_test);
  return {
    kind: 'ok',
    data: {
      extensions,
      health,
      registrar:
        registrar && typeof registrar.outcome === 'string' && typeof registrar.at === 'string'
          ? { outcome: registrar.outcome, asked: minor(registrar.asked) ?? 0, answered: minor(registrar.answered) ?? 0, at: registrar.at }
          : null,
      selfTest:
        selfTest && typeof selfTest.started_at === 'string'
          ? { startedAt: selfTest.started_at, total: minor(selfTest.total) ?? 0, pending: minor(selfTest.pending) ?? 0 }
          : null,
    },
  };
}

/** Catalogue settings file (THREAT-MODEL-DOMAIN-PRICING.md DX-15): the export as JSON text, or null when it failed. */
export async function exportCatalogueSettings(fetchImpl: typeof fetch = fetch): Promise<string | null> {
  const result = await getJson(`${ADMIN_API}/catalogue-settings/export`, fetchImpl);
  if (result === null || result.status !== 200 || !obj(result.data)) return null;
  return JSON.stringify(result.data, null, 2);
}

export interface CatalogueImportSummary {
  pricing: boolean;
  extensionsSaved: number;
  extensionsSkipped: { tld: string; reason: string }[];
  search: boolean;
  lookupsSaved: number;
}

export function readImportSummary(data: unknown): CatalogueImportSummary | null {
  const d = obj(data);
  if (!d) return null;
  const skipped: CatalogueImportSummary['extensionsSkipped'] = [];
  for (const raw of Array.isArray(d.extensions_skipped) ? d.extensions_skipped : []) {
    const r = obj(raw);
    if (r && typeof r.tld === 'string' && typeof r.reason === 'string') skipped.push({ tld: r.tld, reason: r.reason });
  }
  return {
    pricing: d.pricing === true,
    extensionsSaved: minor(d.extensions_saved) ?? 0,
    extensionsSkipped: skipped,
    search: d.search === true,
    lookupsSaved: minor(d.lookups_saved) ?? 0,
  };
}

export const importCatalogueSettings = (csrfToken: string, settings: unknown, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/catalogue-settings/import`, { settings, code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** One order in the staff Orders list (payments threat model PY-21). */
export interface AdminOrderRow {
  id: string;
  number: string;
  status: string;
  currency: 'NGN' | 'USD';
  totalMinor: number;
  placedAt: string;
  flagged: boolean;
  accountId: string;
  invoiceNumber: string | null;
  invoiceStatus: string | null;
  attempts: number;
  lastAttemptState: string | null;
  ownerName: string | null;
  ownerEmail: string | null;
  /** Payments ER-10: a refund made in a gateway's dashboard that is not yet recorded here. */
  outsideRefund: boolean;
  /** Provisioning PV-48: a job on this order waits for staff. */
  needsStaff: boolean;
  /** A refund on this order failed, so the money may not have gone back even if the invoice says refunded. */
  refundFailed: boolean;
  /** A refund got no final answer from the gateway; two staff members say whether it was paid (payments PS-2). */
  refundUndecided: boolean;
}

export interface AdminOrderFilters {
  status: string;
  attention: boolean;
  q: string;
  before: string | null;
}

export type AdminOrdersResult =
  | { kind: 'loaded'; statuses: string[]; nextBefore: string | null; orders: AdminOrderRow[] }
  | { kind: 'invalid_filter' }
  | { kind: 'forbidden' }
  | { kind: 'throttled' }
  | { kind: 'failed' };

function currency(value: unknown): 'NGN' | 'USD' | null {
  return value === 'NGN' || value === 'USD' ? value : null;
}

function orderRow(raw: unknown): AdminOrderRow | null {
  const o = obj(raw);
  const totalMinor = minor(o?.total_minor);
  const cur = currency(o?.currency);
  if (!o || typeof o.id !== 'string' || typeof o.number !== 'string' || typeof o.status !== 'string' || typeof o.placed_at !== 'string' || typeof o.account_id !== 'string' || totalMinor === null || cur === null) return null;
  return {
    id: o.id,
    number: o.number,
    status: o.status,
    currency: cur,
    totalMinor,
    placedAt: o.placed_at,
    flagged: o.flagged_for_review === true,
    accountId: o.account_id,
    invoiceNumber: nullableString(o.invoice_number),
    invoiceStatus: nullableString(o.invoice_status),
    attempts: minor(o.attempts) ?? 0,
    lastAttemptState: nullableString(o.last_attempt_state),
    ownerName: nullableString(o.owner_name),
    ownerEmail: nullableString(o.owner_email),
    outsideRefund: o.outside_refund === true,
    needsStaff: o.needs_staff === true,
    refundFailed: o.refund_failed === true,
    refundUndecided: o.refund_undecided === true,
  };
}

export async function fetchAdminOrders(filters: AdminOrderFilters, fetchImpl: typeof fetch = fetch): Promise<AdminOrdersResult> {
  const query = new URLSearchParams();
  if (filters.status) query.set('status', filters.status);
  if (filters.attention) query.set('attention', '1');
  if (filters.q) query.set('q', filters.q);
  if (filters.before) query.set('before', filters.before);
  const qs = query.toString();
  const result = await getJson(`${ADMIN_API}/orders${qs === '' ? '' : `?${qs}`}`, fetchImpl);
  if (result?.status === 422) return { kind: 'invalid_filter' };
  if (result?.status === 403) return { kind: 'forbidden' };
  if (result?.status === 429) return { kind: 'throttled' };
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.orders)) return { kind: 'failed' };
  return {
    kind: 'loaded',
    statuses: strings(body.statuses),
    nextBefore: nullableString(body.next_before),
    orders: body.orders.map(orderRow).filter((o): o is AdminOrderRow => o !== null),
  };
}

export interface AdminOrderLine {
  domain: string;
  /** domain_register, domain_renew, domain_transfer_in, hosting_create, hosting_change or hosting_renew. */
  kind: string;
  years: number;
  priceMinor: number;
  taxMinor: number;
  totalMinor: number;
  registrar: string;
  /** PV-318: the registrar the line was priced at, when a failover moved it; null when it did not move. */
  pricedRegistrar: string | null;
  /** THREAT-MODEL-HOSTING.md HO-7: a hosting line's plan, period and where its domain comes from; null for a domain. */
  hosting: { plan: string; cycle: string; domainSource: string } | null;
  /** PV-109: what the domain is registered with; anything but `public` reads as private (PV-102). */
  whoisPrivacy: 'private' | 'public';
  /** PV-108 (2): staff switched the line to private. */
  whoisStaffPrivate: boolean;
}

export interface AdminPaymentAttempt {
  reference: string;
  gateway: string;
  state: string;
  currency: 'NGN' | 'USD';
  amountMinor: number;
  surchargeMinor: number;
  paidMinor: number | null;
  paidCurrency: 'NGN' | 'USD' | null;
  gatewayFeeMinor: number | null;
  gatewayTransactionId: string | null;
  failureReason: string | null;
  createdAt: string;
  paidAt: string | null;
  stateChangedAt: string;
  /** What may still be refunded on this payment (PY-26); null when it cannot be refunded. */
  refundableMinor: number | null;
  /** Payments ER-7, ER-8: the outside-refund check; null when none was ever asked for. */
  refundCheck: RefundCheckStatus | null;
}

export type RefundCheckResult = 'none' | 'found' | 'unverifiable' | 'failed' | 'no_transaction';

export interface RefundCheckStatus {
  /** Waiting for the payments worker's next run. */
  queued: boolean;
  requestedAt: string | null;
  lastCheckedAt: string | null;
  lastResult: RefundCheckResult | null;
  lastError: string | null;
}

const CHECK_RESULTS: readonly RefundCheckResult[] = ['none', 'found', 'unverifiable', 'failed', 'no_transaction'];

function refundCheckStatus(raw: unknown): RefundCheckStatus | null {
  const c = obj(raw);
  if (!c) return null;
  return {
    queued: c.queued === true,
    requestedAt: nullableString(c.requested_at),
    lastCheckedAt: nullableString(c.last_checked_at),
    lastResult: CHECK_RESULTS.includes(c.last_result as RefundCheckResult) ? (c.last_result as RefundCheckResult) : null,
    lastError: nullableString(c.last_error),
  };
}

/** ER-7: asks the payments worker to check one payment for outside refunds on its next run. */
export const requestRefundCheck = (csrfToken: string, paymentReference: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/refunds/external-check`, { payment_reference: paymentReference }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Payments SC-2: why staff cancelled an unpaid order; the server keeps the same fixed list. */
export const ORDER_CANCEL_REASONS = [
  { code: 'customer_request', label: 'Customer request' },
  { code: 'duplicate_order', label: 'Duplicate order' },
  { code: 'pricing_error', label: 'Pricing error' },
  { code: 'suspected_fraud', label: 'Suspected fraud' },
  { code: 'other', label: 'Other' },
] as const;

/** Payments SC-1: cancels an unpaid order under the customer's rules, with the member's fresh code. */
export const cancelOrderAsStaff = (csrfToken: string, body: { order_id: string; reason: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/orders/cancel`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Provisioning PV-60: why staff released an order held for fraud review; the server keeps the same fixed list. */
export const FRAUD_RELEASE_REASONS = [
  { code: 'customer_confirmed', label: 'Confirmed with the customer' },
  { code: 'payment_confirmed', label: 'Payment confirmed with the gateway' },
  { code: 'known_customer', label: 'Known customer' },
  { code: 'other', label: 'Other' },
] as const;

/** Provisioning PV-60 to PV-62: releases a held order for delivery, with the member's fresh code. */
export const releaseHeldOrder = (csrfToken: string, body: { order_id: string; reason: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/orders/release`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** ER-9: per gateway, the webhook URL and the last genuine and rejected webhook. */
export interface GatewayWebhookStatus {
  gateway: string;
  webhookUrl: string;
  lastGenuineAt: string | null;
  lastGenuineEvent: string | null;
  lastRejectedAt: string | null;
  lastRejectedReason: string | null;
}

export async function fetchWebhookStatus(fetchImpl: typeof fetch = fetch): Promise<GatewayWebhookStatus[] | null> {
  const result = await getJson(`${ADMIN_API}/payment-gateways/webhooks`, fetchImpl);
  const body = obj(result?.data);
  if (!body || !Array.isArray(body.gateways)) return null;
  return body.gateways.flatMap((raw): GatewayWebhookStatus[] => {
    const g = obj(raw);
    if (!g || typeof g.gateway !== 'string' || typeof g.webhook_url !== 'string') return [];
    return [
      {
        gateway: g.gateway,
        webhookUrl: g.webhook_url,
        lastGenuineAt: nullableString(g.last_genuine_at),
        lastGenuineEvent: nullableString(g.last_genuine_event),
        lastRejectedAt: nullableString(g.last_rejected_at),
        lastRejectedReason: nullableString(g.last_rejected_reason),
      },
    ];
  });
}

/** One refund as the order detail shows it (PY-26): never the internal note. */
export interface AdminOrderRefund {
  id: string;
  /** Null for a credit return: an invoice paid from account credit has no payment (payments RC-1). */
  paymentReference: string | null;
  state: string;
  destination: string;
  reason: string;
  amountMinor: number;
  currency: 'NGN' | 'USD';
  creditNoteId: string | null;
  creditNoteNumber: string | null;
  failureReason: string | null;
  requestedAt: string;
  completedAt: string | null;
  /** PV-40: an automatic refund of lines that could not be delivered. */
  automatic: boolean;
}

/** PV-38, PV-40: what the automatic refund of undelivered lines did for an order, once it ran. */
export interface AdminOrderCompensation {
  outcome: 'requested' | 'nothing_left' | 'needs_staff';
  code: string | null;
  refundId: string | null;
  amountMinor: number | null;
  currency: 'NGN' | 'USD' | null;
  createdAt: string;
}

/** A refund made in a gateway's dashboard, not through PaxofiCloud (THREAT-MODEL-PAYMENTS.md §13). */
export interface AdminOutsideRefund {
  paymentReference: string;
  gateway: string;
  gatewayRefundId: string;
  amountMinor: number;
  currency: 'NGN' | 'USD';
  status: 'pending' | 'completed' | 'failed';
  firstSeenAt: string;
  /** ER-13: the credit note it was recorded with; null while it is not in the books. */
  recordedCreditNote: string | null;
  /** ER-11: asked to be recorded and waiting for a second approver. */
  awaitingApproval: boolean;
}

/** One provisioning job of an order and its timeline (THREAT-MODEL-PROVISIONING.md PV-12, PV-13). */
export interface AdminProvisioningJob {
  id: string;
  lineNo: number;
  domain: string;
  kind: string;
  state: 'queued' | 'running' | 'retry_wait' | 'succeeded' | 'failed' | 'needs_staff';
  attempts: number;
  /** PV-7: the last attempt may have reached the provider. */
  uncertain: boolean;
  /** PV-28: a member approved this job's price; the loss guard is skipped for it. */
  lossApproved: boolean;
  /** PV-32: the staff actions this job allows (only while it needs staff). */
  actions: StaffJobAction[];
  nextAttemptAt: string | null;
  lastCode: string | null;
  providerRef: string | null;
  events: { at: string; event: string; attempt: number; code: string | null }[];
}

export const STAFF_JOB_ACTIONS = ['retry', 'approve_price', 'register_again', 'give_up'] as const;
export type StaffJobAction = (typeof STAFF_JOB_ACTIONS)[number];

/** Provisioning PV-25: one action on a job that needs staff, with the member's own fresh code. */
export const actOnProvisioningJob = (
  csrfToken: string,
  body: { job_id: string; action: StaffJobAction; confirm_not_registered: boolean; code: string },
  fetchImpl: typeof fetch = fetch,
) => postJson(`${ADMIN_API}/orders/jobs/action`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Provisioning PV-108 (2): switch a waiting job's line to WHOIS privacy, with a reason. There is no switch to public. */
export const makeJobLinePrivate = (csrfToken: string, body: { job_id: string; reason: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/orders/jobs/make-private`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Provisioning PV-123: a registered domain of the order, with its WHOIS privacy and the last change's code. */
export interface AdminOrderDomain extends OwnedDomain {
  registrar: string;
  simulated: boolean;
  lastCode: string | null;
  /** PV-305: the expiry we hold; expiresAt is the earlier of it and a recent registrar date. */
  ourExpiresAt: string;
  /** PV-339: the open abuse hold, in full for staff. */
  abuseHold: AdminAbuseHold | null;
}

/** PV-336 to PV-338: an open abuse hold as staff see it. */
export interface AdminAbuseHold {
  id: string;
  category: AbuseCategory;
  reason: string;
  placedBy: string;
  placedAt: string;
  registrarHoldBy: string | null;
  registrarHoldAt: string | null;
}

export const ABUSE_HOLD_CATEGORIES: readonly { value: AbuseCategory; label: string }[] = [
  { value: 'phishing', label: 'Phishing' },
  { value: 'malware', label: 'Malware' },
  { value: 'botnet', label: 'Botnet' },
  { value: 'spam', label: 'Spam' },
  { value: 'illegal_content', label: 'Illegal content' },
  { value: 'fraud', label: 'Fraud' },
  { value: 'other', label: 'Other breach of the AUP' },
];

function abuseHoldOf(value: unknown): AdminAbuseHold | null {
  const h = typeof value === 'object' && value !== null ? (value as Record<string, unknown>) : null;
  const category = ABUSE_HOLD_CATEGORIES.find((c) => c.value === h?.category)?.value;
  if (h === null || category === undefined || typeof h.id !== 'string' || typeof h.reason !== 'string' || typeof h.placed_by !== 'string' || typeof h.placed_at !== 'string') {
    return null;
  }
  return {
    id: h.id,
    category,
    reason: h.reason,
    placedBy: h.placed_by,
    placedAt: h.placed_at,
    registrarHoldBy: typeof h.registrar_hold_by === 'string' ? h.registrar_hold_by : null,
    registrarHoldAt: typeof h.registrar_hold_at === 'string' ? h.registrar_hold_at : null,
  };
}

function orderDomainRow(raw: unknown): AdminOrderDomain | null {
  const domain = parseDomain(raw);
  const r = typeof raw === 'object' && raw !== null ? (raw as Record<string, unknown>) : null;
  if (domain === null || r === null || typeof r.registrar !== 'string') return null;
  const change = typeof r.change === 'object' && r.change !== null ? (r.change as Record<string, unknown>) : null;
  const code = change !== null && typeof change.code === 'string' && /^[a-z][a-z_]{0,31}$/.test(change.code) ? change.code : null;
  return {
    ...domain,
    registrar: r.registrar,
    simulated: r.simulated === true,
    lastCode: code,
    ourExpiresAt: typeof r.our_expires_at === 'string' ? r.our_expires_at : domain.expiresAt,
    abuseHold: abuseHoldOf(r.abuse_hold),
  };
}

/** Provisioning PV-123: ask for a registered domain to be made private, with a reason. There is no switch to public. */
export const makeDomainPrivate = (csrfToken: string, body: { domain_id: string; reason: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/domains/make-private`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** PV-336: put a domain on abuse hold, with a category, a reason and the member's own fresh code. */
export const placeAbuseHold = (csrfToken: string, body: { domain_id: string; category: AbuseCategory; reason: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/domains/abuse-hold`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** PV-337: record that the hold was also put on in the registrar's own dashboard. */
export const recordRegistrarHold = (csrfToken: string, body: { domain_id: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/domains/abuse-hold/registrar`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** PV-338: lift a hold; a different member from the one who placed it. */
export const releaseAbuseHold = (csrfToken: string, body: { domain_id: string; reason: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/domains/abuse-hold/release`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export interface AdminOrderDetail {
  order: {
    id: string;
    number: string;
    status: string;
    currency: 'NGN' | 'USD';
    subtotalMinor: number;
    taxMinor: number;
    totalMinor: number;
    taxName: string;
    taxRateBp: number;
    taxCountry: string;
    billingCountry: string;
    visitorCountry: string | null;
    flagged: boolean;
    placedAt: string;
    expiresAt: string;
    statusChangedAt: string;
  };
  lines: AdminOrderLine[];
  invoice: {
    number: string;
    status: string;
    totalMinor: number;
    billToName: string;
    billToCompany: string | null;
    billToCountry: string;
    issuedAt: string;
    dueAt: string;
  } | null;
  attempts: AdminPaymentAttempt[];
  refunds: AdminOrderRefund[];
  outsideRefunds: AdminOutsideRefund[];
  provisioning: AdminProvisioningJob[];
  compensation: AdminOrderCompensation | null;
  customer: { accountId: string; ownerName: string | null; ownerEmail: string | null };
  domains: AdminOrderDomain[];
  /** PV-341: signals for the transfer check; null when the order has no transfer in. */
  transferCheck: AdminTransferCheck | null;
}

export interface AdminTransferCheck {
  accountCreatedAt: string;
  firstPaidOrder: boolean;
  billingCountry: string;
  /** The country of the IP the order was placed from. */
  ipCountry: string | null;
  transfersIn24h: number;
  domainsOnHold: number;
}

function transferCheckOf(value: unknown): AdminTransferCheck | null {
  const t = typeof value === 'object' && value !== null ? (value as Record<string, unknown>) : null;
  if (t === null || typeof t.account_created_at !== 'string' || typeof t.billing_country !== 'string' || typeof t.transfers_in_24h !== 'number' || typeof t.domains_on_hold !== 'number') {
    return null;
  }
  return {
    accountCreatedAt: t.account_created_at,
    firstPaidOrder: t.first_paid_order === true,
    billingCountry: t.billing_country,
    ipCountry: typeof t.ip_country === 'string' ? t.ip_country : null,
    transfersIn24h: t.transfers_in_24h,
    domainsOnHold: t.domains_on_hold,
  };
}

export type AdminOrderResult = { kind: 'loaded'; detail: AdminOrderDetail } | { kind: 'not_found' } | { kind: 'forbidden' } | { kind: 'throttled' } | { kind: 'failed' };

function attemptRow(raw: unknown): AdminPaymentAttempt | null {
  const a = obj(raw);
  const amountMinor = minor(a?.amount_minor);
  const cur = currency(a?.currency);
  if (!a || typeof a.reference !== 'string' || typeof a.gateway !== 'string' || typeof a.state !== 'string' || typeof a.created_at !== 'string' || typeof a.state_changed_at !== 'string' || amountMinor === null || cur === null) return null;
  return {
    reference: a.reference,
    gateway: a.gateway,
    state: a.state,
    currency: cur,
    amountMinor,
    surchargeMinor: minor(a.surcharge_minor) ?? 0,
    paidMinor: minor(a.paid_minor),
    paidCurrency: currency(a.paid_currency),
    gatewayFeeMinor: minor(a.gateway_fee_minor),
    gatewayTransactionId: nullableString(a.gateway_transaction_id),
    failureReason: nullableString(a.failure_reason),
    createdAt: a.created_at,
    paidAt: nullableString(a.paid_at),
    stateChangedAt: a.state_changed_at,
    refundableMinor: minor(a.refundable_minor),
    refundCheck: refundCheckStatus(a.refund_check),
  };
}

const JOB_STATES = ['queued', 'running', 'retry_wait', 'succeeded', 'failed', 'needs_staff'] as const;

function provisioningJobRow(raw: unknown): AdminProvisioningJob | null {
  const r = obj(raw);
  const state = JOB_STATES.find((s) => s === r?.state);
  if (!r || state === undefined || typeof r.id !== 'string' || typeof r.domain !== 'string' || typeof r.kind !== 'string' || typeof r.line_no !== 'number' || typeof r.attempts !== 'number') return null;
  const events = (Array.isArray(r.events) ? r.events : []).flatMap((e) => {
    const ev = obj(e);
    return ev && typeof ev.at === 'string' && typeof ev.event === 'string' && typeof ev.attempt === 'number'
      ? [{ at: ev.at, event: ev.event, attempt: ev.attempt, code: nullableString(ev.code) }]
      : [];
  });
  return {
    id: r.id,
    lineNo: r.line_no,
    domain: r.domain,
    kind: r.kind,
    state,
    attempts: r.attempts,
    uncertain: r.uncertain === true,
    lossApproved: r.loss_approved === true,
    actions: (Array.isArray(r.actions) ? r.actions : []).flatMap((a) => STAFF_JOB_ACTIONS.filter((known) => known === a)),
    nextAttemptAt: nullableString(r.next_attempt_at),
    lastCode: nullableString(r.last_code),
    providerRef: nullableString(r.provider_ref),
    events,
  };
}

function outsideRefundRow(raw: unknown): AdminOutsideRefund | null {
  const r = obj(raw);
  const amountMinor = minor(r?.amount_minor);
  const cur = currency(r?.currency);
  const status = r?.status;
  if (!r || typeof r.payment_reference !== 'string' || typeof r.gateway !== 'string' || typeof r.gateway_refund_id !== 'string' || typeof r.first_seen_at !== 'string' || amountMinor === null || cur === null) return null;
  if (status !== 'pending' && status !== 'completed' && status !== 'failed') return null;
  return { paymentReference: r.payment_reference, gateway: r.gateway, gatewayRefundId: r.gateway_refund_id, amountMinor, currency: cur, status, firstSeenAt: r.first_seen_at, recordedCreditNote: nullableString(r.recorded_credit_note), awaitingApproval: r.awaiting_approval === true };
}

/** Every refund names its payment, except a credit return, which only ever goes back to account credit (payments RC-1). */
function paymentReferenceOk(reference: unknown, destination: unknown): boolean {
  return typeof reference === 'string' || (reference === null && destination === 'credit');
}

function orderRefundRow(raw: unknown): AdminOrderRefund | null {
  const r = obj(raw);
  const amountMinor = minor(r?.amount_minor);
  const cur = currency(r?.currency);
  if (!r || typeof r.id !== 'string' || !paymentReferenceOk(r.payment_reference, r.destination) || typeof r.state !== 'string' || typeof r.destination !== 'string' || typeof r.reason !== 'string' || typeof r.requested_at !== 'string' || amountMinor === null || cur === null) return null;
  return {
    id: r.id,
    paymentReference: typeof r.payment_reference === 'string' ? r.payment_reference : null,
    state: r.state,
    destination: r.destination,
    reason: r.reason,
    amountMinor,
    currency: cur,
    creditNoteId: typeof r.credit_note_id === 'string' && /^[a-f0-9]{32}$/.test(r.credit_note_id) ? r.credit_note_id : null,
    creditNoteNumber: nullableString(r.credit_note_number),
    failureReason: nullableString(r.failure_reason),
    requestedAt: r.requested_at,
    completedAt: nullableString(r.completed_at),
    automatic: r.automatic === true,
  };
}

function compensationRow(raw: unknown): AdminOrderCompensation | null {
  const r = obj(raw);
  if (!r || typeof r.created_at !== 'string') return null;
  const outcome = r.outcome === 'requested' || r.outcome === 'nothing_left' || r.outcome === 'needs_staff' ? r.outcome : null;
  if (outcome === null) return null;
  return {
    outcome,
    code: nullableString(r.code),
    refundId: nullableString(r.refund_id),
    amountMinor: minor(r.amount_minor),
    currency: currency(r.currency),
    createdAt: r.created_at,
  };
}

export async function fetchAdminOrder(id: string, fetchImpl: typeof fetch = fetch): Promise<AdminOrderResult> {
  const result = await getJson(`${ADMIN_API}/orders/detail?${new URLSearchParams({ id }).toString()}`, fetchImpl);
  if (result?.status === 404 || result?.status === 422) return { kind: 'not_found' };
  if (result?.status === 403) return { kind: 'forbidden' };
  if (result?.status === 429) return { kind: 'throttled' };
  const body = obj(result?.data);
  const o = obj(body?.order);
  const c = obj(body?.customer);
  const cur = currency(o?.currency);
  const subtotal = minor(o?.subtotal_minor);
  const tax = minor(o?.tax_minor);
  const total = minor(o?.total_minor);
  if (result === null || result.status !== 200 || !o || !c || cur === null || subtotal === null || tax === null || total === null) return { kind: 'failed' };
  if (typeof o.id !== 'string' || typeof o.number !== 'string' || typeof o.status !== 'string' || typeof o.placed_at !== 'string' || typeof c.account_id !== 'string') return { kind: 'failed' };
  const lines: AdminOrderLine[] = [];
  for (const raw of Array.isArray(body?.lines) ? body.lines : []) {
    const l = obj(raw);
    const h = obj(l?.hosting);
    const price = minor(l?.price_minor);
    const lineTax = minor(l?.tax_minor);
    const lineTotal = minor(l?.total_minor);
    if (l && typeof l.domain === 'string' && price !== null && lineTax !== null && lineTotal !== null) {
      lines.push({
        domain: l.domain,
        kind: typeof l.kind === 'string' ? l.kind : 'domain_register',
        years: minor(l.years) ?? 1,
        priceMinor: price,
        taxMinor: lineTax,
        totalMinor: lineTotal,
        registrar: typeof l.registrar === 'string' ? l.registrar : '',
        pricedRegistrar: typeof l.priced_registrar === 'string' ? l.priced_registrar : null,
        hosting: h && typeof h.plan === 'string' ? { plan: h.plan, cycle: String(h.cycle), domainSource: String(h.domain_source) } : null,
        whoisPrivacy: l.whois_privacy === 'public' ? 'public' : 'private',
        whoisStaffPrivate: l.whois_staff_private === true,
      });
    }
  }
  const i = obj(body?.invoice);
  const invoiceTotal = minor(i?.total_minor);
  const invoice =
    i && typeof i.number === 'string' && typeof i.status === 'string' && invoiceTotal !== null
      ? {
          number: i.number,
          status: i.status,
          totalMinor: invoiceTotal,
          billToName: typeof i.bill_to_name === 'string' ? i.bill_to_name : '',
          billToCompany: nullableString(i.bill_to_company),
          billToCountry: typeof i.bill_to_country === 'string' ? i.bill_to_country : '',
          issuedAt: typeof i.issued_at === 'string' ? i.issued_at : '',
          dueAt: typeof i.due_at === 'string' ? i.due_at : '',
        }
      : null;
  return {
    kind: 'loaded',
    detail: {
      order: {
        id: o.id,
        number: o.number,
        status: o.status,
        currency: cur,
        subtotalMinor: subtotal,
        taxMinor: tax,
        totalMinor: total,
        taxName: typeof o.tax_name === 'string' ? o.tax_name : 'Tax',
        taxRateBp: minor(o.tax_rate_bp) ?? 0,
        taxCountry: typeof o.tax_country === 'string' ? o.tax_country : '',
        billingCountry: typeof o.billing_country === 'string' ? o.billing_country : '',
        visitorCountry: nullableString(o.visitor_country),
        flagged: o.flagged_for_review === true,
        placedAt: o.placed_at,
        expiresAt: typeof o.expires_at === 'string' ? o.expires_at : '',
        statusChangedAt: typeof o.status_changed_at === 'string' ? o.status_changed_at : o.placed_at,
      },
      lines,
      invoice,
      attempts: (Array.isArray(body?.attempts) ? body.attempts : []).map(attemptRow).filter((a): a is AdminPaymentAttempt => a !== null),
      refunds: (Array.isArray(body?.refunds) ? body.refunds : []).map(orderRefundRow).filter((r): r is AdminOrderRefund => r !== null),
      outsideRefunds: (Array.isArray(body?.outside_refunds) ? body.outside_refunds : []).map(outsideRefundRow).filter((r): r is AdminOutsideRefund => r !== null),
      provisioning: (Array.isArray(body?.provisioning) ? body.provisioning : []).map(provisioningJobRow).filter((r): r is AdminProvisioningJob => r !== null),
      compensation: compensationRow(body?.compensation),
      customer: { accountId: c.account_id, ownerName: nullableString(c.owner_name), ownerEmail: nullableString(c.owner_email) },
      domains: (Array.isArray(body?.domains) ? body.domains : []).map(orderDomainRow).filter((d): d is AdminOrderDomain => d !== null),
      transferCheck: transferCheckOf(body?.transfer_check),
    },
  };
}

/** One refund on the Refunds page (THREAT-MODEL-PAYMENTS.md PY-22 to PY-31). */
export interface AdminRefund {
  id: string;
  state: string;
  destination: string;
  reason: string;
  /** Internal; shown on this page only (PY-26). */
  note: string | null;
  amountMinor: number;
  currency: 'NGN' | 'USD';
  needsApproval: boolean;
  /** Null for a credit return: an invoice paid from account credit has no payment (payments RC-1). */
  paymentReference: string | null;
  gateway: string;
  /** Null for a refund of a top-up, which has no invoice or order (payments TF-10). */
  invoiceNumber: string | null;
  orderNumber: string | null;
  topUpNumber: string | null;
  /** The customer's credit is on hold, so a payout not yet sent waits (payments TF-11). */
  creditOnHold: boolean;
  requestedByName: string;
  requestedAt: string;
  approvedByName: string | null;
  approvedAt: string | null;
  closedByName: string | null;
  closedAt: string | null;
  creditNoteNumber: string | null;
  failureReason: string | null;
  completedAt: string | null;
  /** Requested by the signed-in member: they may cancel it, never approve it. */
  mine: boolean;
  /** Payments ER-11: records a refund already made in the gateway's dashboard; approving books it and pays nothing. */
  outside: boolean;
  /** Payments PS-2: no answer from the gateway after 30 days; two members say whether it was paid. */
  needsDecision: boolean;
  settleAnswer: 'paid' | 'not_paid' | null;
  settleByName: string | null;
  /** The signed-in member gave the answer, so another member must confirm it. */
  settleMine: boolean;
  settledByName: string | null;
}

export interface AdminRefunds {
  canApprove: boolean;
  thresholdMinor: { NGN: number; USD: number };
  reasons: { code: string; label: string }[];
  refunds: AdminRefund[];
}

export type AdminRefundsResult = { kind: 'loaded'; data: AdminRefunds } | { kind: 'forbidden' } | { kind: 'throttled' } | { kind: 'failed' };

function refundRow(raw: unknown): AdminRefund | null {
  const r = obj(raw);
  const amountMinor = minor(r?.amount_minor);
  const cur = currency(r?.currency);
  if (
    !r ||
    typeof r.id !== 'string' ||
    typeof r.state !== 'string' ||
    typeof r.destination !== 'string' ||
    typeof r.reason !== 'string' ||
    !paymentReferenceOk(r.payment_reference, r.destination) ||
    (typeof r.order_number !== 'string' && typeof r.topup_number !== 'string') ||
    typeof r.requested_at !== 'string' ||
    amountMinor === null ||
    cur === null
  )
    return null;
  return {
    id: r.id,
    state: r.state,
    destination: r.destination,
    reason: r.reason,
    note: nullableString(r.note),
    amountMinor,
    currency: cur,
    needsApproval: r.needs_approval === true,
    paymentReference: typeof r.payment_reference === 'string' ? r.payment_reference : null,
    gateway: typeof r.gateway === 'string' ? r.gateway : '',
    invoiceNumber: nullableString(r.invoice_number),
    orderNumber: nullableString(r.order_number),
    topUpNumber: nullableString(r.topup_number),
    creditOnHold: r.credit_on_hold === true,
    requestedByName: typeof r.requested_by_name === 'string' ? r.requested_by_name : '',
    requestedAt: r.requested_at,
    approvedByName: nullableString(r.approved_by_name),
    approvedAt: nullableString(r.approved_at),
    closedByName: nullableString(r.closed_by_name),
    closedAt: nullableString(r.closed_at),
    creditNoteNumber: nullableString(r.credit_note_number),
    failureReason: nullableString(r.failure_reason),
    completedAt: nullableString(r.completed_at),
    mine: r.mine === true,
    outside: r.outside === true,
    needsDecision: r.needs_decision === true,
    settleAnswer: r.settle_answer === 'paid' || r.settle_answer === 'not_paid' ? r.settle_answer : null,
    settleByName: nullableString(r.settle_by_name),
    settleMine: r.settle_mine === true,
    settledByName: nullableString(r.settled_by_name),
  };
}

export async function fetchAdminRefunds(state: string, fetchImpl: typeof fetch = fetch): Promise<AdminRefundsResult> {
  const qs = state === '' ? '' : `?${new URLSearchParams({ state }).toString()}`;
  const result = await getJson(`${ADMIN_API}/refunds${qs}`, fetchImpl);
  if (result?.status === 403) return { kind: 'forbidden' };
  if (result?.status === 429) return { kind: 'throttled' };
  const body = obj(result?.data);
  const threshold = obj(body?.threshold_minor);
  if (result === null || result.status !== 200 || !body || !threshold || !Array.isArray(body.refunds)) return { kind: 'failed' };
  const reasons: AdminRefunds['reasons'] = [];
  for (const raw of Array.isArray(body.reasons) ? body.reasons : []) {
    const r = obj(raw);
    if (r && typeof r.code === 'string' && typeof r.label === 'string') reasons.push({ code: r.code, label: r.label });
  }
  return {
    kind: 'loaded',
    data: {
      canApprove: body.can_approve === true,
      thresholdMinor: { NGN: minor(threshold.NGN) ?? 0, USD: minor(threshold.USD) ?? 0 },
      reasons,
      refunds: body.refunds.map(refundRow).filter((r): r is AdminRefund => r !== null),
    },
  };
}

export const requestRefund = (
  csrfToken: string,
  body: { payment_reference: string; amount_minor: number; destination: 'gateway' | 'credit'; reason: string; note: string | null; code: string },
  fetchImpl: typeof fetch = fetch,
) => postJson(`${ADMIN_API}/refunds`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** One customer's credit and recent top-ups for staff (THREAT-MODEL-PAYMENTS.md TF-10, TF-11). */
export interface CustomerCreditTopUp {
  number: string;
  reference: string;
  gateway: string;
  state: string;
  credit: number;
  fee: number;
  refunded: number;
  /** What may still go back to the card or bank account now. */
  refundable: number;
  currency: 'NGN' | 'USD';
  createdAt: string;
  paidAt: string | null;
  /** Refunds made in the gateway's dashboard and not yet in our books. */
  outside: AdminOutsideRefund[];
}

export interface CustomerCredit {
  accountId: string;
  accountName: string;
  ownerName: string | null;
  ownerEmail: string | null;
  /** Null until the customer saves billing details. */
  currency: 'NGN' | 'USD' | null;
  credit: number;
  hold: { heldAt: string; heldByName: string; note: string; mine: boolean } | null;
  topUps: CustomerCreditTopUp[];
}

export type CustomerCreditResult = { kind: 'loaded'; customers: CustomerCredit[] } | { kind: 'invalid' | 'forbidden' | 'throttled' | 'failed' };

function customerCreditTopUp(raw: unknown): CustomerCreditTopUp | null {
  const t = obj(raw);
  const cur = currency(t?.currency);
  const amounts = [t?.credit, t?.fee, t?.refunded, t?.refundable].map(minor);
  const [credit, fee, refunded, refundable] = amounts;
  if (!t || cur === null || typeof t.number !== 'string' || typeof t.reference !== 'string' || typeof t.state !== 'string' || typeof t.created_at !== 'string') return null;
  if (credit == null || fee == null || refunded == null || refundable == null) return null;
  const { reference } = t;
  return {
    number: t.number,
    reference,
    gateway: typeof t.gateway === 'string' ? t.gateway : '',
    state: t.state,
    credit,
    fee,
    refunded,
    refundable,
    currency: cur,
    createdAt: t.created_at,
    paidAt: nullableString(t.paid_at),
    outside: (Array.isArray(t.outside) ? t.outside : []).flatMap((o) => outsideRefundRow({ ...obj(o), payment_reference: reference }) ?? []),
  };
}

function customerCredit(raw: unknown): CustomerCredit | null {
  const c = obj(raw);
  const credit = minor(c?.credit);
  if (!c || credit === null || typeof c.account_id !== 'string' || typeof c.account_name !== 'string') return null;
  const h = obj(c.hold);
  return {
    accountId: c.account_id,
    accountName: c.account_name,
    ownerName: nullableString(c.owner_name),
    ownerEmail: nullableString(c.owner_email),
    currency: currency(c.currency),
    credit,
    hold: h && typeof h.held_at === 'string' ? { heldAt: h.held_at, heldByName: nullableString(h.held_by_name) ?? '', note: nullableString(h.note) ?? '', mine: h.mine === true } : null,
    topUps: (Array.isArray(c.top_ups) ? c.top_ups : []).flatMap((t) => customerCreditTopUp(t) ?? []),
  };
}

/** By owner email, account ID, top-up number or payment reference, exactly. */
export async function searchCustomerCredit(csrfToken: string, search: string, fetchImpl: typeof fetch = fetch): Promise<CustomerCreditResult> {
  const result = await postJson(`${ADMIN_API}/customer-credit/search`, { search }, fetchImpl, { 'X-CSRF-Token': csrfToken });
  if (result.kind === 'throttled') return { kind: 'throttled' };
  if (result.kind === 'invalid' || (result.kind === 'rejected' && result.code === 'invalid')) return { kind: 'invalid' };
  if (result.kind === 'rejected' && result.code === 'permission_denied') return { kind: 'forbidden' };
  const customers = result.kind === 'ok' ? obj(result.data)?.customers : null;
  return Array.isArray(customers) ? { kind: 'loaded', customers: customers.flatMap((c) => customerCredit(c) ?? []) } : { kind: 'failed' };
}

export const changeCreditHold = (csrfToken: string, action: 'hold' | 'lift', body: { account_id: string; note: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/customer-credit/${action}`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** A bank payment recorded by staff as account credit (THREAT-MODEL-PAYMENTS.md §22); every stage needs two members. */
export interface ManualCredit {
  id: string;
  number: string;
  accountId: string;
  accountName: string | null;
  ownerName: string | null;
  ownerEmail: string | null;
  amountMinor: number;
  receivedOn: string;
  bankReference: string;
  senderName: string;
  receivingLast4: string;
  note: string;
  state: 'pending_approval' | 'rejected' | 'cancelled' | 'credited' | 'reversal_pending' | 'reversed';
  requestedByName: string | null;
  requestedAt: string;
  decidedByName: string | null;
  decidedAt: string | null;
  decisionNote: string | null;
  reversalReason: string | null;
  reversalNote: string | null;
  reversalRequestedByName: string | null;
  reversalDecidedByName: string | null;
  mine: boolean;
  reversalMine: boolean;
}

export type ManualCreditList = { kind: 'loaded'; enabled: boolean; credits: ManualCredit[] } | { kind: 'forbidden' | 'throttled' | 'failed' };

const MANUAL_STATES: ManualCredit['state'][] = ['pending_approval', 'rejected', 'cancelled', 'credited', 'reversal_pending', 'reversed'];

function manualCredit(raw: unknown): ManualCredit | null {
  const m = obj(raw);
  const amount = minor(m?.amount_minor);
  const state = MANUAL_STATES.find((s) => s === m?.state);
  if (!m || amount === null || state === undefined || m.currency !== 'NGN') return null;
  const { id, number, account_id: accountId, received_on: receivedOn, bank_reference: bankReference, sender_name: senderName, receiving_last4: receivingLast4, note, requested_at: requestedAt } = m;
  if (
    typeof id !== 'string' || typeof number !== 'string' || typeof accountId !== 'string' || typeof receivedOn !== 'string' || typeof bankReference !== 'string'
    || typeof senderName !== 'string' || typeof receivingLast4 !== 'string' || typeof note !== 'string' || typeof requestedAt !== 'string'
  ) return null;
  return {
    id, number, accountId, receivedOn, bankReference, senderName, receivingLast4, note, requestedAt,
    accountName: nullableString(m.account_name),
    ownerName: nullableString(m.owner_name),
    ownerEmail: nullableString(m.owner_email),
    amountMinor: amount,
    state,
    requestedByName: nullableString(m.requested_by_name),
    decidedByName: nullableString(m.decided_by_name),
    decidedAt: nullableString(m.decided_at),
    decisionNote: nullableString(m.decision_note),
    reversalReason: nullableString(m.reversal_reason),
    reversalNote: nullableString(m.reversal_note),
    reversalRequestedByName: nullableString(m.reversal_requested_by_name),
    reversalDecidedByName: nullableString(m.reversal_decided_by_name),
    mine: m.mine === true,
    reversalMine: m.reversal_mine === true,
  };
}

export async function fetchManualCredits(fetchImpl: typeof fetch = fetch): Promise<ManualCreditList> {
  const result = await getJson(`${ADMIN_API}/manual-credits`, fetchImpl);
  if (result?.status === 403) return { kind: 'forbidden' };
  if (result?.status === 429) return { kind: 'throttled' };
  const data = obj(result?.data);
  if (result === null || result.status !== 200 || !data || typeof data.enabled !== 'boolean' || !Array.isArray(data.credits)) return { kind: 'failed' };
  return { kind: 'loaded', enabled: data.enabled, credits: data.credits.flatMap((c) => manualCredit(c) ?? []) };
}

export interface ManualCreditRequest {
  account_id: string;
  amount_minor: number;
  received_on: string;
  reference: string;
  sender_name: string;
  receiving_last4: string;
  note: string;
  code: string;
}

export const requestManualCredit = (csrfToken: string, body: ManualCreditRequest, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/manual-credits`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** MC-8: a decision names the stage it decides; approving a credit also says the money is on our own statement (MC-3). */
export const decideManualCredit = (
  csrfToken: string,
  action: 'approve' | 'reject',
  body: { id: string; stage: 'credit' | 'reversal'; note: string; code: string; statement_checked?: true },
  fetchImpl: typeof fetch = fetch,
) => postJson(`${ADMIN_API}/manual-credits/${action}`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const cancelManualCredit = (csrfToken: string, body: { id: string; stage: 'credit' | 'reversal'; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/manual-credits/cancel`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const reverseManualCredit = (
  csrfToken: string,
  body: { id: string; reason: 'recorded_in_error' | 'returned_to_customer' | 'bank_recalled'; note: string; code: string },
  fetchImpl: typeof fetch = fetch,
) => postJson(`${ADMIN_API}/manual-credits/reverse`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Approve, reject or retry: each needs the member's own fresh code. */
export const decideRefund = (csrfToken: string, action: 'approve' | 'reject' | 'retry', refundId: string, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/refunds/${action}`, { refund_id: refundId, code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** PS-2: what this member saw in the gateway dashboard about a refund with no answer. */
export const settleRefund = (csrfToken: string, refundId: string, paid: boolean, code: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/refunds/settle`, { refund_id: refundId, paid, code }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** ER-11: books a completed outside refund as a refund with a credit note; nothing is paid out. */
export const recordOutsideRefund = (
  csrfToken: string,
  body: { gateway: string; gateway_refund_id: string; reason: string; note: string | null; code: string },
  fetchImpl: typeof fetch = fetch,
) => postJson(`${ADMIN_API}/refunds/record-external`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Cancel a pending refund: no code, because nothing is paid. */
export const cancelRefund = (csrfToken: string, refundId: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/refunds/cancel`, { refund_id: refundId }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** One sent message on the "Email delivery" page (email threat model E-15): never an address. */
export interface EmailDeliveryRow {
  id: string;
  template: string;
  status: string;
  provider: string | null;
  attempts: number;
  lastError: string | null;
  createdAt: string;
  sentAt: string | null;
  reports: number;
  outcome: string | null;
  reason: string | null;
  outcomeAt: string | null;
}

export interface EmailDeliveryFilters {
  email?: string;
  status?: string;
  outcome?: string;
  before?: string | null;
}

export type EmailDeliveriesResult =
  | { kind: 'loaded'; messages: EmailDeliveryRow[]; nextBefore: string | null }
  | { kind: 'invalid_filter' }
  | { kind: 'forbidden' }
  | { kind: 'failed' };

export interface EmailDeliveryEvent {
  provider: string;
  outcome: string;
  reason: string | null;
  occurredAt: string;
  receivedAt: string;
}

function emailDeliveryRow(raw: unknown): EmailDeliveryRow | null {
  const r = obj(raw);
  const attempts = minor(r?.attempts);
  const reports = minor(r?.reports);
  if (!r || typeof r.id !== 'string' || typeof r.template !== 'string' || typeof r.status !== 'string' || typeof r.created_at !== 'string' || attempts === null || reports === null) {
    return null;
  }
  return {
    id: r.id,
    template: r.template,
    status: r.status,
    provider: nullableString(r.provider),
    attempts,
    lastError: nullableString(r.last_error),
    createdAt: r.created_at,
    sentAt: nullableString(r.sent_at),
    reports,
    outcome: nullableString(r.outcome),
    reason: nullableString(r.reason),
    outcomeAt: nullableString(r.outcome_at),
  };
}

export async function fetchEmailDeliveries(filters: EmailDeliveryFilters, fetchImpl: typeof fetch = fetch): Promise<EmailDeliveriesResult> {
  const query = new URLSearchParams();
  if (filters.email) query.set('email', filters.email);
  if (filters.status) query.set('status', filters.status);
  if (filters.outcome) query.set('outcome', filters.outcome);
  if (filters.before) query.set('before', filters.before);
  const qs = query.toString();
  const result = await getJson(`${ADMIN_API}/email-deliveries${qs === '' ? '' : `?${qs}`}`, fetchImpl);
  if (result?.status === 422) return { kind: 'invalid_filter' };
  if (result?.status === 403) return { kind: 'forbidden' };
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.messages)) return { kind: 'failed' };
  return {
    kind: 'loaded',
    messages: body.messages.map(emailDeliveryRow).filter((m): m is EmailDeliveryRow => m !== null),
    nextBefore: nullableString(body.next_before),
  };
}

export async function fetchEmailDeliveryEvents(id: string, fetchImpl: typeof fetch = fetch): Promise<EmailDeliveryEvent[] | null> {
  const result = await getJson(`${ADMIN_API}/email-deliveries/events?id=${encodeURIComponent(id)}`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.events)) return null;
  const events: EmailDeliveryEvent[] = [];
  for (const raw of body.events) {
    const e = obj(raw);
    if (e && typeof e.provider === 'string' && typeof e.outcome === 'string' && typeof e.occurred_at === 'string' && typeof e.received_at === 'string') {
      events.push({ provider: e.provider, outcome: e.outcome, reason: nullableString(e.reason), occurredAt: e.occurred_at, receivedAt: e.received_at });
    }
  }
  return events;
}

/** One outside service on the Service status page (THREAT-MODEL-SERVICE-STATUS.md SS-5, SS-6). */
export interface ServiceStatusRow {
  key: string;
  label: string;
  group: 'registrars' | 'payments' | 'email' | 'dns' | 'other';
  status: 'down' | 'access_refused' | 'rate_limited' | 'errors' | 'working' | 'idle';
  lastAt: string | null;
  lastOutcome: string | null;
  lastCode: number;
  lastMs: number;
  lastOkAt: string | null;
  lastFailAt: string | null;
  lastFailOutcome: string | null;
  lastFailCode: number;
  outagesInRow: number;
  day: Record<string, number>;
}

/** One Check now answer (SS-7): reached the host over TLS, or a fixed reason code. */
export interface ServiceCheckResult {
  reachable: boolean;
  reason: string | null;
  ms: number;
  at: string | null;
}

export interface ServiceCheckRun {
  startedAt: string | null;
  finished: boolean;
  abandoned: boolean;
  remaining: number;
  results: Record<string, ServiceCheckResult>;
}

export type ServiceStatusResult = { kind: 'loaded'; services: ServiceStatusRow[]; check: ServiceCheckRun | null } | { kind: 'forbidden' } | { kind: 'failed' };

const SERVICE_GROUPS = ['registrars', 'payments', 'email', 'dns', 'other'] as const;
const SERVICE_STATES = ['down', 'access_refused', 'rate_limited', 'errors', 'working', 'idle'] as const;

function serviceRow(value: unknown): ServiceStatusRow | null {
  const r = obj(value);
  if (!r || typeof r.key !== 'string' || typeof r.label !== 'string') return null;
  const group = SERVICE_GROUPS.find((g) => g === r.group);
  const status = SERVICE_STATES.find((s) => s === r.status);
  if (group === undefined || status === undefined) return null;
  const dayRaw = obj(r.day) ?? {};
  const day: Record<string, number> = {};
  for (const [k, v] of Object.entries(dayRaw)) {
    const n = minor(v);
    if (n !== null) day[k] = n;
  }
  return {
    key: r.key,
    label: r.label,
    group,
    status,
    lastAt: nullableString(r.last_at),
    lastOutcome: nullableString(r.last_outcome),
    lastCode: minor(r.last_code) ?? 0,
    lastMs: minor(r.last_ms) ?? 0,
    lastOkAt: nullableString(r.last_ok_at),
    lastFailAt: nullableString(r.last_fail_at),
    lastFailOutcome: nullableString(r.last_fail_outcome),
    lastFailCode: minor(r.last_fail_code) ?? 0,
    outagesInRow: minor(r.outages_in_row) ?? 0,
    day,
  };
}

function serviceCheckRun(value: unknown): ServiceCheckRun | null {
  const c = obj(value);
  if (!c) return null;
  const results: Record<string, ServiceCheckResult> = {};
  for (const [key, raw] of Object.entries(obj(c.results) ?? {})) {
    const r = obj(raw);
    if (!r || typeof r.reachable !== 'boolean') continue;
    results[key] = { reachable: r.reachable, reason: nullableString(r.reason), ms: minor(r.ms) ?? 0, at: nullableString(r.at) };
  }
  return { startedAt: nullableString(c.started_at), finished: c.finished === true, abandoned: c.abandoned === true, remaining: minor(c.remaining) ?? 0, results };
}

/** Service status (SS-5 to SS-7): what real calls to each outside API saw, and the latest Check now run. */
export async function fetchServiceStatus(fetchImpl: typeof fetch = fetch): Promise<ServiceStatusResult> {
  const result = await getJson(`${ADMIN_API}/service-status`, fetchImpl);
  if (result?.status === 403) return { kind: 'forbidden' };
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.services)) return { kind: 'failed' };
  return {
    kind: 'loaded',
    services: body.services.map(serviceRow).filter((s): s is ServiceStatusRow => s !== null),
    check: serviceCheckRun(body.check),
  };
}

export const requestServiceCheck = (csrfToken: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/service-status/check`, {}, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Identity §6.38: how many customers we have, for the Overview. Counts only; test accounts are left out of all but `testLeftOut`. */
export interface CustomerCounts {
  /** Sign-ups with a confirmed email, active or suspended. */
  customers: number;
  /** Of those, the ones who signed up since the start of this month in Lagos. */
  newThisMonth: number;
  /** Of those, the ones whose own account has a paid order. */
  paid: number;
  suspended: number;
  /** Sign-ups that have not confirmed their email; not counted as customers. */
  unconfirmed: number;
  testLeftOut: number;
  /** When the counts were read, ISO 8601. */
  countedAt: string;
}

export type CustomerCountsResult = { kind: 'loaded'; counts: CustomerCounts } | { kind: 'forbidden' } | { kind: 'failed' };

const count = (value: unknown): number | null => (typeof value === 'number' && Number.isSafeInteger(value) && value >= 0 ? value : null);

export async function fetchCustomerCounts(fetchImpl: typeof fetch = fetch): Promise<CustomerCountsResult> {
  const result = await getJson(`${ADMIN_API}/customer-counts`, fetchImpl);
  if (result?.status === 403) return { kind: 'forbidden' };
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body) return { kind: 'failed' };
  const figures = [body.customers, body.new_this_month, body.paid, body.suspended, body.unconfirmed, body.test_left_out].map(count);
  const [customers, newThisMonth, paid, suspended, unconfirmed, testLeftOut] = figures;
  if (customers == null || newThisMonth == null || paid == null || suspended == null || unconfirmed == null || testLeftOut == null || typeof body.counted_at !== 'string') {
    return { kind: 'failed' };
  }
  return { kind: 'loaded', counts: { customers, newThisMonth, paid, suspended, unconfirmed, testLeftOut, countedAt: body.counted_at } };
}

/** Identity §6.39: how much waits beside each menu page, by page id. The server sends only the pages this member may act on. */
export type AttentionCounts = Readonly<Partial<Record<string, number>>>;

/** Null when the counts could not be read; the menu then keeps what it showed and never guesses. */
export async function fetchAttentionCounts(fetchImpl: typeof fetch = fetch): Promise<AttentionCounts | null> {
  const result = await getJson(`${ADMIN_API}/attention-counts`, fetchImpl);
  const counts = obj(obj(result?.data)?.counts);
  if (result === null || result.status !== 200 || counts === null) return null;
  const read: Record<string, number> = {};
  for (const [page, value] of Object.entries(counts)) {
    const n = count(value);
    if (n !== null) read[page] = n;
  }
  return read;
}

/** §6.35: the identity checks staff may record before a two-step reset; the server keeps the same fixed list. */
export const MFA_RESET_CHECKS = [
  { code: 'sign_in_inbox', label: 'Wrote from the sign-in email address' },
  { code: 'recent_payment', label: 'Confirmed a recent payment' },
  { code: 'domain_names', label: 'Named domains on the account' },
  { code: 'phone_call', label: 'Phone call to the number on the account' },
  { code: 'id_document', label: 'Checked an ID document' },
] as const;

export interface MfaResetRow {
  id: string;
  email: string;
  staffId: string;
  /** T-81: the second member who approved it, or null while it awaits approval. */
  approvedBy: string | null;
  checks: string[];
  reference: string;
  createdAt: string;
  /** Null until a second member approves it: no clock runs before then. */
  effectiveAt: string | null;
  state: 'awaiting_approval' | 'lapsed' | 'pending' | 'cancelled' | 'done';
  /** The signed-in member asked for it, so they cannot approve it. */
  mine: boolean;
}

const MFA_RESET_STATES: readonly MfaResetRow['state'][] = ['awaiting_approval', 'lapsed', 'pending', 'cancelled', 'done'];

export type MfaResetsResult = { kind: 'loaded'; resets: MfaResetRow[] } | { kind: 'forbidden' } | { kind: 'failed' };

function mfaResetRow(value: unknown): MfaResetRow | null {
  const r = obj(value);
  if (!r) return null;
  const { id, email, staff_id: staffId, approved_by: approvedBy, reference, created_at: createdAt, effective_at: effectiveAt, state, mine } = r;
  if (typeof id !== 'string' || typeof email !== 'string' || typeof staffId !== 'string' || typeof reference !== 'string') return null;
  if (typeof createdAt !== 'string' || (typeof effectiveAt !== 'string' && effectiveAt !== null)) return null;
  if (approvedBy !== null && typeof approvedBy !== 'string') return null;
  const known = MFA_RESET_STATES.find((s) => s === state);
  if (known === undefined) return null;
  return { id, email, staffId, approvedBy, checks: strings(r.checks), reference, createdAt, effectiveAt, state: known, mine: mine === true };
}

/** §6.35: two-step resets of the last 30 days, addresses masked. */
export async function fetchMfaResets(fetchImpl: typeof fetch = fetch): Promise<MfaResetsResult> {
  const result = await getJson(`${ADMIN_API}/customer-mfa-resets`, fetchImpl);
  if (result?.status === 403) return { kind: 'forbidden' };
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.resets)) return { kind: 'failed' };
  return { kind: 'loaded', resets: body.resets.map(mfaResetRow).filter((r): r is MfaResetRow => r !== null) };
}

/** §6.35, T-81: asks for a two-step reset with the member's fresh code; nothing happens until a different member approves it. */
export const scheduleMfaReset = (csrfToken: string, body: { email: string; checks: string[]; reference: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/customer-mfa-resets`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** T-81: a different member approves a request with their fresh code; the customer is emailed and the 24 hours start. */
export const approveMfaReset = (csrfToken: string, body: { id: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/customer-mfa-resets/approve`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** §6.35: cancels an open reset with the member's fresh code. */
export const cancelStaffMfaReset = (csrfToken: string, body: { id: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/customer-mfa-resets/cancel`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** THREAT-MODEL-OPERATING-SWITCHES: one switch at one registrar (scope '' for a global switch). */
/** OS-14, OS-25: every setting a switch may have, loosest first; the server says which a switch has. */
export const ORDER_LEVELS = ['on', 'backup', 'test', 'off', 'paused'] as const;
export type OrderLevel = (typeof ORDER_LEVELS)[number];

const orderLevel = (value: unknown): OrderLevel | null => ORDER_LEVELS.find((l) => l === value) ?? null;

export interface OperatingSwitchRow {
  switch: string;
  scope: string;
  label: string;
  help: string;
  perRegistrar: boolean;
  on: boolean;
  /** The setting, and those it may have; null and none for an on/off switch. */
  level: OrderLevel | null;
  levels: OrderLevel[];
  changedAt: string | null;
  changedBy: string | null;
  request: { id: string; requestedBy: string; requestedAt: string; expiresAt: string | null; reason: string; level: OrderLevel | null } | null;
}

export interface OperatingSwitchChange {
  id: string;
  switch: string;
  scope: string;
  action: 'turn_on' | 'turn_off';
  level: OrderLevel | null;
  reason: string;
  requestedBy: string;
  requestedAt: string;
  state: 'open' | 'approved' | 'cancelled' | 'expired' | 'done';
  decidedBy: string | null;
  decidedAt: string | null;
}

export type OperatingSwitchesResult =
  | { kind: 'loaded'; switches: OperatingSwitchRow[]; history: OperatingSwitchChange[] }
  | { kind: 'forbidden' }
  | { kind: 'failed' };


function operatingSwitchRow(value: unknown): OperatingSwitchRow | null {
  const r = obj(value);
  if (!r) return null;
  const { switch: key, scope, label, help, per_registrar: perRegistrar, on } = r;
  if (typeof key !== 'string' || typeof scope !== 'string' || typeof label !== 'string' || typeof help !== 'string') return null;
  if (typeof perRegistrar !== 'boolean' || typeof on !== 'boolean') return null;
  const q = obj(r.request);
  const request =
    q && typeof q.id === 'string' && typeof q.requested_by === 'string' && typeof q.requested_at === 'string' && typeof q.reason === 'string'
      ? { id: q.id, requestedBy: q.requested_by, requestedAt: q.requested_at, expiresAt: nullableString(q.expires_at), reason: q.reason, level: orderLevel(q.level) }
      : null;
  return { switch: key, scope, label, help, perRegistrar, on, level: orderLevel(r.level), levels: ORDER_LEVELS.filter((l) => Array.isArray(r.levels) && r.levels.includes(l)), changedAt: nullableString(r.changed_at), changedBy: nullableString(r.changed_by), request };
}

const CHANGE_STATES = ['open', 'approved', 'cancelled', 'expired', 'done'] as const;

function operatingSwitchChange(value: unknown): OperatingSwitchChange | null {
  const r = obj(value);
  if (!r) return null;
  const { id, switch: key, scope, action, reason, requested_by: requestedBy, requested_at: requestedAt, state } = r;
  if (typeof id !== 'string' || typeof key !== 'string' || typeof scope !== 'string' || typeof reason !== 'string') return null;
  if (typeof requestedBy !== 'string' || typeof requestedAt !== 'string') return null;
  if (action !== 'turn_on' && action !== 'turn_off') return null;
  const known = CHANGE_STATES.find((s) => s === state);
  if (!known) return null;
  return { id, switch: key, scope, action, level: orderLevel(r.level), reason, requestedBy, requestedAt, state: known, decidedBy: nullableString(r.decided_by), decidedAt: nullableString(r.decided_at) };
}

/** OS-11: every switch, its state, any open request, and the latest changes. */
export async function fetchOperatingSwitches(fetchImpl: typeof fetch = fetch): Promise<OperatingSwitchesResult> {
  const result = await getJson(`${ADMIN_API}/operating-switches`, fetchImpl);
  if (result?.status === 403) return { kind: 'forbidden' };
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.switches) || !Array.isArray(body.history)) return { kind: 'failed' };
  return {
    kind: 'loaded',
    switches: body.switches.map(operatingSwitchRow).filter((r): r is OperatingSwitchRow => r !== null),
    history: body.history.map(operatingSwitchChange).filter((r): r is OperatingSwitchChange => r !== null),
  };
}

/** OS-7: asks for a switch to be turned on; a different staff member must approve. */
export const requestSwitchOn = (csrfToken: string, body: { switch: string; scope: string; reason: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/operating-switches/request-on`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** OS-7: approves another staff member's request; the switch is on at once. */
export const approveSwitchOn = (csrfToken: string, body: { id: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/operating-switches/approve`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** OS-7: withdraws your own request. */
export const cancelSwitchRequest = (csrfToken: string, body: { id: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/operating-switches/cancel`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** OS-16: a tighter setting applies at once; a looser one waits for a different staff member. */
export const setOrderLevel = (csrfToken: string, body: { switch: string; scope: string; level: OrderLevel; reason: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/operating-switches/set-level`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** OS-6: turns a switch off at once, one person. */
export const turnSwitchOff = (csrfToken: string, body: { switch: string; scope: string; reason: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/operating-switches/turn-off`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** A customer who may buy hosting while "Hosting sales" is "Test customers only" (THREAT-MODEL-HOSTING HO-94). */
export interface HostingTestCustomer {
  accountId: string;
  email: string | null;
  addedAt: string;
}

export async function fetchHostingTestCustomers(fetchImpl: typeof fetch = fetch): Promise<HostingTestCustomer[] | null> {
  const result = await getJson(`${ADMIN_API}/operating-switches/test-customers`, fetchImpl);
  const body = obj(result?.data);
  if (result === null || result.status !== 200 || !body || !Array.isArray(body.customers)) return null;
  return body.customers.flatMap((value) => {
    const c = obj(value);
    return c && typeof c.account_id === 'string' && typeof c.added_at === 'string' ? [{ accountId: c.account_id, email: nullableString(c.email), addedAt: c.added_at }] : [];
  });
}

export const addHostingTestCustomer = (csrfToken: string, body: { email: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/operating-switches/test-customers`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const removeHostingTestCustomer = (csrfToken: string, body: { account_id: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/operating-switches/test-customers/remove`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Customer DNS (THREAT-MODEL-PROVISIONING §4.43): one domain's records and changes, by exact name. */
export interface CustomerDnsChange {
  id: string;
  name: string;
  type: string;
  state: string;
  code: string | null;
  requestedAt: string;
  /** A newer change covers the same name and type. */
  superseded: boolean;
  resendable: boolean;
}

export interface CustomerDns {
  domain: {
    name: string;
    id: string;
    /** PV-411: registered with another company; only its DNS is kept here. */
    outside: boolean;
    simulated: boolean;
    /** Null for an outside domain: we do not know it. */
    expiresAt: string | null;
    /** Null when staff assigned it: it was never ordered here. */
    orderId: string | null;
    orderNumber: string | null;
    ownerName: string | null;
    ownerEmail: string | null;
    /** Null when they were set at registration and never changed here. */
    nameServers: string[] | null;
    usesOurs: 'all' | 'some' | 'none' | null;
    abuseHold: boolean;
    unavailableReason: string | null;
  };
  records: (DnsRecord & { updatedAt: string | null })[];
  changes: CustomerDnsChange[];
}

export type CustomerDnsResult = { kind: 'loaded'; dns: CustomerDns } | { kind: 'not_held' | 'invalid' | 'forbidden' | 'throttled' | 'failed' };

const FIXED_CODE = /^[a-z][a-z_]{0,31}$/;

function customerDnsChange(value: unknown): CustomerDnsChange | null {
  const c = obj(value);
  if (!c || typeof c.id !== 'string' || typeof c.name !== 'string' || typeof c.type !== 'string' || typeof c.state !== 'string' || typeof c.requested_at !== 'string') return null;
  return {
    id: c.id,
    name: c.name,
    type: c.type,
    state: c.state,
    code: typeof c.code === 'string' && FIXED_CODE.test(c.code) ? c.code : null,
    requestedAt: c.requested_at,
    superseded: c.superseded === true,
    resendable: c.resendable === true,
  };
}

export async function fetchCustomerDns(name: string, fetchImpl: typeof fetch = fetch): Promise<CustomerDnsResult> {
  const result = await getJson(`${ADMIN_API}/customer-dns?${new URLSearchParams({ name }).toString()}`, fetchImpl);
  if (result?.status === 404) return { kind: 'not_held' };
  if (result?.status === 422) return { kind: 'invalid' };
  if (result?.status === 403) return { kind: 'forbidden' };
  if (result?.status === 429) return { kind: 'throttled' };
  const body = obj(result?.data);
  const d = obj(body?.domain);
  if (result === null || result.status !== 200 || !body || !d || !Array.isArray(body.records) || !Array.isArray(body.changes)) return { kind: 'failed' };
  const outside = d.outside === true;
  if (typeof d.id !== 'string' || typeof d.name !== 'string' || (!outside && typeof d.expires_at !== 'string')) return { kind: 'failed' };
  const uses = d.uses_our_nameservers;
  return {
    kind: 'loaded',
    dns: {
      domain: {
        id: d.id,
        name: d.name,
        outside,
        simulated: d.simulated === true,
        expiresAt: nullableString(d.expires_at),
        orderId: nullableString(d.order_id),
        orderNumber: nullableString(d.order_number),
        ownerName: nullableString(d.owner_name),
        ownerEmail: nullableString(d.owner_email),
        nameServers: Array.isArray(d.nameservers) ? strings(d.nameservers) : null,
        usesOurs: uses === 'all' || uses === 'some' || uses === 'none' ? uses : null,
        abuseHold: d.abuse_hold === true,
        unavailableReason: nullableString(d.unavailable_reason),
      },
      records: body.records.flatMap((raw) => {
        const record = parseRecord(raw);
        return record === null ? [] : [{ ...record, updatedAt: nullableString(obj(raw)?.updated_at) }];
      }),
      changes: body.changes.map(customerDnsChange).filter((c): c is CustomerDnsChange => c !== null),
    },
  };
}

/** PV-411: switch the DNS of a domain registered elsewhere off or on again, with a reason and the member's own fresh code. */
export const changeOutsideDns = (csrfToken: string, body: { domain_id: string; suspend: boolean; reason: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/customer-dns/outside`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** PV-363: queue a stuck change again, with the member's own fresh code. */
export const resendDnsChange = (csrfToken: string, body: { change_id: string; code: string }, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/customer-dns/resend`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Support tickets (THREAT-MODEL-SUPPORT.md), for staff with `ticket.reply`. */
export interface AdminTicket extends Ticket {
  assignedTo: string | null;
  answerDueAt: string;
  firstAnsweredAt: string | null;
  overdue: boolean;
}

export interface SavedReply {
  id: string;
  title: string;
  body: string;
}

export interface AdminTicketList {
  tickets: (AdminTicket & { customer: string })[];
  more: boolean;
  counts: { open: number; unassigned: number; overdue: number };
  members: { id: string; name: string }[];
  savedReplies: SavedReply[];
}

export interface AdminTicketDetail {
  ticket: AdminTicket;
  customer: { name: string; email: string };
  messages: SupportMessage[];
  notes: SupportMessage[];
}

export interface AdminTicketFilters {
  status: string;
  department: string;
  assigned: string;
  search: string;
  page: number;
}

function adminTicket(raw: unknown): AdminTicket | null {
  const ticket = parseTicket(raw);
  const t = obj(raw);
  if (ticket === null || t === null || typeof t.answer_due_at !== 'string') return null;
  return { ...ticket, assignedTo: nullableString(t.assigned_to), answerDueAt: t.answer_due_at, firstAnsweredAt: nullableString(t.first_answered_at), overdue: t.overdue === true };
}

export async function fetchAdminTickets(filters: AdminTicketFilters, fetchImpl: typeof fetch = fetch): Promise<AdminTicketList | null> {
  const query = new URLSearchParams({ status: filters.status, page: String(filters.page) });
  if (filters.department !== '') query.set('department', filters.department);
  if (filters.assigned !== '') query.set('assigned', filters.assigned);
  if (filters.search !== '') query.set('search', filters.search);
  const body = obj((await getJson(`${ADMIN_API}/support-tickets?${query.toString()}`, fetchImpl))?.data);
  const counts = obj(body?.counts);
  if (!body || !counts || !Array.isArray(body.tickets) || !Array.isArray(body.members) || !Array.isArray(body.saved_replies)) return null;
  const count = (value: unknown) => (typeof value === 'number' ? value : 0);
  return {
    tickets: body.tickets.flatMap((raw: unknown) => {
      const ticket = adminTicket(raw);
      return ticket === null ? [] : [{ ...ticket, customer: nullableString(obj(raw)?.customer) ?? '' }];
    }),
    more: body.more === true,
    counts: { open: count(counts.open), unassigned: count(counts.unassigned), overdue: count(counts.overdue) },
    members: body.members.flatMap((raw: unknown) => {
      const m = obj(raw);
      return typeof m?.id === 'string' && typeof m.name === 'string' ? [{ id: m.id, name: m.name }] : [];
    }),
    savedReplies: body.saved_replies.flatMap((raw: unknown) => {
      const r = obj(raw);
      return typeof r?.id === 'string' && typeof r.title === 'string' && typeof r.body === 'string' ? [{ id: r.id, title: r.title, body: r.body }] : [];
    }),
  };
}

export function parseAdminTicket(data: unknown): AdminTicketDetail | null {
  const body = obj(data);
  const ticket = adminTicket(body?.ticket);
  const customer = obj(body?.customer);
  if (ticket === null || !customer) return null;
  return { ticket, customer: { name: nullableString(customer.name) ?? '', email: nullableString(customer.email) ?? '' }, messages: parseMessages(body?.messages), notes: parseMessages(body?.notes) };
}

export const fetchAdminTicket = async (id: string, fetchImpl: typeof fetch = fetch): Promise<AdminTicketDetail | null> =>
  parseAdminTicket((await getJson(`${ADMIN_API}/support-tickets/detail?id=${encodeURIComponent(id)}`, fetchImpl))?.data);

/** `reply`, `note`, `sort` or `close`; each answers with the ticket as it is now. */
export const changeTicket = (action: 'reply' | 'note' | 'sort' | 'close', body: Record<string, unknown>, csrfToken: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/support-tickets/${action}`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const saveSupportReply = (reply: { id: string | null; title: string; body: string }, csrfToken: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/support-replies`, reply, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const removeSupportReply = (id: string, csrfToken: string, fetchImpl: typeof fetch = fetch) => postJson(`${ADMIN_API}/support-replies/remove`, { id }, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Abuse reports (THREAT-MODEL-ABUSE-REPORTS.md), for staff with `service.suspend.abuse`. */
export interface AbuseReport {
  id: string;
  reference: string;
  kind: string;
  address: string;
  state: string;
  createdAt: string;
  dueAt: string;
  overdue: boolean;
}

export interface AbuseReportDetail extends AbuseReport {
  details: string;
  reporter: { name: string; email: string };
  enteredBy: string | null;
  takenBy: string | null;
  takenAt: string | null;
  closedBy: string | null;
  closedAt: string | null;
  result: string | null;
  note: string | null;
  /** What we hold under the reported name now. */
  ours: { type: string; name: string; orderId: string | null }[];
}

export interface AbuseReportList {
  reports: AbuseReport[];
  more: boolean;
  counts: { open: number; taken: number; overdue: number };
}

function abuseReport(raw: unknown): AbuseReport | null {
  const r = obj(raw);
  if (!r || typeof r.id !== 'string' || typeof r.reference !== 'string' || typeof r.kind !== 'string' || typeof r.address !== 'string' || typeof r.state !== 'string' || typeof r.created_at !== 'string' || typeof r.due_at !== 'string') return null;
  return { id: r.id, reference: r.reference, kind: r.kind, address: r.address, state: r.state, createdAt: r.created_at, dueAt: r.due_at, overdue: r.overdue === true };
}

export async function fetchAbuseReports(filters: { state: string; search: string; page: number }, fetchImpl: typeof fetch = fetch): Promise<AbuseReportList | null> {
  const query = new URLSearchParams({ state: filters.state, page: String(filters.page) });
  if (filters.search !== '') query.set('search', filters.search);
  const body = obj((await getJson(`${ADMIN_API}/abuse-reports?${query.toString()}`, fetchImpl))?.data);
  const counts = obj(body?.counts);
  if (!body || !Array.isArray(body.reports) || !counts) return null;
  const count = (key: string): number => (typeof counts[key] === 'number' ? counts[key] : 0);
  return {
    reports: body.reports.map(abuseReport).filter((r): r is AbuseReport => r !== null),
    more: body.more === true,
    counts: { open: count('open'), taken: count('taken'), overdue: count('overdue') },
  };
}

export function parseAbuseReport(raw: unknown): AbuseReportDetail | null {
  const body = obj(raw);
  const report = abuseReport(body?.report);
  const r = obj(body?.report);
  const reporter = obj(r?.reporter);
  if (!body || report === null || !r || !reporter || typeof r.details !== 'string' || typeof reporter.name !== 'string' || typeof reporter.email !== 'string') return null;
  return {
    ...report,
    details: r.details,
    reporter: { name: reporter.name, email: reporter.email },
    enteredBy: nullableString(r.entered_by),
    takenBy: nullableString(r.taken_by),
    takenAt: nullableString(r.taken_at),
    closedBy: nullableString(r.closed_by),
    closedAt: nullableString(r.closed_at),
    result: nullableString(r.result),
    note: nullableString(r.note),
    ours: (Array.isArray(body.ours) ? body.ours : []).flatMap((rawOurs: unknown) => {
      const o = obj(rawOurs);
      return o && typeof o.type === 'string' && typeof o.name === 'string' ? [{ type: o.type, name: o.name, orderId: nullableString(o.order_id) }] : [];
    }),
  };
}

export const fetchAbuseReport = async (id: string, fetchImpl: typeof fetch = fetch): Promise<AbuseReportDetail | null> =>
  parseAbuseReport((await getJson(`${ADMIN_API}/abuse-reports/detail?id=${encodeURIComponent(id)}`, fetchImpl))?.data);

/** Adds a report ('') or takes or closes one; each answers with the report as it is now. */
export const writeAbuseReport = (action: '' | '/take' | '/close', body: unknown, csrfToken: string, fetchImpl: typeof fetch = fetch) => postJson(`${ADMIN_API}/abuse-reports${action}`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });

/** Nightly reconciliation (THREAT-MODEL-RECONCILIATION.md), for staff with `reports.view`. */
export type ReconciliationSource = { source: string; label: string; waiting: boolean; completedAt: string | null; late: boolean; code: string | null; compared: number; cutOff: boolean };
export type DifferenceState = 'open' | 'seen' | 'solved';
export type ReconciliationDifference = {
  id: string;
  label: string;
  kind: string;
  subject: string;
  ours: string;
  theirs: string;
  critical: boolean;
  state: DifferenceState;
  firstSeenAt: string;
  lastSeenAt: string;
  stateChangedAt: string;
  changedBy: string | null;
  mayChange: boolean;
  notes: { name: string; body: string; createdAt: string }[];
};
export type Reconciliation = { sources: ReconciliationSource[]; counts: { open: number; critical: number }; differences: ReconciliationDifference[]; more: boolean; mayCheck: boolean };

export async function fetchReconciliation(filters: { state: string; area: string; page: number }, fetchImpl: typeof fetch = fetch): Promise<Reconciliation | null> {
  const query = new URLSearchParams({ state: filters.state, area: filters.area, page: String(filters.page) });
  const body = obj((await getJson(`${ADMIN_API}/reconciliation?${query.toString()}`, fetchImpl))?.data);
  const counts = obj(body?.counts);
  if (body === null || counts === null || !Array.isArray(body.sources) || !Array.isArray(body.differences)) return null;
  const text = (value: unknown) => (typeof value === 'string' ? value : '');
  const maybe = (value: unknown) => (typeof value === 'string' ? value : null);
  const rows = (value: unknown) => (Array.isArray(value) ? value : []).map(obj).filter((row): row is Record<string, unknown> => row !== null);
  return {
    sources: rows(body.sources).map((s) => ({
      source: text(s.source),
      label: text(s.label),
      waiting: s.waiting === true,
      completedAt: maybe(s.completed_at),
      late: s.late !== false,
      code: maybe(s.code),
      compared: Number(s.compared) || 0,
      cutOff: s.cut_off === true,
    })),
    counts: { open: Number(counts.open) || 0, critical: Number(counts.critical) || 0 },
    differences: rows(body.differences).map((d) => ({
      id: text(d.id),
      label: text(d.label),
      kind: text(d.kind),
      subject: text(d.subject),
      ours: text(d.ours),
      theirs: text(d.theirs),
      critical: d.critical === true,
      state: d.state === 'seen' || d.state === 'solved' ? d.state : 'open',
      firstSeenAt: text(d.first_seen_at),
      lastSeenAt: text(d.last_seen_at),
      stateChangedAt: text(d.state_changed_at),
      changedBy: maybe(d.changed_by),
      mayChange: d.may_change === true,
      notes: rows(d.notes).map((n) => ({ name: text(n.name), body: text(n.body), createdAt: text(n.created_at) })),
    })),
    more: body.more === true,
    mayCheck: body.may_check === true,
  };
}

export const changeDifference = (change: { id: string; from: DifferenceState; state: DifferenceState; note: string }, csrfToken: string, fetchImpl: typeof fetch = fetch) =>
  postJson(`${ADMIN_API}/reconciliation/change`, change, fetchImpl, { 'X-CSRF-Token': csrfToken });

export const requestReconciliation = (csrfToken: string, fetchImpl: typeof fetch = fetch) => postJson(`${ADMIN_API}/reconciliation/check`, {}, fetchImpl, { 'X-CSRF-Token': csrfToken });
