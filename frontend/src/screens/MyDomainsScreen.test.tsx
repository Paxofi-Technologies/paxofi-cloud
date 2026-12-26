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

    const row = (await screen.findByText('example.com')).closest('article') as HTMLElement;
    const privacy = within(row).getByRole('switch', { name: 'WHOIS privacy for example.com' });
    expect(privacy).toBeChecked();
    await user.click(privacy);
    // It moves only once the change is done.
    expect(privacy).toBeChecked();

    const dialog = await screen.findByRole('dialog');
    const confirm = within(dialog).getByRole('button', { name: 'Make public' });
    expect(confirm).toBeDisabled();
    await user.click(within(dialog).getByLabelText(/published in the public WHOIS and RDAP directory for example\.com/));
    await user.click(confirm);

    expect(posted).toEqual([{ body: { domain_id: COM, privacy: 'public', consent: true }, csrf: 'csrf-1' }]);
    expect(await screen.findByText(/We are changing example\.com to public/)).toBeInTheDocument();
    expect(within(row).getByText('Changing to Public…')).toBeInTheDocument();
    expect(privacy).toBeDisabled();
  });

  it('lists many domains as short lines, reads every page, and finds one by name or by what it needs', async () => {
    const user = userEvent.setup();
    const many = Array.from({ length: 5 }, (_, i) => domain({ id: `f200000000000000000000000000001${i}`, name: `shop${i}.com` }));
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: many, page: 1, more: true }),
      'GET /api/v1/domains?page=2': () => json(200, { domains: [domain({ name: 'late.ng', suspended: 'phishing' })], page: 2, more: false }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);

    expect(await screen.findAllByRole('article')).toHaveLength(6);
    expect(screen.getByText('6 of 6 domains')).toBeInTheDocument();
    expect(screen.queryByRole('switch')).toBeNull();

    await user.click(screen.getByRole('button', { name: 'Manage shop1.com' }));
    expect(screen.getByRole('switch', { name: 'WHOIS privacy for shop1.com' })).toBeChecked();
    // One is open at a time.
    await user.click(screen.getByRole('button', { name: 'Manage shop2.com' }));
    expect(screen.queryByRole('switch', { name: 'WHOIS privacy for shop1.com' })).toBeNull();

    await user.type(screen.getByLabelText('Search your domains'), 'SHOP3');
    expect(screen.getAllByRole('article')).toHaveLength(1);
    await user.clear(screen.getByLabelText('Search your domains'));
    await user.selectOptions(screen.getByLabelText('Show'), 'Needs attention');
    expect(screen.getAllByRole('article')).toHaveLength(1);
    // What is wrong shows without opening it.
    expect(screen.getByRole('article')).toHaveTextContent('Suspended: contact support');
  });

  it('says when the present privacy is not known, and offers to make it private', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({ 'GET /api/v1/domains?page=1': () => json(200, { domains: [domain({ privacy_known: false })], page: 1, more: false }) });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);
    const row = (await screen.findByText('example.com')).closest('article') as HTMLElement;
    expect(within(row).getByText(/We do not know how it is set now/)).toBeInTheDocument();
    const privacy = within(row).getByRole('switch', { name: 'WHOIS privacy for example.com' });
    expect(privacy).not.toBeChecked();
    await user.click(privacy);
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

    await user.click(await screen.findByRole('switch', { name: 'WHOIS privacy for example.com' }));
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

    const ng = (await screen.findByText('example.com.ng')).closest('article') as HTMLElement;
    expect(within(ng).getByText(/Hidden by the \.ng registry/)).toBeInTheDocument();
    // R-29: the registry still publishes the organisation and country.
    expect(within(ng).getByText(/Your organisation name and country stay public\./)).toBeInTheDocument();
    // The row still offers DNS records; only the privacy switch is withheld.
    expect(within(ng).getByText('Private')).toBeInTheDocument();
    expect(within(ng).queryByRole('switch')).not.toBeInTheDocument();
    const net = screen.getByText('example.net').closest('article') as HTMLElement;
    expect(within(net).getByText('Not available for this domain yet')).toBeInTheDocument();
    expect(within(net).queryByText(/Your organisation name/)).toBeNull();
    const com = screen.getByText('example.com').closest('article') as HTMLElement;
    expect(within(com).getByRole('switch', { name: 'WHOIS privacy for example.com' })).not.toBeChecked();
    expect(within(com).getByText('We could not change this; our team has been told.')).toBeInTheDocument();
    expect(within(com).getByRole('switch', { name: 'WHOIS privacy for example.com' })).toBeEnabled();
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

    await user.click(await screen.findByRole('switch', { name: 'WHOIS privacy for example.com' }));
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
    expect(screen.queryByRole('switch')).not.toBeInTheDocument();
  });

  it('shows the transfer lock as it is and opens the transfer page to change it (PV-273, PV-276)', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () =>
        json(200, {
          domains: [
            domain({ transfer_lock: { state: 'locked', pending: null } }),
            domain({ id: 'f2000000000000000000000000000002', name: 'moving.com', transfer_lock: { state: 'locked', pending: 'unlock' } }),
            domain({ id: 'f3000000000000000000000000000003', name: 'older.com' }),
          ],
        }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);

    const lock = await screen.findByRole('switch', { name: 'Transfer lock for example.com' });
    expect(lock).toBeChecked();
    expect(screen.getByRole('switch', { name: 'Transfer lock for moving.com' })).toBeDisabled();
    expect(screen.getByText('Unlocking…')).toBeInTheDocument();
    // Not known to us, so no state is claimed.
    expect(screen.queryByRole('switch', { name: 'Transfer lock for older.com' })).toBeNull();
    await user.click(lock);
    expect(await screen.findByRole('dialog', { name: /Transfer example\.com to another registrar/ })).toBeInTheDocument();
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
