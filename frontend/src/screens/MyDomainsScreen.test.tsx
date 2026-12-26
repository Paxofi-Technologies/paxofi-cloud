import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { MyDomainsScreen } from './MyDomainsScreen';

function json(status: number, body: unknown, headers: Record<string, string> = {}) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json', ...headers } });
}

function server(routes: Record<string, (init?: RequestInit) => Response>) {
  return vi.fn((path: string, init?: RequestInit) => {
    const key = `${init?.method ?? 'GET'} ${path}`;
    const route = routes[key];
    return Promise.resolve(route ? route(init) : json(404, { code: 'route_not_found' }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

const COM = 'f1000000000000000000000000000001';
const domain = (over: Record<string, unknown> = {}) => ({
  id: COM,
  name: 'example.com',
  expires_at: '2027-12-01T10:00:00+00:00',
  privacy: 'private',
  change: null,
  changeable: true,
  unchangeable_reason: null,
  ...over,
});

describe('MyDomainsScreen (THREAT-MODEL-PROVISIONING.md PV-113 to PV-122)', () => {
  it('makes a domain public only after the consent statement is ticked, sending the CSRF token', async () => {
    const user = userEvent.setup();
    const posted: unknown[] = [];
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain()], page: 1, more: false }),
      'POST /api/v1/domains/privacy': (init) => {
        posted.push({ body: JSON.parse(String(init?.body)), csrf: (init?.headers as Record<string, string>)['X-CSRF-Token'] });
        return json(202, { domain: domain({ change: { privacy: 'public', state: 'queued', code: null, requested_at: '2026-12-14T09:00:00+00:00' } }) });
      },
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);

    const row = (await screen.findByText('example.com')).closest('tr') as HTMLElement;
    expect(within(row).getByText('Private')).toBeInTheDocument();
    await user.click(within(row).getByRole('button', { name: 'Make public' }));

    const dialog = await screen.findByRole('dialog');
    const confirm = within(dialog).getByRole('button', { name: 'Make public' });
    expect(confirm).toBeDisabled();
    await user.click(within(dialog).getByLabelText(/published in the public WHOIS and RDAP directory for example\.com/));
    await user.click(confirm);

    expect(posted).toEqual([{ body: { domain_id: COM, privacy: 'public', consent: true }, csrf: 'csrf-1' }]);
    expect(await screen.findByText(/We are changing example\.com to public/)).toBeInTheDocument();
    expect(within(row).getByText('Changing to Public…')).toBeInTheDocument();
    expect(within(row).getByRole('button', { name: 'Make public' })).toBeDisabled();
  });

  it('says when the present privacy is not known, and offers to make it private', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({ 'GET /api/v1/domains?page=1': () => json(200, { domains: [domain({ privacy_known: false })], page: 1, more: false }) });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);
    const row = (await screen.findByText('example.com')).closest('tr') as HTMLElement;
    expect(within(row).getByText('Not known')).toBeInTheDocument();
    expect(within(row).queryByText('Private')).toBeNull();
    await user.click(within(row).getByRole('button', { name: 'Make private' }));
    expect(await screen.findByText('Make example.com private?')).toBeInTheDocument();
  });

  it('makes a public domain private without asking for consent', async () => {
    const user = userEvent.setup();
    const bodies: unknown[] = [];
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain({ privacy: 'public' })] }),
      'POST /api/v1/domains/privacy': (init) => {
        bodies.push(JSON.parse(String(init?.body)));
        return json(202, { domain: domain({ privacy: 'public', change: { privacy: 'private', state: 'queued', code: null, requested_at: '2026-12-14T09:00:00+00:00' } }) });
      },
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);

    await user.click(await screen.findByRole('button', { name: 'Make private' }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).queryByRole('checkbox')).not.toBeInTheDocument();
    await user.click(within(dialog).getByRole('button', { name: 'Make private' }));

    expect(bodies).toEqual([{ domain_id: COM, privacy: 'private', consent: false }]);
  });

  it('shows why a domain cannot change, a failed change, and no switch for them', async () => {
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () =>
        json(200, {
          domains: [
            domain({ id: 'f2000000000000000000000000000002', name: 'example.com.ng', changeable: false, unchangeable_reason: 'registry' }),
            domain({ id: 'f3000000000000000000000000000003', name: 'example.net', changeable: false, unchangeable_reason: 'registrar' }),
            domain({ privacy: 'public', change: { privacy: 'private', state: 'needs_staff', code: 'privacy_refused', requested_at: '2026-12-14T09:00:00+00:00' } }),
          ],
        }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);

    const ng = (await screen.findByText('example.com.ng')).closest('tr') as HTMLElement;
    expect(within(ng).getByText('Hidden by the .ng registry')).toBeInTheDocument();
    // R-29: the registry still publishes the organisation and country.
    expect(within(ng).getByText('Your organisation name and country stay public.')).toBeInTheDocument();
    // The row still offers DNS records; only the privacy switch is withheld.
    expect(within(ng).queryByRole('button', { name: /private|public/i })).not.toBeInTheDocument();
    const net = screen.getByText('example.net').closest('tr') as HTMLElement;
    expect(within(net).getByText('Not available for this domain yet')).toBeInTheDocument();
    expect(within(net).queryByText('Your organisation name and country stay public.')).toBeNull();
    const com = screen.getByText('example.com').closest('tr') as HTMLElement;
    expect(within(com).getByText('Public')).toBeInTheDocument();
    expect(within(com).getByText('We could not change this; our team has been told.')).toBeInTheDocument();
    expect(within(com).getByRole('button', { name: 'Make private' })).toBeEnabled();
    expect(screen.queryByText(/privacy_refused/)).not.toBeInTheDocument();
  });

  it('explains refusals and the daily limit without closing the dialog', async () => {
    const user = userEvent.setup();
    let reply = json(409, { code: 'privacy_change_pending' });
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain({ privacy: 'public' })] }),
      'POST /api/v1/domains/privacy': () => reply,
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);

    await user.click(await screen.findByRole('button', { name: 'Make private' }));
    const dialog = await screen.findByRole('dialog');
    await user.click(within(dialog).getByRole('button', { name: 'Make private' }));
    expect(await within(dialog).findByText('A change for this domain is already waiting. Please wait for it to finish.')).toBeInTheDocument();

    reply = json(429, { code: 'too_many_requests' }, { 'retry-after': '7200' });
    await user.click(within(dialog).getByRole('button', { name: 'Make private' }));
    expect(await within(dialog).findByText('You have changed this domain several times today. Try again in about 2 hours.')).toBeInTheDocument();
  });

  it('shows no privacy switch to a role that cannot manage domains (THREAT-MODEL-IDENTITY §6.33)', async () => {
    const fetchImpl = server({ 'GET /api/v1/domains?page=1': () => json(200, { domains: [domain({ privacy: 'public' })] }) });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canManage={false} />);

    expect(await screen.findByText('Public')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Make (private|public)/ })).not.toBeInTheDocument();
  });

  it('offers the search when there are no domains', async () => {
    const user = userEvent.setup();
    const onFind = vi.fn();
    render(<MyDomainsScreen csrfToken="c" fetchImpl={server({ 'GET /api/v1/domains?page=1': () => json(200, { domains: [] }) })} onFindDomains={onFind} />);
    await user.click(await screen.findByRole('button', { name: 'Find a domain' }));
    expect(onFind).toHaveBeenCalled();
  });

  it('says when the list cannot load', async () => {
    render(<MyDomainsScreen csrfToken="c" fetchImpl={server({ 'GET /api/v1/domains?page=1': () => json(500, {}) })} onFindDomains={() => {}} />);
    expect(await screen.findByText('We could not load your domains. Please refresh the page.')).toBeInTheDocument();
  });
});
