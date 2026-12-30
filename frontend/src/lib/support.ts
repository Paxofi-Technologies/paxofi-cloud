import type { Tone } from '../components/Badge';
import { describeWait, postJson, type ApiResult } from './api';

/** Support tickets (THREAT-MODEL-SUPPORT.md). Every text a person wrote is shown as plain text (SU-5). */
export const DEPARTMENTS = [
  ['technical', 'Technical'],
  ['billing', 'Billing and payments'],
  ['sales', 'Sales'],
  ['abuse', 'Report abuse'],
] as const;

export const PRIORITIES = [
  ['low', 'Low'],
  ['normal', 'Normal'],
  ['high', 'High'],
  ['urgent', 'Urgent'],
] as const;

export const STATUSES: Readonly<Record<string, { label: string; tone: Tone }>> = {
  open: { label: 'Waiting for us', tone: 'info' },
  answered: { label: 'Answered', tone: 'success' },
  closed: { label: 'Closed', tone: 'neutral' },
};

export const labelOf = (options: readonly (readonly [string, string])[], value: string): string => options.find(([v]) => v === value)?.[1] ?? value;

/** Limits of the server (SU-2). */
export const SUBJECT_MAX = 150;
export const MESSAGE_MAX = 5000;

export interface Ticket {
  id: string;
  reference: string;
  department: string;
  priority: string;
  subject: string;
  service: { type: string; name: string } | null;
  status: string;
  createdAt: string;
  lastMessageAt: string;
}

export interface SupportMessage {
  from: string;
  name: string;
  body: string;
  createdAt: string;
}

export interface SupportService {
  type: string;
  id: string;
  name: string;
}

export interface TicketDetail {
  ticket: Ticket;
  messages: SupportMessage[];
}

export function record(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

export function parseTicket(value: unknown): Ticket | null {
  const t = record(value);
  const service = record(t?.service);
  if (!t) return null;
  const { id, reference, department, priority, subject, status, created_at: createdAt, last_message_at: lastMessageAt } = t;
  if (typeof id !== 'string' || typeof reference !== 'string' || typeof department !== 'string' || typeof priority !== 'string' || typeof subject !== 'string' || typeof status !== 'string' || typeof createdAt !== 'string' || typeof lastMessageAt !== 'string') return null;
  return { id, reference, department, priority, subject, status, createdAt, lastMessageAt, service: typeof service?.type === 'string' && typeof service.name === 'string' ? { type: service.type, name: service.name } : null };
}

export function parseMessages(value: unknown): SupportMessage[] {
  return (Array.isArray(value) ? value : []).flatMap((raw: unknown) => {
    const m = record(raw);
    return m && typeof m.from === 'string' && typeof m.name === 'string' && typeof m.body === 'string' && typeof m.created_at === 'string' ? [{ from: m.from, name: m.name, body: m.body, createdAt: m.created_at }] : [];
  });
}

function parseDetail(value: unknown): TicketDetail | null {
  const body = record(value);
  const ticket = parseTicket(body?.ticket);
  return ticket === null ? null : { ticket, messages: parseMessages(body?.messages) };
}

async function read(path: string, fetchImpl: typeof fetch): Promise<unknown> {
  try {
    const response = await fetchImpl(path, { method: 'GET', credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
    return response.ok ? ((await response.json()) as unknown) : null;
  } catch {
    return null;
  }
}

export async function fetchTickets(fetchImpl: typeof fetch = fetch): Promise<{ tickets: Ticket[]; services: SupportService[] } | null> {
  const body = record(await read('/api/v1/support/tickets', fetchImpl));
  if (!body || !Array.isArray(body.tickets) || !Array.isArray(body.services)) return null;
  return {
    tickets: body.tickets.map(parseTicket).filter((t): t is Ticket => t !== null),
    services: body.services.flatMap((raw: unknown) => {
      const s = record(raw);
      return s && typeof s.type === 'string' && typeof s.id === 'string' && typeof s.name === 'string' ? [{ type: s.type, id: s.id, name: s.name }] : [];
    }),
  };
}

export const fetchTicket = async (id: string, fetchImpl: typeof fetch = fetch): Promise<TicketDetail | null> => parseDetail(await read(`/api/v1/support/tickets/detail?id=${encodeURIComponent(id)}`, fetchImpl));

/** What is wrong with a field, by the server's code. */
const FIELD_ERRORS: Readonly<Record<string, string>> = {
  required: 'Please fill this in.',
  too_long: 'This is too long. Please shorten it.',
  card_number: 'This looks like a card number. Please remove it: we never need it, and nobody should see it.',
  invalid: 'Something in this cannot be used. Please check it.',
};

const REFUSED: Readonly<Record<string, string>> = {
  ticket_not_found: 'That ticket no longer exists. Please go back to the list.',
  too_many_open_tickets: 'You have 20 open tickets, which is the most at one time. Please close one that is solved, or write in one of them.',
  ticket_full: 'This ticket has too many messages. Please open a new one and name this one in it.',
};

export interface SupportFailure {
  message: string;
  fields: Record<string, string>;
}

/** The words for a write that was refused; what was typed stays in the form. */
export function supportFailure(result: ApiResult): SupportFailure {
  if (result.kind === 'invalid') return { message: 'Please check the marked fields.', fields: Object.fromEntries(Object.entries(result.errors).map(([field, code]) => [field, FIELD_ERRORS[code] ?? 'Please check this.'])) };
  if (result.kind === 'throttled') return { message: `You have written a lot in a short time. Please try again in ${describeWait(result.retryAfterSeconds)}.`, fields: {} };
  return { message: (result.kind === 'rejected' ? REFUSED[result.code] : undefined) ?? 'We could not send this. Please try again in a moment.', fields: {} };
}

export type SupportWrite = { kind: 'ok'; data: TicketDetail } | { kind: 'error'; failure: SupportFailure };

async function send(path: string, body: unknown, csrfToken: string, fetchImpl: typeof fetch): Promise<SupportWrite> {
  const result = await postJson(`/api/v1/support/tickets${path}`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });
  const data = result.kind === 'ok' ? parseDetail(result.data) : null;
  return data === null ? { kind: 'error', failure: supportFailure(result) } : { kind: 'ok', data };
}

export interface NewTicket {
  department: string;
  priority: string;
  subject: string;
  message: string;
  service_type: string | null;
  service_id: string | null;
}

export const openTicket = (ticket: NewTicket, csrfToken: string, fetchImpl: typeof fetch = fetch) => send('', ticket, csrfToken, fetchImpl);
export const replyToTicket = (id: string, message: string, csrfToken: string, fetchImpl: typeof fetch = fetch) => send('/reply', { id, message }, csrfToken, fetchImpl);
export const closeTicket = (id: string, csrfToken: string, fetchImpl: typeof fetch = fetch) => send('/close', { id }, csrfToken, fetchImpl);
