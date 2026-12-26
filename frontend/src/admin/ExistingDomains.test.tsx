import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { expectLabelledCells } from '../test/stackedTable';
import { ExistingDomainsPage } from './ExistingDomains';
import type { StaffSession } from './adminApi';

const session = { csrfToken: 'csrf' } as StaffSession;
const registrar = (name: string, over: Record<string, unknown> = {}) => ({ registrar: name, supported: true, waiting: false, tried_at: null, completed_at: null, last_code: null, found: 0, unreadable: 0, ...over });
const domain = (id: string, name: string, over: Record<string, unknown> = {}) => ({ id: id.repeat(32), registrar: 'domainnameapi', name, active: true, expires_at: '2027-05-01T00:00:00+00:00', owner_hint: 's•••@g•••.com', owner_read: true, ...over });
const overview = (over: Record<string, unknown> = {}) => ({
  simulated: false,
  can_manage: true,
  registrars: [
    registrar('domainnameapi', { completed_at: '2026-12-26T12:00:00+00:00', found: 40, unreadable: 1 }),
    registrar('namecheap', { last_code: 'registrar_unauthorised' }),
    registrar('go54', { supported: false }),
  ],
  counts: { waiting: 3, hidden: 1, gone: 0, with_email: 2, already_here: 4 },
  domains: [domain('a', 'shop-one.com'), domain('b', 'shop-two.com', { owner_hint: null, active: false }), domain('c', 'shop-three.com', { owner_hint: null, owner_read: false, expires_at: null })],
  limit: 200,
  ...over,
});
const json = (status: number, body: unknown, headers: Record<string, string> = {}) => Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json', ...headers } }));

function show(body: () => unknown, change: () => Promise<Response> = () => json(200, { status: 'saved' })) {
  const fetchImpl = vi.fn((_path: string, init?: RequestInit) => (init?.method === 'POST' ? change() : json(200, body())));
  render(<ExistingDomainsPage session={session} fetchImpl={fetchImpl as unknown as typeof fetch} />);
  const posts = () => fetchImpl.mock.calls.filter(([, init]) => init?.method === 'POST').map(([path, init]) => [path, JSON.parse(String(init?.body))]);
  const gets = () => fetchImpl.mock.calls.filter(([, init]) => init?.method !== 'POST').map(([path]) => path);
  return { posts, gets };
}

afterEach(() => vi.useRealTimers());

describe('ExistingDomainsPage (THREAT-MODEL-EXISTING-DOMAINS.md ED-17)', () => {
  it('shows each registrar and the domains with a masked owner', async () => {
    show(() => overview());
    const domains = await screen.findByRole('table', { name: 'Domains' });
    const registrars = screen.getByRole('table', { name: 'Registrars' });
    expectLabelledCells(domains);
    expectLabelledCells(registrars);
    expect(registrars).toHaveTextContent('Up to date');
    expect(registrars).toHaveTextContent('1 could not be read');
    expect(registrars).toHaveTextContent('The registrar refused our API key');
    expect(registrars).toHaveTextContent('Not connected yet');
    expect(within(registrars).queryByRole('button', { name: /go54/ })).toBeNull();
    expect(domains).toHaveTextContent('s•••@g•••.com');
    expect(domains).toHaveTextContent('None at the registrar');
    expect(domains).toHaveTextContent('Not read yet');
    expect(domains).toHaveTextContent('Not active');
  });

  it('asks for one registrar or all of them', async () => {
    const { posts } = show(() => overview());
    await userEvent.click(await screen.findByRole('button', { name: 'Sync DomainNameAPI now' }));
    expect(await screen.findByText(/DomainNameAPI is being synced/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Sync all registrars' }));
    expect(await screen.findByText(/All registrars are being synced/)).toBeInTheDocument();
    expect(posts()).toEqual([
      ['/admin-api/v1/existing-domains/sync', { registrar: 'domainnameapi' }],
      ['/admin-api/v1/existing-domains/sync', { registrar: null }],
    ]);
  });

  it('says when a sync was asked for a moment ago', async () => {
    show(() => overview(), () => json(429, { code: 'too_many_attempts' }, { 'retry-after': '300' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Sync all registrars' }));
    expect(await screen.findByText(/That was synced a moment ago/)).toBeInTheDocument();
  });

  it('looks again by itself while a sync is running', async () => {
    vi.useFakeTimers();
    let waiting = true;
    const { gets } = show(() => overview({ registrars: [registrar('namecheap', { waiting })] }));
    await act(() => vi.advanceTimersByTimeAsync(0));
    expect(screen.getByText('Syncing…')).toBeInTheDocument();
    waiting = false;
    await act(() => vi.advanceTimersByTimeAsync(10_000));
    expect(screen.queryByText('Syncing…')).toBeNull();
    await act(() => vi.advanceTimersByTimeAsync(60_000));
    expect(gets()).toHaveLength(2);
  });

  it('hides a domain, and shows a hidden one again', async () => {
    const { posts, gets } = show(() => overview());
    await userEvent.click(await screen.findByRole('button', { name: 'Hide shop-one.com' }));
    expect(await screen.findByText('shop-one.com is hidden.')).toBeInTheDocument();
    await userEvent.selectOptions(screen.getByLabelText('Show'), 'hidden');
    await waitFor(() => expect(gets().at(-1)).toContain('state=hidden'));
    await userEvent.click(await screen.findByRole('button', { name: 'Show shop-one.com' }));
    expect(await screen.findByText('shop-one.com is back in the list.')).toBeInTheDocument();
    expect(posts().map(([, body]) => body)).toEqual([
      { id: 'a'.repeat(32), hidden: true },
      { id: 'a'.repeat(32), hidden: false },
    ]);
  });

  it('searches, and staff who may only look get no buttons', async () => {
    const { gets } = show(() => overview({ can_manage: false, domains: [], simulated: true }));
    await userEvent.type(await screen.findByLabelText('Domain contains'), 'Nothing');
    await userEvent.selectOptions(screen.getByLabelText('Registrar'), 'namecheap');
    await userEvent.click(screen.getByRole('button', { name: 'Search' }));
    await waitFor(() => expect(gets().at(-1)).toBe('/admin-api/v1/existing-domains?state=waiting&registrar=namecheap&search=nothing'));
    expect(await screen.findByText('No domain matches your search.')).toBeInTheDocument();
    expect(screen.getByText(/This is a test site/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Sync|Hide/ })).toBeNull();
  });

  it('says when the page cannot be loaded', async () => {
    render(<ExistingDomainsPage session={session} fetchImpl={vi.fn(() => json(500, {})) as unknown as typeof fetch} />);
    expect(await screen.findByText(/could not be loaded/)).toBeInTheDocument();
  });
});
