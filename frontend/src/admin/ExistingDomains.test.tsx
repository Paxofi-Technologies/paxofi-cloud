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
  can_link: false,
  proposals: [],
  checks: [],
  registrars: [
    registrar('domainnameapi', { completed_at: '2026-12-26T12:00:00+00:00', found: 40, unreadable: 1 }),
    registrar('namecheap', { last_code: 'registrar_unauthorised' }),
    registrar('go54', { supported: false }),
  ],
  counts: { waiting: 3, hidden: 1, gone: 0, with_email: 2, already_here: 4, assigned: 1 },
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
    expect(registrars).toHaveTextContent('This registrar gives us no list');
    expect(within(registrars).queryByRole('button', { name: /Sync go54/ })).toBeNull();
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
    expect(await screen.findByText(/That was asked for a moment ago/)).toBeInTheDocument();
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

  it('adds a domain by name at any registrar and shows the answers', async () => {
    const { posts } = show(() => overview({ checks: [{ registrar: 'go54', name: 'old.com.ng', result: 'not_at_registrar' }, { registrar: 'dynadot', name: 'b.com', result: null }] }));
    const form = await screen.findByRole('form', { name: 'Add a domain' });
    await userEvent.selectOptions(within(form).getByLabelText('Held at'), 'go54');
    await userEvent.type(within(form).getByLabelText('Domain name'), ' My-Shop.com.ng ');
    await userEvent.click(within(form).getByRole('button', { name: 'Find it' }));
    expect(await screen.findByText(/We are looking for my-shop.com.ng at go54/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Sync shop-one.com now' }));
    await waitFor(() => expect(posts()).toHaveLength(2));
    expect(posts()).toEqual([
      ['/admin-api/v1/existing-domains/check', { registrar: 'go54', name: 'my-shop.com.ng' }],
      ['/admin-api/v1/existing-domains/check', { registrar: 'domainnameapi', name: 'shop-one.com' }],
    ]);
    const answers = screen.getByRole('list', { name: 'Latest answers' });
    expect(answers).toHaveTextContent('old.com.ng at go54: Not in our account at this registrar.');
    expect(answers).toHaveTextContent('b.com at Dynadot: Looking…');
  });

  it('assigns a domain to a customer with proof and a fresh code', async () => {
    const account = 'c'.repeat(32);
    const { posts } = show(
      () => overview({ can_link: true }),
      () => json(200, { customers: [{ account_id: account, account_name: 'Ada', owner_name: 'Ada Obi', owner_email: 'ada@example.ng', ready: true }, { account_id: 'd'.repeat(32), account_name: 'Bob', owner_name: 'Bob', owner_email: 'bob@example.ng', ready: false }] }),
    );
    expect(await screen.findByRole('table', { name: 'Domains' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Assign shop-two.com' })).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Assign shop-one.com' }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.type(within(dialog).getByLabelText(/Customer’s email or name/), 'ada');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Find' }));
    expect(await within(dialog).findByText('Email not confirmed')).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Choose ada@example.ng' }));
    await userEvent.type(within(dialog).getByLabelText(/Authenticator code/), '123456');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send for approval' }));
    expect(within(dialog).getByText(/Write what proof you saw/)).toBeInTheDocument();
    await userEvent.type(within(dialog).getByLabelText(/Proof you saw/), 'Bank transfer of 3 May');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send for approval' }));
    expect(await screen.findByText(/shop-one.com waits for another staff member/)).toBeInTheDocument();
    expect(posts()).toEqual([
      ['/admin-api/v1/existing-domains/customers', { search: 'ada' }],
      ['/admin-api/v1/existing-domains/assign', { domain_id: 'a'.repeat(32), account_id: account, proof: 'Bank transfer of 3 May', code: '123456' }],
    ]);
  });

  it('lets a second person approve, and the first only take it back', async () => {
    const proposal = (id: string, name: string, over: Record<string, unknown> = {}) => ({
      id: id.repeat(32), kind: 'link', state: 'proposed', domain: name, registrar: 'dynadot', expires_at: null, owner_hint: null, customer_name: 'Ada Obi', customer_email: 'ada@example.ng', proof: 'ID seen at the office', proposed_by_name: 'Chidi', proposed_at: '2026-12-26T12:00:00+00:00', mine: false, code: null, ...over,
    });
    let answer = () => json(403, { code: 'same_staff' });
    const { posts } = show(() => overview({ can_link: true, proposals: [proposal('1', 'theirs.com'), proposal('2', 'mine.com', { mine: true, kind: 'unlink' }), proposal('3', 'bad.com', { state: 'failed', code: 'owner_changed' })] }), () => answer());
    const table = await screen.findByRole('table', { name: 'Approvals' });
    expectLabelledCells(table);
    expect(table).toHaveTextContent('the owner email at the registrar is not the one you saw');
    expect(within(table).queryByRole('button', { name: 'Review mine.com' })).toBeNull();
    expect(within(table).getByRole('button', { name: 'Take back mine.com' })).toBeInTheDocument();
    await userEvent.click(within(table).getByRole('button', { name: 'Review theirs.com' }));
    const dialog = await screen.findByRole('dialog');
    expect(dialog).toHaveTextContent('ID seen at the office');
    expect(dialog).toHaveTextContent('Dynadot does not give us the owner’s email');
    const approve = async () => {
      await userEvent.type(within(dialog).getByLabelText(/Authenticator code/), '123456');
      await userEvent.click(within(dialog).getByRole('button', { name: 'Approve' }));
    };
    await approve();
    expect(await within(dialog).findByText(/Another staff member must approve this/)).toBeInTheDocument();
    answer = () => json(200, { status: 'saved' });
    await approve();
    expect(await screen.findByText(/theirs.com is approved/)).toBeInTheDocument();
    expect(posts().at(-1)).toEqual(['/admin-api/v1/existing-domains/decide', { id: '1'.repeat(32), approve: true, code: '123456' }]);
  });

  it('shows assigned domains with their customer and takes one out', async () => {
    const { posts } = show(() => overview({ can_link: true, domains: [domain('a', 'shop-one.com', { customer_name: 'Ada Obi', customer_email: 'ada@example.ng' })] }));
    await userEvent.selectOptions(await screen.findByLabelText('Show'), 'assigned');
    const table = screen.getByRole('table', { name: 'Domains' });
    expect(table).toHaveTextContent('ada@example.ng');
    expectLabelledCells(table);
    await userEvent.click(within(table).getByRole('button', { name: 'Take out shop-one.com' }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.type(within(dialog).getByLabelText(/^Why/), 'Wrong customer chosen');
    await userEvent.type(within(dialog).getByLabelText(/Authenticator code/), '123456');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send for approval' }));
    expect(await screen.findByText(/Taking out shop-one.com waits/)).toBeInTheDocument();
    expect(posts()).toEqual([['/admin-api/v1/existing-domains/unassign', { domain_id: 'a'.repeat(32), proof: 'Wrong customer chosen', code: '123456' }]]);
  });

  it('says when the page cannot be loaded', async () => {
    render(<ExistingDomainsPage session={session} fetchImpl={vi.fn(() => json(500, {})) as unknown as typeof fetch} />);
    expect(await screen.findByText(/could not be loaded/)).toBeInTheDocument();
  });

  it('keeps the emails that prove nothing, with a fresh code (ED-9)', async () => {
    let emails: string[] = [];
    const { posts } = show(
      () => overview({ can_link: true, shared_emails: emails, domains: [domain('a', 'shop-one.com', { matched: true })] }),
      () => {
        emails = ['@paxofi.example'];
        return json(200, { status: 'saved' });
      },
    );
    expect(await screen.findByText(/automatic linking cannot be turned on/)).toBeInTheDocument();
    expect(screen.getByText('Matches a customer')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Add an email' }));
    const dialog = within(screen.getByRole('dialog'));
    await userEvent.type(dialog.getByLabelText(/^Email/), 'paxofi');
    await userEvent.type(dialog.getByLabelText(/Authenticator code/), '123456');
    await userEvent.click(dialog.getByRole('button', { name: 'Add' }));
    expect(await dialog.findByText(/like @example.com\.$/)).toBeInTheDocument();
    expect(posts()).toEqual([]);
    await userEvent.clear(dialog.getByLabelText(/^Email/));
    await userEvent.type(dialog.getByLabelText(/^Email/), ' @Paxofi.example');
    await userEvent.click(dialog.getByRole('button', { name: 'Add' }));
    expect(await screen.findByText('Every email ending in @paxofi.example')).toBeInTheDocument();
    expect(posts()).toEqual([['/admin-api/v1/existing-domains/shared-email', { address: '@paxofi.example', shared: true, code: '123456' }]]);
    expect(screen.getByRole('button', { name: 'Remove @paxofi.example' })).toBeInTheDocument();
  });
});
