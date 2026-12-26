import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { MyDomainsScreen } from './MyDomainsScreen';

function json(status: number, body: unknown, headers: Record<string, string> = {}) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json', ...headers } });
}

function server(routes: Record<string, (init?: RequestInit) => Response>) {
  return vi.fn((path: string, init?: RequestInit) => {
    const route = routes[`${init?.method ?? 'GET'} ${path}`];
    return Promise.resolve(route ? route(init) : json(404, { code: 'route_not_found' }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

const COM = 'f1000000000000000000000000000001';
const DOMAIN = {
  id: COM,
  name: 'example.com',
  expires_at: '2027-12-01T10:00:00+00:00',
  privacy: 'private',
  change: null,
  changeable: true,
  unchangeable_reason: null,
  nameservers: { current: null, change: null, changeable: true, unchangeable_reason: null },
};
const WWW = { id: 'r1000000000000000000000000000001', name: 'www', type: 'A', ttl: 3600, value: '192.0.2.1' };
const zone = (records: unknown[], over: Record<string, unknown> = {}) => ({
  zone: { domain_id: COM, domain: 'example.com', records, pending: false, problem: null, editable: true, unavailable_reason: null, max_records: 500, ...over },
});
const ZONE_PATH = `GET /api/v1/domains/dns?domain_id=${COM}`;

async function openDns(user: ReturnType<typeof userEvent.setup>) {
  const row = (await screen.findByText('example.com')).closest('tr') as HTMLElement;
  await user.click(within(row).getByRole('button', { name: 'DNS records for example.com' }));
  return screen.findByRole('dialog');
}

describe('MyDomainsScreen DNS records (domain management DM-2, DM-14, DM-15)', () => {
  it('lists the records and adds one, sending the CSRF token', async () => {
    const user = userEvent.setup();
    const posted: unknown[] = [];
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [DOMAIN] }),
      [ZONE_PATH]: () => json(200, zone([WWW])),
      'POST /api/v1/domains/dns/records': (init) => {
        posted.push({ body: JSON.parse(String(init?.body)), csrf: (init?.headers as Record<string, string>)['X-CSRF-Token'] });
        return json(202, zone([WWW, { id: 'r2000000000000000000000000000002', name: '@', type: 'MX', ttl: 3600, value: 'mail.host.net', priority: 10 }], { pending: true }));
      },
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);

    const dialog = await openDns(user);
    expect(await within(dialog).findByText('www.example.com')).toBeInTheDocument();
    expect(within(dialog).getByText('192.0.2.1')).toBeInTheDocument();

    await user.selectOptions(within(dialog).getByLabelText('Type'), 'MX');
    await user.type(within(dialog).getByLabelText('Mail server'), 'mail.host.net');
    await user.click(within(dialog).getByRole('button', { name: 'Add record' }));

    expect(posted).toEqual([{ body: { domain_id: COM, type: 'MX', name: '@', ttl: 3600, value: 'mail.host.net', priority: 10 }, csrf: 'csrf-1' }]);
    expect(await within(dialog).findByText(/Record added/)).toBeInTheDocument();
    expect(within(dialog).getByText('10 mail.host.net')).toBeInTheDocument();
    expect(within(dialog).getByText(/Sending your latest changes/)).toBeInTheDocument();
  });

  it('names the column of every value in both tables, for the stacked view on small screens', async () => {
    const user = userEvent.setup();
    render(
      <MyDomainsScreen
        csrfToken="csrf-1"
        fetchImpl={server({ 'GET /api/v1/domains?page=1': () => json(200, { domains: [DOMAIN] }), [ZONE_PATH]: () => json(200, zone([WWW])) })}
      />,
    );
    const labels = (root: HTMLElement) => within(root).getAllByRole('cell').map((cell) => cell.getAttribute('data-label'));
    const row = (await screen.findByText('example.com')).closest('tr') as HTMLElement;
    expect(labels(row)).toEqual([null, 'Expires', 'Renewal', 'Name servers', 'WHOIS privacy', null]);

    const dialog = await openDns(user);
    const record = (await within(dialog).findByText('www.example.com')).closest('tr') as HTMLElement;
    expect(labels(record)).toEqual([null, 'Type', 'Value', 'TTL', null]);
    expect(within(dialog).getAllByRole('columnheader').map((h) => h.textContent)).toEqual(['Name', 'Type', 'Value', 'TTL', 'Change']);
  });

  it('edits and deletes a record by its id', async () => {
    const user = userEvent.setup();
    const posted: [string, unknown][] = [];
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [DOMAIN] }),
      [ZONE_PATH]: () => json(200, zone([WWW])),
      'POST /api/v1/domains/dns/records/update': (init) => {
        posted.push(['update', JSON.parse(String(init?.body))]);
        return json(202, zone([{ ...WWW, value: '192.0.2.2' }]));
      },
      'POST /api/v1/domains/dns/records/delete': (init) => {
        posted.push(['delete', JSON.parse(String(init?.body))]);
        return json(202, zone([]));
      },
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    const dialog = await openDns(user);

    await user.click(await within(dialog).findByRole('button', { name: 'Edit A record for www.example.com' }));
    const value = within(dialog).getByLabelText('IPv4 address');
    expect(value).toHaveValue('192.0.2.1');
    await user.clear(value);
    await user.type(value, '192.0.2.2');
    await user.click(within(dialog).getByRole('button', { name: 'Save record' }));
    expect(await within(dialog).findByText('192.0.2.2')).toBeInTheDocument();

    await user.click(within(dialog).getByRole('button', { name: 'Delete A record for www.example.com' }));
    await user.click(within(dialog).getByRole('button', { name: 'Delete record' }));
    expect(await within(dialog).findByText('This domain has no DNS records yet.')).toBeInTheDocument();
    expect(posted).toEqual([
      ['update', { domain_id: COM, record_id: WWW.id, type: 'A', name: 'www', ttl: 3600, value: '192.0.2.2' }],
      ['delete', { domain_id: COM, record_id: WWW.id }],
    ]);
  });

  it('shows field errors from the server and the hourly limit', async () => {
    const user = userEvent.setup();
    let calls = 0;
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [DOMAIN] }),
      [ZONE_PATH]: () => json(200, zone([])),
      'POST /api/v1/domains/dns/records': () =>
        ++calls === 1 ? json(422, { code: 'validation_failed', errors: { value: 'invalid' } }) : json(429, { code: 'too_many_requests' }, { 'retry-after': '600' }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    const dialog = await openDns(user);

    await user.type(await within(dialog).findByLabelText('IPv4 address'), '999.1.1.1');
    await user.click(within(dialog).getByRole('button', { name: 'Add record' }));
    expect(await within(dialog).findByText('This is not valid for this record type.')).toBeInTheDocument();

    await user.click(within(dialog).getByRole('button', { name: 'Add record' }));
    expect(await within(dialog).findByText(/try again in 10 minutes/)).toBeInTheDocument();
  });

  it('is read-only for roles that cannot manage domains and for domains without DNS hosting', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [DOMAIN] }),
      [ZONE_PATH]: () => json(200, zone([WWW])),
    });
    const { unmount } = render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canManage={false} />);
    let dialog = await openDns(user);
    expect(await within(dialog).findByText('www.example.com')).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: /Edit A record/ })).not.toBeInTheDocument();
    expect(within(dialog).queryByRole('form', { name: 'Add a DNS record' })).not.toBeInTheDocument();
    expect(within(dialog).getByText(/Your role can view these records/)).toBeInTheDocument();
    unmount();

    const notLive = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [DOMAIN] }),
      [ZONE_PATH]: () => json(200, zone([], { editable: false, unavailable_reason: 'dns_not_live' })),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={notLive} />);
    dialog = await openDns(user);
    expect(await within(dialog).findByText('DNS hosting is not available for this domain yet.')).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Add record' })).not.toBeInTheDocument();
  });

  it('marks a record that points at an unused PaxofiCloud name (provisioning PV-352)', async () => {
    const user = userEvent.setup();
    const STALE = { id: 'r3000000000000000000000000000003', name: 'shop', type: 'CNAME', ttl: 3600, value: 'old-site.paxoficloud.com', flagged: true };
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [DOMAIN] }),
      [ZONE_PATH]: () => json(200, zone([WWW, STALE])),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);

    const dialog = await openDns(user);
    expect(await within(dialog).findByText(/points at a PaxofiCloud name that is not in use/)).toBeInTheDocument();
    const staleRow = within(dialog).getByText('shop.example.com').closest('tr') as HTMLElement;
    expect(within(staleRow).getByText('Check this')).toBeInTheDocument();
    const wwwRow = within(dialog).getByText('www.example.com').closest('tr') as HTMLElement;
    expect(within(wwwRow).queryByText('Check this')).not.toBeInTheDocument();
  });
});
