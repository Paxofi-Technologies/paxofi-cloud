import type { MyHosting } from './hosting';
import type { OwnedDomain } from './myDomains';
import { RENEWAL_STATE_LABELS, renewalState } from './renewal';

/**
 * What the dashboard shows about the account's own domains and hosting
 * (THREAT-MODEL-COMMERCE.md CD-32): a short list, and what needs the customer.
 */
export type Where = 'domains' | 'hosting' | 'billing';
type Tone = 'success' | 'warning' | 'danger' | 'neutral';

export interface ServiceLine {
  key: string;
  kind: 'domain' | 'hosting';
  name: string;
  about: string;
  state: { label: string; tone: Tone };
  /** When it expires or is paid until. */
  until: string | null;
}

export interface AttentionItem {
  key: string;
  tone: 'warning' | 'danger';
  title: string;
  text: string;
  action: string;
  where: Where;
}

const DAY_MS = 86_400_000;
const SOON_DAYS = 30;

export const day = (iso: string): string => new Date(iso).toLocaleDateString('en-NG', { dateStyle: 'medium', timeZone: 'Africa/Lagos' });

const HOSTING_STATES: Readonly<Record<MyHosting['state'], ServiceLine['state']>> = {
  creating: { label: 'Being set up', tone: 'neutral' },
  active: { label: 'Active', tone: 'success' },
  suspended: { label: 'Suspended', tone: 'danger' },
  terminated: { label: 'Ended', tone: 'neutral' },
};

/** Expired domains and ended hosting are not services any more. */
export function serviceLines(domains: readonly OwnedDomain[], hosting: readonly MyHosting[], now: Date = new Date()): ServiceLine[] {
  const lines: ServiceLine[] = [];
  for (const d of domains) {
    const state = renewalState(d, now);
    if (state === 'expired') continue;
    lines.push({
      key: `domain-${d.id}`,
      kind: 'domain',
      name: d.name,
      about: 'Domain',
      state: d.suspended !== null ? { label: 'Suspended', tone: 'danger' } : { label: RENEWAL_STATE_LABELS[state], tone: state === 'active' ? 'success' : state === 'expiring' ? 'warning' : 'danger' },
      until: d.expiresAt,
    });
  }
  hosting.forEach((s, i) => {
    if (s.state === 'terminated') return;
    lines.push({ key: `hosting-${s.id ?? String(i)}`, kind: 'hosting', name: s.domain, about: `${s.plan} hosting`, state: HOSTING_STATES[s.state], until: s.paidUntil });
  });
  // What runs out first comes first; services without a date come last.
  return lines.sort((a, b) => (a.until === null ? Infinity : Date.parse(a.until)) - (b.until === null ? Infinity : Date.parse(b.until)));
}

export function renewingSoon(lines: readonly ServiceLine[], now: Date = new Date()): number {
  return lines.filter((l) => l.until !== null && Date.parse(l.until) - now.getTime() <= SOON_DAYS * DAY_MS).length;
}

/** What the customer must do something about, the most urgent first. */
export function attention(domains: readonly OwnedDomain[], hosting: readonly MyHosting[], now: Date = new Date()): AttentionItem[] {
  const items: AttentionItem[] = [];
  const add = (key: string, tone: AttentionItem['tone'], title: string, text: string, action: string, where: Where) => items.push({ key, tone, title, text, action, where });

  hosting.forEach((s, i) => {
    const key = `hosting-${s.id ?? String(i)}`;
    if (s.state === 'terminated') {
      const c = s.closure;
      if (c === null) return;
      if (c.comeback === 'invoiced') add(key, 'warning', `Hosting for ${s.domain} can come back`, `Pay the invoice${c.payUntil ? ` by ${day(c.payUntil)}` : ''}.`, 'Open Billing', 'billing');
      else if (c.comeback !== 'paid' && Date.parse(c.keptUntil) > now.getTime()) {
        add(key, 'danger', `Hosting for ${s.domain} has ended`, `Its files are kept until ${day(c.keptUntil)}.${c.canAsk ? ' You can still get it back.' : ''}`, 'See details', 'hosting');
      }
    } else if (s.state === 'suspended') {
      if (s.stoppedFor === 'unpaid') add(key, 'danger', `Hosting for ${s.domain} is suspended`, 'Pay the renewal invoice to bring it back.', 'Open Billing', 'billing');
      else add(key, 'danger', `Hosting for ${s.domain} is suspended`, 'See why, and what to do.', 'See details', 'hosting');
    } else if (s.state === 'active' && s.overdue) {
      add(key, 'warning', `Hosting for ${s.domain} is not renewed`, s.suspendsOn ? `If it is not paid, it is suspended on ${day(s.suspendsOn)}.` : 'Pay the renewal invoice to keep it running.', 'Open Billing', 'billing');
    }
  });
  for (const d of domains) {
    const state = renewalState(d, now);
    const key = `domain-${d.id}`;
    if (state === 'expired') continue;
    if (d.suspended !== null) add(key, 'danger', `${d.name} is suspended`, 'See why, and contact support.', 'See details', 'domains');
    else if (state === 'redemption') add(key, 'danger', `${d.name} has expired`, `It can still be restored until ${day(d.redemptionEndsAt)}.`, 'See details', 'domains');
    else if (d.renewalOrder && state !== 'active') add(key, state === 'grace' ? 'danger' : 'warning', `Renewal of ${d.name} is not paid`, `Invoice ${d.renewalOrder.invoiceNumber}.`, 'Open Billing', 'billing');
    else if (state === 'grace') add(key, 'danger', `${d.name} has expired`, `Act by ${day(d.graceEndsAt)} to keep it.`, 'See details', 'domains');
    else if (d.verification?.state === 'waiting') add(key, 'warning', `Confirm the owner email of ${d.name}`, `Click the link in the registrar's email by ${day(d.verification.confirmBy)}.`, 'See details', 'domains');
    else if (d.verification?.state === 'not_confirmed') add(key, 'danger', `Owner email of ${d.name} not confirmed`, 'The registrar may suspend the domain.', 'See details', 'domains');
    else if (state === 'expiring') add(key, 'warning', `${d.name} expires soon`, `It expires on ${day(d.expiresAt)}.`, 'See details', 'domains');
  }
  return items.sort((a, b) => Number(b.tone === 'danger') - Number(a.tone === 'danger'));
}
