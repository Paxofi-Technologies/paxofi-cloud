import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { OUR_HOSTS } from '../lib/nameServers';
import { DnsScreen } from './DnsScreen';

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

function server(routes: Record<string, (init?: RequestInit) => Response>) {
  return vi.fn((path: string, init?: RequestInit) => {
    const route = routes[`${init?.method ?? 'GET'} ${path}`];
    return Promise.resolve(route ? route(init) : json(404, { code: 'route_not_found' }));
  }) as unknown as typeof fetch;
}

const id = (n: number) => `f${String(n).padStart(31, '0')}`;
const domain = (n: number, name: string, nameservers: Record<string, unknown> = {}, over: Record<string, unknown> = {}) => ({
  id: id(n),
  name,
  expires_at: '2099-12-01T10:00:00+00:00',
  privacy: 'private',
  change: null,
  changeable: true,
  unchangeable_reason: null,
  nameservers: { current: [...OUR_HOSTS], ours: true, change: null, changeable: true, unchangeable_reason: null, ...nameservers },
  ...over,
});
const ELSEWHERE = { current: ['ns1.old.net', 'ns2.old.net'], ours: false };
const QUEUED = { nameservers: [...OUR_HOSTS], state: 'queued', code: null, requested_at: '2027-01-04T09:00:00+00:00' };
const LIST = 'GET /api/v1/domains?page=1';
const rowOf = async (name: string) => (await screen.findByText(name)).closest('article') as HTMLElement;
const show = (fetchImpl: typeof fetch, over: Partial<Parameters<typeof DnsScreen>[0]> = {}) => render(<DnsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canManage mfaEnabled {...over} />);

describe('DnsScreen (THREAT-MODEL-PROVISIONING.md PV-399)', () => {
  it('says where each domain is managed and opens its records', async () => {
    const user = userEvent.setup();
    show(
      server({
        [LIST]: () => json(200, { domains: [domain(1, 'example.com'), domain(2, 'example.net', ELSEWHERE)] }),
        [`GET /api/v1/domains/dns?domain_id=${id(1)}`]: () =>
          json(200, { zone: { domain_id: id(1), domain: 'example.com', records: [{ id: 'r1000000000000000000000000000001', name: 'www', type: 'A', ttl: 3600, value: '192.0.2.1' }], pending: false, problem: null, editable: true, unavailable_reason: null, max_records: 500 } }),
      }),
    );

    const ours = await rowOf('example.com');
    expect(within(ours).getByText('Managed here')).toBeInTheDocument();
    expect(within(ours).queryByRole('button', { name: /Manage the DNS of/ })).not.toBeInTheDocument();
    const other = await rowOf('example.net');
    expect(within(other).getByText('Managed elsewhere')).toBeInTheDocument();
    expect(within(other).getByText('Uses ns1.old.net, ns2.old.net.')).toBeInTheDocument();

    await user.click(within(ours).getByRole('button', { name: 'DNS records for example.com' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('www.example.com')).toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'Add record' })).toBeInTheDocument();
  });

  it('moves a domain to our name servers with the password and code', async () => {
    const user = userEvent.setup();
    const posted: unknown[] = [];
    show(
      server({
        [LIST]: () => json(200, { domains: [domain(2, 'example.net', ELSEWHERE)] }),
        'POST /api/v1/domains/nameservers': (init) => {
          posted.push(JSON.parse(String(init?.body)));
          return json(202, { domain: domain(2, 'example.net', { ...ELSEWHERE, ours: true, change: QUEUED }) });
        },
      }),
    );

    await user.click(within(await rowOf('example.net')).getByRole('button', { name: 'Manage the DNS of example.net here' }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByLabelText('Name server 1')).toHaveValue('ns1.paxofi.cloud');
    expect(within(dialog).getByText(/Copy your current records first/)).toBeInTheDocument();
    await user.type(within(dialog).getByLabelText(/^Password/), 'secret pass');
    await user.type(within(dialog).getByLabelText(/^Verification code/), '123456');
    await user.click(within(dialog).getByRole('button', { name: 'Change name servers' }));

    expect(await screen.findByText(/Add its DNS records now/)).toBeInTheDocument();
    expect(posted).toEqual([{ domain_id: id(2), nameservers: [...OUR_HOSTS], password: 'secret pass', code: '123456' }]);
    const row = await rowOf('example.net');
    expect(within(row).getByText('Changing')).toBeInTheDocument();
    expect(within(row).queryByRole('button', { name: /Manage the DNS of/ })).not.toBeInTheDocument();
  });

  it('offers the move only to a role that may, and never for a suspended domain', async () => {
    const routes = { [LIST]: () => json(200, { domains: [domain(2, 'example.net', ELSEWHERE), domain(3, 'held.net', ELSEWHERE, { suspended: 'phishing' })] }) };
    const { unmount } = show(server(routes));
    await rowOf('example.net');
    expect(screen.getAllByRole('button', { name: /Manage the DNS of/ })).toHaveLength(1);
    unmount();
    show(server(routes), { canManage: false });
    await rowOf('example.net');
    expect(screen.queryByRole('button', { name: /Manage the DNS of/ })).not.toBeInTheDocument();
  });

  it('leaves out domains that are gone and searches a long list', async () => {
    const user = userEvent.setup();
    const names = ['alpha.com', 'beta.com', 'gamma.com', 'delta.com'];
    show(server({ [LIST]: () => json(200, { domains: [...names.map((n, i) => domain(i + 1, n)), domain(9, 'gone.com', {}, { expires_at: '2020-01-01T00:00:00+00:00', grace_ends_at: '2020-02-01T00:00:00+00:00', redemption_ends_at: '2020-03-01T00:00:00+00:00' })] }) }));
    await rowOf('alpha.com');
    expect(screen.queryByText('gone.com')).not.toBeInTheDocument();
    await user.type(screen.getByLabelText('Search your domains'), 'BET');
    expect(screen.getByText('1 of 4 domains')).toBeInTheDocument();
    expect(screen.getByText('beta.com')).toBeInTheDocument();
    expect(screen.queryByText('alpha.com')).not.toBeInTheDocument();
  });

  it('says so when there are no domains or the list cannot be loaded', async () => {
    const { unmount } = show(server({ [LIST]: () => json(200, { domains: [] }) }), { onFindDomains: vi.fn() });
    expect(await screen.findByText('No domains yet')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Find a domain' })).toBeInTheDocument();
    unmount();
    show(server({ [LIST]: () => json(503, { code: 'unavailable' }) }));
    expect(await screen.findByText(/We could not load your domains/)).toBeInTheDocument();
  });
});
