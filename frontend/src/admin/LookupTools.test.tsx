import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import type { StaffSession } from './adminApi';
import { LookupCoverageCard, reasonText, TestLookupCard } from './LookupTools';

const session = { id: 's1', csrfToken: 'csrf' } as unknown as StaffSession;

function api(routes: Record<string, () => { status: number; body: unknown }>, calls: { path: string; body: unknown; headers: unknown }[] = []) {
  return vi.fn((path: string, init?: RequestInit) => {
    const key = `${init?.method ?? 'GET'} ${path}`;
    if (init?.method === 'POST') calls.push({ path, body: JSON.parse(String(init.body)), headers: init.headers });
    const route = routes[key];
    const reply = route ? route() : { status: 404, body: {} };
    return Promise.resolve(new Response(JSON.stringify(reply.body), { status: reply.status, headers: { 'content-type': 'application/json' } }));
  }) as unknown as typeof fetch;
}

const done = {
  status: 'done',
  domain: 'paxofi.ng',
  mode: 'auto',
  sources: [
    { source: 'dns', status: 'unknown', server: null, reason: 'dns.no_ns', ms: 3, reply: null },
    { source: 'registrar', status: 'not_used', server: null, reason: 'registrar.not_connected', ms: 0, reply: null },
    { source: 'rdap', status: 'available', server: 'rdap.nic.net.ng', reason: null, ms: 120, reply: null },
    { source: 'whois', status: 'available', server: 'whois.nic.net.ng', reason: null, ms: 340, reply: 'No match for paxofi.ng\n<img src=x onerror=alert(1)>' },
  ],
};

describe('TestLookupCard', () => {
  it('queues a test, polls for the answer and shows the WHOIS reply as text', async () => {
    const user = userEvent.setup();
    const calls: { path: string; body: unknown; headers: unknown }[] = [];
    let polls = 0;
    const fetchImpl = api(
      {
        'POST /admin-api/v1/domain-search/test': () => ({ status: 200, body: { id: 'a'.repeat(32) } }),
        [`GET /admin-api/v1/domain-search/test?id=${'a'.repeat(32)}`]: () => (++polls < 2 ? { status: 200, body: { status: 'pending' } } : { status: 200, body: done }),
      },
      calls,
    );
    const { container } = render(<TestLookupCard session={session} fetchImpl={fetchImpl} pollMs={1} />);

    await user.type(screen.getByLabelText('Domain name'), ' Paxofi.NG ');
    await user.click(screen.getByRole('button', { name: 'Test' }));

    const table = await screen.findByRole('table', { name: 'Lookup test result' });
    expect(calls).toEqual([{ path: '/admin-api/v1/domain-search/test', body: { domain: 'paxofi.ng' }, headers: expect.objectContaining({ 'X-CSRF-Token': 'csrf' }) }]);
    expect(within(table).getByText('Registrar not connected')).toBeTruthy();
    expect(within(table).getByText('340 ms')).toBeTruthy();
    expect(within(table).getAllByText('Available')).toHaveLength(2);
    const reply = screen.getByLabelText('WHOIS reply');
    expect(reply.textContent).toContain('<img src=x onerror=alert(1)>');
    expect(container.querySelector('img')).toBeNull();
  });

  it('explains refusals without calling the API for a bad name', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({ 'POST /admin-api/v1/domain-search/test': () => ({ status: 429, body: { code: 'throttled' } }) });
    render(<TestLookupCard session={session} fetchImpl={fetchImpl} pollMs={1} />);

    await user.type(screen.getByLabelText('Domain name'), 'paxofi');
    await user.click(screen.getByRole('button', { name: 'Test' }));
    expect(await screen.findByText('Enter a full domain name, like paxofi.com.ng.')).toBeTruthy();
    expect(fetchImpl).not.toHaveBeenCalled();

    await user.clear(screen.getByLabelText('Domain name'));
    await user.type(screen.getByLabelText('Domain name'), 'paxofi.ng');
    await user.click(screen.getByRole('button', { name: 'Test' }));
    expect(await screen.findByText(/Too many tests/)).toBeTruthy();
  });

  it('says so when the answer expired', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({
      'POST /admin-api/v1/domain-search/test': () => ({ status: 200, body: { id: 'b'.repeat(32) } }),
      [`GET /admin-api/v1/domain-search/test?id=${'b'.repeat(32)}`]: () => ({ status: 200, body: { status: 'expired' } }),
    });
    render(<TestLookupCard session={session} fetchImpl={fetchImpl} pollMs={1} />);

    await user.type(screen.getByLabelText('Domain name'), 'paxofi.ng');
    await user.click(screen.getByRole('button', { name: 'Test' }));
    expect(await screen.findByText(/No answer came back/)).toBeTruthy();
  });
});

const coverage = {
  extensions: [
    {
      tld: 'com',
      on_sale: true,
      mode: 'auto',
      rdap_server: 'rdap.verisign.com',
      whois_server: null,
      whois_asked: false,
      registrar: true,
      dns_only: false,
      last: { source: 'rdap', server: 'rdap.verisign.com', at: '2026-12-06T10:00:00+00:00' },
      self_test: {
        at: '2026-12-06T03:00:00+00:00',
        sources: { dns: { verdict: 'works' }, registrar: { verdict: 'works' }, rdap: { verdict: 'wrong', reason: null }, whois: { verdict: 'none', reason: 'whois.no_server' } },
      },
    },
    { tld: 'zz', on_sale: true, mode: 'auto', rdap_server: null, whois_server: null, whois_asked: true, registrar: false, dns_only: true, last: null, self_test: null },
    { tld: 'ng', on_sale: true, mode: 'whois', rdap_server: null, whois_server: 'whois.nic.net.ng', whois_asked: true, registrar: true, dns_only: false, last: null, self_test: null },
    {
      tld: 'br.com',
      on_sale: true,
      mode: 'auto',
      rdap_server: 'rdap.verisign.com',
      whois_server: null,
      whois_asked: true,
      registrar: true,
      private: true,
      dns_only: false,
      last: null,
      self_test: {
        at: '2026-12-06T03:00:00+00:00',
        sources: { dns: { verdict: 'works' }, registrar: { verdict: 'works' }, rdap: { verdict: 'none', reason: 'rdap.private_extension' }, whois: { verdict: 'none' } },
      },
    },
    {
      tld: 'tr',
      on_sale: true,
      mode: 'auto',
      rdap_server: null,
      whois_server: 'whois.trabis.gov.tr',
      whois_asked: true,
      registrar: true,
      dns_only: false,
      last: null,
      self_test: {
        at: '2026-12-06T03:00:00+00:00',
        sources: { dns: { verdict: 'no_answer', reason: 'dns.no_ns' }, registrar: { verdict: 'works' }, rdap: { verdict: 'none' }, whois: { verdict: 'reserved_name' } },
      },
    },
  ],
  health: [{ source: 'whois', server: 'whois.nic.net.ng', answered: 5, unknown: 1, failed: 2, last_failure: 'whois.timeout', last_failure_at: '2026-12-06T09:00:00+00:00' }],
  registrar: { outcome: 'not_connected', asked: 3, answered: 0, at: '2026-12-06T10:00:00+00:00' },
  self_test: { started_at: '2026-12-06T03:00:00+00:00', total: 3, pending: 1 },
};

describe('LookupCoverageCard', () => {
  it('shows health, coverage and flags DNS-only and wrong answers', async () => {
    const user = userEvent.setup();
    render(<LookupCoverageCard fetchImpl={api({ 'GET /admin-api/v1/domain-search/coverage': () => ({ status: 200, body: coverage }) })} />);

    const health = await screen.findByRole('table', { name: 'Lookup health' });
    expect(within(health).getByText('whois.nic.net.ng')).toBeTruthy();
    expect(within(health).getByText(/Timed out/)).toBeTruthy();
    expect(screen.getByText(/2 of 3 checked/)).toBeTruthy();
    expect(screen.getByText(/Registrar not connected, 0 of 3 names answered/)).toBeTruthy();
    expect(screen.getByText(/1 extension on sale has no lookup server that covers its names/)).toBeTruthy();
    expect(screen.getByText(/1 extension has a source that gave a wrong answer/)).toBeTruthy();

    const table = screen.getByRole('table', { name: 'Lookup coverage' });
    expect(within(table).getByText('DNS only')).toBeTruthy();
    expect(within(table).getByText('Wrong answer')).toBeTruthy();
    expect(within(table).getByText('Not learned yet')).toBeTruthy();
    // DS-33 and DS-34: a private extension and a held-back test name are not problems.
    expect(within(table).getByText('Private extension')).toBeTruthy();
    expect(within(table).getAllByText('Not used')).toHaveLength(2);
    expect(within(table).getByTitle(/Private extension: the registry does not cover names under it/)).toBeTruthy();
    expect(within(table).getByText('Test name held back')).toBeTruthy();

    await user.click(screen.getByLabelText('Only problems'));
    expect(within(table).queryByText('.ng')).toBeNull();
    expect(within(table).getAllByRole('row')).toHaveLength(3);
  });

  it('says when it could not load', async () => {
    render(<LookupCoverageCard fetchImpl={api({})} />);
    expect(await screen.findByText(/could not be loaded/)).toBeTruthy();
  });

  it('turns reason codes into words and keeps unknown codes', () => {
    expect(reasonText('whois.not_public')).toMatch(/private address/);
    expect(reasonText('whois.something_new')).toBe('whois.something_new');
    expect(reasonText(null)).toBe('');
  });
});
