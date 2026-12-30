import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { MyDomainsScreen } from './MyDomainsScreen';

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

function server(routes: Record<string, (init?: RequestInit) => Response>) {
  return vi.fn((path: string, init?: RequestInit) => {
    const route = routes[`${init?.method ?? 'GET'} ${path}`];
    return Promise.resolve(route ? route(init) : json(404, { code: 'route_not_found' }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

const COM = 'f1000000000000000000000000000001';
const QUEUED = { nameservers: ['a.dns.net', 'b.dns.net'], state: 'queued', code: null, requested_at: '2026-12-14T09:00:00+00:00' };
const domain = (nameservers: Record<string, unknown> = {}, over: Record<string, unknown> = {}) => ({
  id: COM,
  name: 'example.com',
  expires_at: '2027-12-01T10:00:00+00:00',
  privacy: 'private',
  change: null,
  changeable: true,
  unchangeable_reason: null,
  nameservers: { current: null, change: null, changeable: true, unchangeable_reason: null, ...nameservers },
  ...over,
});

const rowOf = async () => (await screen.findByText('example.com')).closest('article') as HTMLElement;

describe('MyDomainsScreen name servers (THREAT-MODEL-PROVISIONING.md PV-166 to PV-173)', () => {
  it('fills in our own name servers with one click, unless the domain already uses them', async () => {
    const user = userEvent.setup();
    const at = (ns: Record<string, unknown>) => server({ 'GET /api/v1/domains?page=1': () => json(200, { domains: [domain(ns)] }) });
    const { unmount } = render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={at({ current: ['ns1.old.net', 'ns2.old.net'], ours: false })} />);
    await user.click(within(await rowOf()).getByRole('button', { name: 'Change name servers for example.com' }));
    let dialog = await screen.findByRole('dialog');
    await user.click(within(dialog).getByRole('button', { name: 'Use PaxofiCloud name servers' }));
    expect([1, 2].map((n) => within(dialog).getByLabelText<HTMLInputElement>(`Name server ${n}`).value)).toEqual(['ns1.paxofi.cloud', 'ns2.paxofi.cloud']);
    expect(within(dialog).getByLabelText('Name server 3 (optional)')).toHaveValue('ns3.paxofi.cloud');
    unmount();

    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={at({ current: ['ns1.paxofi.cloud', 'ns2.paxofi.cloud'], ours: true })} />);
    await user.click(within(await rowOf()).getByRole('button', { name: 'Change name servers for example.com' }));
    dialog = await screen.findByRole('dialog');
    expect(within(dialog).queryByRole('button', { name: 'Use PaxofiCloud name servers' })).not.toBeInTheDocument();
  });

  it('changes name servers with the password and code, sending the CSRF token', async () => {
    const user = userEvent.setup();
    const posted: unknown[] = [];
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain({ current: ['ns1.old.net', 'ns2.old.net'] })] }),
      'POST /api/v1/domains/nameservers': (init) => {
        posted.push({ body: JSON.parse(String(init?.body)), csrf: (init?.headers as Record<string, string>)['X-CSRF-Token'] });
        return json(202, { domain: domain({ current: ['ns1.old.net', 'ns2.old.net'], change: QUEUED }) });
      },
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} mfaEnabled />);

    const row = await rowOf();
    expect(within(row).getByText('ns1.old.net')).toBeInTheDocument();
    await user.click(within(row).getByRole('button', { name: 'Change name servers for example.com' }));

    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByLabelText('Name server 1')).toHaveValue('ns1.old.net');
    await user.clear(within(dialog).getByLabelText('Name server 1'));
    await user.type(within(dialog).getByLabelText('Name server 1'), 'A.dns.net');
    await user.clear(within(dialog).getByLabelText('Name server 2'));
    await user.type(within(dialog).getByLabelText('Name server 2'), 'b.dns.net');
    await user.type(within(dialog).getByLabelText(/^Password/), 'secret pass');
    await user.type(within(dialog).getByLabelText(/^Verification code/), '123456');
    await user.click(within(dialog).getByRole('button', { name: 'Change name servers' }));

    expect(posted).toEqual([{ body: { domain_id: COM, nameservers: ['a.dns.net', 'b.dns.net'], password: 'secret pass', code: '123456' }, csrf: 'csrf-1' }]);
    expect(await screen.findByText(/We are changing the name servers for example\.com/)).toBeInTheDocument();
    expect(within(row).getByText('Changing…')).toBeInTheDocument();
    expect(within(row).getByRole('button', { name: 'Change name servers for example.com' })).toBeDisabled();
  });

  it('checks the hosts in the browser before asking the server', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({ 'GET /api/v1/domains?page=1': () => json(200, { domains: [domain()] }) });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);

    const row = await rowOf();
    expect(within(row).getByText('Set at registration')).toBeInTheDocument();
    await user.click(within(row).getByRole('button', { name: 'Change name servers for example.com' }));
    const dialog = await screen.findByRole('dialog');
    await user.type(within(dialog).getByLabelText('Name server 1'), 'ns1.example.com');
    await user.type(within(dialog).getByLabelText('Name server 2'), 'ns2.host.net');
    await user.type(within(dialog).getByLabelText(/^Password/), 'pw');
    await user.click(within(dialog).getByRole('button', { name: 'Change name servers' }));

    expect(within(dialog).getByText(/ns1\.example\.com is inside example\.com/)).toBeInTheDocument();
    expect(fetchImpl.mock.calls.filter(([, init]) => (init as RequestInit | undefined)?.method === 'POST')).toEqual([]);
  });

  it('asks for a code when the server says one is needed, and shows a wrong password', async () => {
    const user = userEvent.setup();
    let reply = json(422, { code: 'validation_failed', errors: { code: 'required' } });
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain({ current: ['ns1.old.net', 'ns2.old.net'] })] }),
      'POST /api/v1/domains/nameservers': () => reply,
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);

    await user.click(within(await rowOf()).getByRole('button', { name: 'Change name servers for example.com' }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).queryByLabelText(/^Verification code/)).not.toBeInTheDocument();
    await user.clear(within(dialog).getByLabelText('Name server 1'));
    await user.type(within(dialog).getByLabelText('Name server 1'), 'ns1.new.net');
    await user.type(within(dialog).getByLabelText(/^Password/), 'pw');
    await user.click(within(dialog).getByRole('button', { name: 'Change name servers' }));

    expect(await within(dialog).findByLabelText(/^Verification code/)).toBeInTheDocument();
    reply = json(422, { code: 'validation_failed', errors: { password: 'incorrect' } });
    await user.type(within(dialog).getByLabelText(/^Password/), 'wrong');
    await user.type(within(dialog).getByLabelText(/^Verification code/), '123456');
    await user.click(within(dialog).getByRole('button', { name: 'Change name servers' }));
    expect(await within(dialog).findByText('That password is not right.')).toBeInTheDocument();
  });

  it('explains a pending change refused by the server', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain({ current: ['ns1.old.net', 'ns2.old.net'] })] }),
      'POST /api/v1/domains/nameservers': () => json(409, { code: 'nameservers_change_pending' }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);

    await user.click(within(await rowOf()).getByRole('button', { name: 'Change name servers for example.com' }));
    const dialog = await screen.findByRole('dialog');
    await user.clear(within(dialog).getByLabelText('Name server 1'));
    await user.type(within(dialog).getByLabelText('Name server 1'), 'ns1.new.net');
    await user.type(within(dialog).getByLabelText(/^Password/), 'pw');
    await user.click(within(dialog).getByRole('button', { name: 'Change name servers' }));
    expect(await within(dialog).findByText(/already waiting/)).toBeInTheDocument();
  });

  it('shows a refused change in words, and no button where a change is not offered', async () => {
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () =>
        json(200, {
          domains: [
            domain({ change: { ...QUEUED, state: 'failed', code: 'nameservers_refused' } }),
            domain({ changeable: false, unchangeable_reason: 'nameservers_unavailable' }, { id: 'f1000000000000000000000000000002', name: 'example.org' }),
          ],
        }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);

    const row = await rowOf();
    expect(within(row).getByText(/registry refused these name servers/)).toBeInTheDocument();
    expect(screen.queryByText(/nameservers_refused/)).not.toBeInTheDocument();
    const org = screen.getByText('example.org').closest('article') as HTMLElement;
    expect(within(org).getByText('Name server changes are not available for this domain yet')).toBeInTheDocument();
    expect(within(org).queryByRole('button', { name: /Change name servers/ })).not.toBeInTheDocument();
  });

  it('shows no change button to a role that cannot manage domains', async () => {
    const fetchImpl = server({ 'GET /api/v1/domains?page=1': () => json(200, { domains: [domain()] }) });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} canManage={false} />);
    expect(within(await rowOf()).queryByRole('button', { name: /Change name servers/ })).not.toBeInTheDocument();
  });
});
