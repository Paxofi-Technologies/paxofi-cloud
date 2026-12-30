import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { SupportPage } from './Support';
import type { StaffSession } from './adminApi';

const SESSION: StaffSession = { id: 'b'.repeat(32), fullName: 'Bola', email: 'bola@paxofi.test', roles: ['support'], permissions: ['ticket.reply'], signIn: { password: true, passkeys: 0 }, csrfToken: 'csrf-1' };
const ID = 'c'.repeat(32);
const TICKET = {
  id: ID,
  reference: 'S-ABCD2345',
  department: 'technical',
  priority: 'high',
  subject: 'My site is down',
  service: { type: 'hosting', name: 'adastores.example' },
  status: 'open',
  created_at: '2027-01-13T09:00:00Z',
  last_message_at: '2027-01-13T09:00:00Z',
  assigned_to: null,
  answer_due_at: '2027-01-13T13:00:00Z',
  first_answered_at: null,
  overdue: true,
};
const LIST = {
  tickets: [{ ...TICKET, customer: 'Ada Okafor' }],
  more: false,
  counts: { open: 7, unassigned: 5, overdue: 3 },
  members: [{ id: SESSION.id, name: 'Bola' }],
  saved_replies: [{ id: 'e'.repeat(32), title: 'DNS delay', body: 'It can take a day.' }],
};
const detail = (over: Record<string, unknown> = {}, notes: unknown[] = []) => ({
  ticket: { ...TICKET, ...over },
  customer: { name: 'Ada Okafor', email: 'ada@example.ng', account: 'a'.repeat(32) },
  messages: [{ from: 'customer', name: 'Ada Okafor', body: '<img src=x> help', created_at: '2027-01-13T09:00:00Z' }],
  notes,
});
const T = '/admin-api/v1/support-tickets';

function api(answers: Record<string, { status: number; body: unknown }>) {
  const all: typeof answers = { [`GET ${T}`]: { status: 200, body: LIST }, [`GET ${T}/detail`]: { status: 200, body: detail() }, ...answers };
  return vi.fn((url: string, init?: RequestInit) => {
    const answer = all[`${init?.method ?? 'GET'} ${url.split('?')[0] ?? ''}`] ?? { status: 500, body: {} };
    return Promise.resolve(new Response(JSON.stringify(answer.body), { status: answer.status, headers: { 'content-type': 'application/json' } }));
  });
}
const show = (fetchImpl: ReturnType<typeof api>) => render(<SupportPage session={SESSION} fetchImpl={fetchImpl as unknown as typeof fetch} />);
const sent = (fetchImpl: ReturnType<typeof api>, url: string) => fetchImpl.mock.calls.filter(([u, init]) => u === url && init?.method === 'POST').map(([, init]) => JSON.parse(String(init?.body)) as unknown);

describe('SupportPage (THREAT-MODEL-SUPPORT.md)', () => {
  it('shows the queue with its counts, and asks for what is filtered', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({});
    show(fetchImpl);
    const row = within(await screen.findByRole('table')).getAllByRole('row')[1];
    expect(row).toHaveTextContent('Ada Okafor');
    expect(row).toHaveTextContent('Past its target');
    expect(screen.getByText('7')).toBeInTheDocument();
    await user.selectOptions(screen.getByLabelText('Responsible'), 'me');
    await user.selectOptions(screen.getByLabelText('Department'), 'billing');
    await user.type(screen.getByLabelText('Search'), ' ada@example.ng ');
    await user.click(screen.getByRole('button', { name: 'Search' }));
    expect(fetchImpl.mock.calls.at(-1)?.[0]).toBe(`${T}?status=open&page=1&department=billing&assigned=me&search=ada%40example.ng`);
  });

  it('answers with a saved text and closes', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({ [`POST ${T}/reply`]: { status: 200, body: detail({ status: 'closed', overdue: false, first_answered_at: '2027-01-13T10:00:00Z' }) } });
    show(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'My site is down' }));
    expect(await screen.findByText('<img src=x> help')).toBeInTheDocument();
    expect(screen.getByText(/Never ask for a password/)).toBeInTheDocument();
    await user.type(screen.getByLabelText('Answer'), 'Hello Ada,');
    await user.selectOptions(screen.getByLabelText('Saved answer'), 'DNS delay');
    expect(screen.getByLabelText('Answer')).toHaveTextContent('Hello Ada,It can take a day.');
    await user.click(screen.getByLabelText('This solves it: close the ticket'));
    await user.click(screen.getByRole('button', { name: 'Send answer' }));
    expect(await screen.findByText('Your answer was sent and the ticket is closed.')).toBeInTheDocument();
    expect(sent(fetchImpl, `${T}/reply`)).toEqual([{ id: ID, message: 'Hello Ada,\n\nIt can take a day.', close: true }]);
    expect(screen.getByLabelText('Answer')).toBeEmptyDOMElement();
    expect(screen.queryByRole('button', { name: 'Close without an answer' })).toBeNull();
  });

  it('keeps an answer that was refused', async () => {
    const user = userEvent.setup();
    show(api({ [`POST ${T}/reply`]: { status: 422, body: { errors: { message: 'card_number' } } } }));
    await user.click(await screen.findByRole('button', { name: 'My site is down' }));
    await user.type(await screen.findByLabelText('Answer'), 'x');
    await user.click(screen.getByRole('button', { name: 'Send answer' }));
    expect(await screen.findByText(/This looks like a card number/)).toBeInTheDocument();
    expect(screen.getByLabelText('Answer')).toHaveTextContent('x');
    expect(screen.getByLabelText('New note')).toBeValid();
  });

  it('adds a note, sorts and closes', async () => {
    const user = userEvent.setup();
    const note = { from: 'note', name: 'Bola', body: 'Called them.', created_at: '2027-01-13T10:00:00Z' };
    const fetchImpl = api({
      [`POST ${T}/note`]: { status: 200, body: detail({}, [note]) },
      [`POST ${T}/sort`]: { status: 200, body: detail({ department: 'billing', assigned_to: SESSION.id }, [note]) },
      [`POST ${T}/close`]: { status: 200, body: detail({ status: 'closed', overdue: false }, [note]) },
    });
    show(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'My site is down' }));
    await user.type(await screen.findByLabelText('New note'), 'Called them.');
    await user.click(screen.getByRole('button', { name: 'Add note' }));
    expect(within(await screen.findByRole('list', { name: 'Notes' })).getByText('Called them.')).toBeInTheDocument();
    expect(within(screen.getByRole('list', { name: 'Messages' })).queryByText('Called them.')).toBeNull();

    await user.selectOptions(screen.getByLabelText('Department'), 'billing');
    await user.selectOptions(screen.getByLabelText('Responsible'), 'Bola');
    await user.click(screen.getByRole('button', { name: 'Save' }));
    expect(await screen.findByText('Saved.')).toBeInTheDocument();
    expect(sent(fetchImpl, `${T}/sort`)).toEqual([{ id: ID, department: 'billing', priority: 'high', assigned_to: SESSION.id }]);

    await user.click(screen.getByRole('button', { name: 'Close without an answer' }));
    expect(await screen.findByText('The ticket is closed.')).toBeInTheDocument();
  });

  it('adds, changes and removes saved answers', async () => {
    const user = userEvent.setup();
    const R = '/admin-api/v1/support-replies';
    const fetchImpl = api({ [`POST ${R}`]: { status: 409, body: { code: 'title_taken' } }, [`POST ${R}/remove`]: { status: 200, body: { status: 'removed' } } });
    show(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'Add' }));
    await user.type(screen.getByLabelText('Name'), 'DNS delay');
    await user.type(screen.getByLabelText('Text'), 'x');
    await user.click(screen.getByRole('button', { name: 'Save' }));
    expect(await screen.findByText('There is a saved answer with this name already.')).toBeInTheDocument();
    expect(sent(fetchImpl, R)).toEqual([{ id: null, title: 'DNS delay', body: 'x' }]);
    await user.click(screen.getByRole('button', { name: 'Close' }));
    await user.click(screen.getByRole('button', { name: 'Change DNS delay' }));
    await user.click(await screen.findByRole('button', { name: 'Remove' }));
    expect(sent(fetchImpl, `${R}/remove`)).toEqual([{ id: 'e'.repeat(32) }]);
  });

  it('says when the tickets cannot be loaded', async () => {
    show(api({ [`GET ${T}`]: { status: 403, body: {} } }));
    expect(await screen.findByText(/could not be loaded/)).toBeInTheDocument();
  });
});
