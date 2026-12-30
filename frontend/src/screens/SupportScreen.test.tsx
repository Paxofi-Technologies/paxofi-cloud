import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { SupportScreen } from './SupportScreen';

const ID = 'c'.repeat(32);
const TICKET = { id: ID, reference: 'S-ABCD2345', department: 'technical', priority: 'high', subject: 'My site is down', service: { type: 'hosting', name: 'adastores.example' }, status: 'answered', created_at: '2027-01-13T09:00:00Z', last_message_at: '2027-01-13T10:00:00Z' };
const MESSAGES = [
  { from: 'customer', name: 'Ada Okafor', body: 'Hello,\nit is down <b>now</b> https://evil.example', created_at: '2027-01-13T09:00:00Z' },
  { from: 'staff', name: 'PaxofiCloud support', body: 'It is back.', created_at: '2027-01-13T10:00:00Z' },
];
const LIST = { tickets: [TICKET], services: [{ type: 'domain', id: 'd'.repeat(32), name: 'adastores.example' }] };

function api(answers: Record<string, { status: number; body: unknown; headers?: Record<string, string> }>) {
  return vi.fn((url: string, init?: RequestInit) => {
    const answer = answers[`${init?.method ?? 'GET'} ${url.split('?')[0] ?? ''}`] ?? { status: 500, body: {} };
    return Promise.resolve(new Response(JSON.stringify(answer.body), { status: answer.status, headers: { 'content-type': 'application/json', ...answer.headers } }));
  });
}
const T = '/api/v1/support/tickets';
const show = (fetchImpl: ReturnType<typeof api>, canManage = true) => render(<SupportScreen csrfToken="csrf-1" fetchImpl={fetchImpl as unknown as typeof fetch} canManage={canManage} />);
const sent = (fetchImpl: ReturnType<typeof api>, url: string) => {
  const call = fetchImpl.mock.calls.find(([u, init]) => u === url && init?.method === 'POST');
  return { body: JSON.parse(String(call?.[1]?.body)) as unknown, headers: call?.[1]?.headers as Record<string, string> };
};

describe('SupportScreen (THREAT-MODEL-SUPPORT.md)', () => {
  it('opens a ticket about one of the services and shows it from the answer', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({ [`GET ${T}`]: { status: 200, body: { ...LIST, tickets: [] } }, [`POST ${T}`]: { status: 201, body: { ticket: { ...TICKET, status: 'open' }, messages: MESSAGES.slice(0, 1) } } });
    show(fetchImpl);
    expect(await screen.findByText('You have no tickets yet.')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'New ticket' }));
    expect(screen.getByText(/Never send us a password, a card number/)).toBeInTheDocument();
    await user.selectOptions(screen.getByLabelText('How urgent is it?'), 'high');
    await user.selectOptions(screen.getByLabelText('What is it about? (optional)'), 'adastores.example (domain)');
    await user.type(screen.getByLabelText('Subject'), 'My site is down');
    await user.type(screen.getByLabelText('Message'), 'Hello');
    await user.click(screen.getByRole('button', { name: 'Send' }));

    expect(await screen.findByRole('heading', { level: 1, name: 'My site is down' })).toBeInTheDocument();
    expect(screen.getByText(/We received your ticket/)).toBeInTheDocument();
    const { body, headers } = sent(fetchImpl, T);
    expect(body).toEqual({ department: 'technical', priority: 'high', subject: 'My site is down', message: 'Hello', service_type: 'domain', service_id: 'd'.repeat(32) });
    expect(headers['X-CSRF-Token']).toBe('csrf-1');
    // It was in the answer, so it is not asked for again.
    expect(fetchImpl).toHaveBeenCalledTimes(2);
  });

  it('keeps what was typed when it is refused, and says which field is wrong', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({ [`GET ${T}`]: { status: 200, body: LIST }, [`POST ${T}`]: { status: 422, body: { code: 'validation_failed', errors: { message: 'card_number', subject: 'required' } } } });
    show(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'New ticket' }));
    await user.type(screen.getByLabelText('Message'), 'My card is 1');
    await user.click(screen.getByRole('button', { name: 'Send' }));
    expect(await screen.findByText(/This looks like a card number/)).toBeInTheDocument();
    expect(screen.getByLabelText('Message')).toHaveTextContent('My card is 1');
    expect(screen.getByLabelText('Message')).toBeInvalid();
    expect(screen.getByLabelText('Subject')).toBeInvalid();
  });

  it('shows messages as plain text, and answers and closes', async () => {
    const user = userEvent.setup();
    const closed = { ticket: { ...TICKET, status: 'closed' }, messages: MESSAGES };
    const fetchImpl = api({
      [`GET ${T}`]: { status: 200, body: LIST },
      [`GET ${T}/detail`]: { status: 200, body: { ticket: TICKET, messages: MESSAGES } },
      [`POST ${T}/reply`]: { status: 200, body: { ticket: { ...TICKET, status: 'open' }, messages: [...MESSAGES, { ...MESSAGES[0], body: 'Thank you' }] } },
      [`POST ${T}/close`]: { status: 200, body: closed },
    });
    show(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'My site is down' }));
    const messages = await screen.findByRole('list', { name: 'Messages' });
    expect(within(messages).getByText(/it is down <b>now<\/b> https:\/\/evil\.example/)).toBeInTheDocument();
    expect(within(messages).queryByRole('link')).toBeNull();

    await user.type(screen.getByLabelText('Message'), 'Thank you');
    await user.click(screen.getByRole('button', { name: 'Send' }));
    expect(await screen.findByText('Your message was sent.')).toBeInTheDocument();
    expect(screen.getByLabelText('Message')).toBeEmptyDOMElement();
    expect(sent(fetchImpl, `${T}/reply`).body).toEqual({ id: ID, message: 'Thank you' });

    await user.click(screen.getByRole('button', { name: 'It is solved, close it' }));
    expect(await screen.findByText(/Writing here opens it again/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'It is solved, close it' })).toBeNull();
  });

  it('says why a write was refused', async () => {
    const user = userEvent.setup();
    const detail = { status: 200, body: { ticket: TICKET, messages: MESSAGES } };
    for (const [answer, words] of [
      [{ status: 409, body: { code: 'ticket_full' } }, /too many messages/],
      [{ status: 429, body: {}, headers: { 'retry-after': '3600' } }, /Please try again in about an hour/],
      [{ status: 503, body: {} }, /We could not send this/],
    ] as const) {
      const { unmount } = show(api({ [`GET ${T}`]: { status: 200, body: LIST }, [`GET ${T}/detail`]: detail, [`POST ${T}/reply`]: answer }));
      await user.click(await screen.findByRole('button', { name: 'My site is down' }));
      await user.type(await screen.findByLabelText('Message'), 'x');
      await user.click(screen.getByRole('button', { name: 'Send' }));
      expect(await screen.findByText(words)).toBeInTheDocument();
      expect(screen.getByLabelText('Message')).toHaveTextContent('x');
      unmount();
    }
  });

  it('only shows to a role that may not write', async () => {
    const user = userEvent.setup();
    show(api({ [`GET ${T}`]: { status: 200, body: LIST }, [`GET ${T}/detail`]: { status: 200, body: { ticket: TICKET, messages: MESSAGES } } }), false);
    await user.click(await screen.findByRole('button', { name: 'My site is down' }));
    expect(await screen.findByText('It is back.')).toBeInTheDocument();
    expect(screen.queryByLabelText('Message')).toBeNull();
    await user.click(screen.getByRole('button', { name: 'All tickets' }));
    expect(await screen.findByText('Answered')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'New ticket' })).toBeNull();
  });

  it('says when the list cannot be loaded', async () => {
    show(api({}));
    expect(await screen.findByText(/could not be loaded/)).toBeInTheDocument();
  });
});
