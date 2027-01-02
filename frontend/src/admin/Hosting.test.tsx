import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { expectLabelledCells } from '../test/stackedTable';
import type { StaffSession } from './adminApi';
import { belowCost, HostingPlansPage } from './HostingPlans';
import { HostingServersPage } from './HostingServers';
import { STARTER_PLANS, starterPlansToAdd } from './starterPlans';

const session = { csrfToken: 'c'.repeat(43) } as StaffSession;

function api(routes: Record<string, { status: number; body: unknown }>) {
  return vi.fn((path: string, init?: RequestInit) => {
    const reply = routes[`${init?.method ?? 'GET'} ${path}`];
    if (!reply) return Promise.reject(new Error(`unexpected ${path}`));
    return Promise.resolve(new Response(JSON.stringify(reply.body), { status: reply.status, headers: { 'content-type': 'application/json' } }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

const sent = (fetchImpl: ReturnType<typeof vi.fn>, path: string): unknown => {
  const call = fetchImpl.mock.calls.find((c) => c[0] === path && (c[1] as RequestInit | undefined)?.method === 'POST');
  return call ? JSON.parse(String((call[1] as RequestInit).body)) : undefined;
};

const plan = (over: Record<string, unknown> = {}) => ({
  id: 'p'.repeat(32),
  version: '2026-12-26 12:00:00.000001',
  slug: 'starter',
  name: 'Starter',
  description: 'For one website',
  state: 'draft',
  next_states: ['active'],
  package: 'paxofi_starter',
  cycles: [{ cycle: 'annual', months: 12, ngn_first_minor: 2_000_000, ngn_renewal_minor: 2_500_000, usd_first_minor: 2000, usd_renewal_minor: 2500, cost_minor: 2100, cost_currency: 'USD' }],
  missing: [],
  ...over,
});
const plans = (list: unknown[], canManage = true) => ({ status: 200, body: { can_manage: canManage, open_servers: 1, packages: ['paxofi_starter'], plans: list } });

const server = (over: Record<string, unknown> = {}) => ({
  id: 's'.repeat(32),
  name: 'Web 1',
  host_name: 'web1.hosting.test',
  state: 'draining',
  max_accounts: 200,
  max_disk_percent: 80,
  disk_gb: 140,
  accounts: 3,
  disk_percent: 12,
  packages: ['paxofi_starter'],
  read_at: '2026-12-26T12:00:00+00:00',
  reading_fresh: true,
  last_code: null,
  has_room: false,
  ...over,
});
const servers = (list: unknown[], over: Record<string, unknown> = {}) => ({ status: 200, body: { simulated: true, host_suffix: 'hosting.test', servers: list, ...over } });

describe('HostingPlansPage', () => {
  it('shows prices, the cost warning and when customers see a plan', async () => {
    render(<HostingPlansPage session={session} fetchImpl={api({ 'GET /admin-api/v1/hosting-plans': plans([plan({ missing: ['no_open_server'] })]) })} />);

    const row = within(await screen.findByRole('table', { name: 'Prices of Starter' })).getByRole('row', { name: /1 year/ });
    expect(row).toHaveTextContent('20,000');
    expect(row).toHaveTextContent('25,000');
    expect(row).toHaveTextContent('Priced below cost');
    expectLabelledCells(screen.getByRole('table', { name: 'Prices of Starter' }));
    expect(screen.getByText(/Customers see a plan when it is Active/)).toBeInTheDocument();
    expect(screen.getByText(/No server is open/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Make active: Starter' })).toBeDisabled();
  });

  it('adds a plan, reading naira typed with commas', async () => {
    const fetchImpl = api({ 'GET /admin-api/v1/hosting-plans': plans([]), 'POST /admin-api/v1/hosting-plans': { status: 200, body: { status: 'saved' } } });
    render(<HostingPlansPage session={session} fetchImpl={fetchImpl} />);
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: 'Add a plan' }));
    const form = await screen.findByRole('form', { name: 'Hosting plan' });
    await user.type(within(form).getByLabelText('Plan name'), 'Starter');
    await user.type(within(form).getByLabelText('Server package'), 'paxofi_starter');
    await user.selectOptions(within(form).getByLabelText('Label'), 'RECOMMENDED');
    const year = within(form).getByRole('group', { name: '1 year' });
    await user.type(within(year).getByLabelText('First term (₦)'), '20,000');
    await user.type(within(year).getByLabelText('Renewal (₦)'), '25000');
    await user.type(within(year).getByLabelText('First term ($)'), '20');
    await user.type(within(year).getByLabelText('Renewal ($)'), '25.50');
    await user.type(within(form).getByLabelText('Authenticator code'), '123456');

    await user.click(within(form).getByRole('button', { name: 'Save plan' }));
    expect(await within(form).findByText(/1 year: enter all four prices and our cost/)).toBeInTheDocument();
    expect(sent(fetchImpl, '/admin-api/v1/hosting-plans')).toBeUndefined();

    await user.type(within(year).getByLabelText('Our cost'), '9');
    await user.click(within(form).getByRole('button', { name: 'Save plan' }));
    await waitFor(() =>
      expect(sent(fetchImpl, '/admin-api/v1/hosting-plans')).toEqual({
        id: null,
        version: null,
        name: 'Starter',
        description: '',
        label: 'recommended',
        package: 'paxofi_starter',
        cycles: [{ cycle: 'annual', ngn_first_minor: 2_000_000, ngn_renewal_minor: 2_500_000, usd_first_minor: 2000, usd_renewal_minor: 2550, cost_minor: 900, cost_currency: 'USD' }],
        code: '123456',
      }),
    );
  });

  it('fills in an approved plan, leaving our cost to be typed', async () => {
    const fetchImpl = api({ 'GET /admin-api/v1/hosting-plans': plans([]), 'POST /admin-api/v1/hosting-plans': { status: 200, body: { status: 'saved' } } });
    render(<HostingPlansPage session={session} fetchImpl={fetchImpl} />);
    const user = userEvent.setup();
    const list = await screen.findByRole('list', { name: 'Approved plans to add' });
    expect(within(list).getAllByRole('listitem')).toHaveLength(4);
    await user.click(within(list).getByRole('button', { name: 'Add Cloud Grow' }));
    const form = await screen.findByRole('form', { name: 'Hosting plan' });
    expect(within(form).getByLabelText('Plan name')).toHaveValue('Cloud Grow');
    expect(within(form).getByLabelText('Server package')).toHaveValue('cloud_grow');
    const month = within(form).getByRole('group', { name: 'Monthly' });
    const year = within(form).getByRole('group', { name: '1 year' });
    expect(within(month).getByLabelText('First term (₦)')).toHaveValue('4500');
    expect(within(year).getByLabelText('Renewal ($)')).toHaveValue('50');
    expect(within(month).getByLabelText('Our cost')).toHaveValue('');
    await user.type(within(form).getByLabelText('Authenticator code'), '123456');

    await user.click(within(form).getByRole('button', { name: 'Save plan' }));
    expect(await within(form).findByText(/Monthly: enter all four prices and our cost/)).toBeInTheDocument();
    expect(sent(fetchImpl, '/admin-api/v1/hosting-plans')).toBeUndefined();

    await user.type(within(month).getByLabelText('Our cost'), '3');
    await user.type(within(year).getByLabelText('Our cost'), '36');
    await user.click(within(form).getByRole('button', { name: 'Save plan' }));
    await waitFor(() =>
      expect(sent(fetchImpl, '/admin-api/v1/hosting-plans')).toEqual({
        id: null,
        version: null,
        name: 'Cloud Grow',
        description: '3 websites, 15 GB SSD, 30 mailboxes and 10 databases, with free SSL and daily backups.',
        label: 'none',
        package: 'cloud_grow',
        cycles: [
          { cycle: 'monthly', ngn_first_minor: 450_000, ngn_renewal_minor: 450_000, usd_first_minor: 500, usd_renewal_minor: 500, cost_minor: 300, cost_currency: 'USD' },
          { cycle: 'annual', ngn_first_minor: 4_500_000, ngn_renewal_minor: 4_500_000, usd_first_minor: 5000, usd_renewal_minor: 5000, cost_minor: 3600, cost_currency: 'USD' },
        ],
        code: '123456',
      }),
    );
  });

  it('lists only the approved plans not added yet, and none to staff who may only look', async () => {
    expect(starterPlansToAdd([]).map((s) => s.packageName)).toEqual(['cloud_start', 'cloud_grow', 'cloud_business', 'cloud_max']);
    expect(starterPlansToAdd([{ name: 'Something else', packageName: 'cloud_start' }, { name: 'cloud max', packageName: 'other' }]).map((s) => s.name)).toEqual(['Cloud Grow', 'Cloud Business']);
    expect(STARTER_PLANS.every((s) => s.monthly.ngn * 10 === s.annual.ngn && s.monthly.usd * 10 === s.annual.usd)).toBe(true);

    render(<HostingPlansPage session={session} fetchImpl={api({ 'GET /admin-api/v1/hosting-plans': plans([], false) })} />);
    expect(await screen.findByText('No hosting plan has been added.')).toBeInTheDocument();
    expect(screen.queryByRole('list', { name: 'Approved plans to add' })).not.toBeInTheDocument();
  });

  it('explains a refused change and keeps the window open', async () => {
    const fetchImpl = api({
      'GET /admin-api/v1/hosting-plans': plans([plan()]),
      'POST /admin-api/v1/hosting-plans/state': { status: 409, body: { code: 'package_missing' } },
    });
    render(<HostingPlansPage session={session} fetchImpl={fetchImpl} />);
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: 'Make active: Starter' }));
    const form = await screen.findByRole('form', { name: 'Make active' });
    await user.type(within(form).getByLabelText('Authenticator code'), '123456');
    await user.click(within(form).getByRole('button', { name: 'Make active' }));

    expect(await within(form).findByText(/does not have the package used by this plan/)).toBeInTheDocument();
    expect(sent(fetchImpl, '/admin-api/v1/hosting-plans/state')).toEqual({ id: 'p'.repeat(32), version: '2026-12-26 12:00:00.000001', state: 'active', code: '123456' });
  });

  it('shows the label a plan has and starts the form with it (HO-98)', async () => {
    render(<HostingPlansPage session={session} fetchImpl={api({ 'GET /admin-api/v1/hosting-plans': plans([plan({ label: 'best_value' })]) })} />);
    expect(await screen.findByText('BEST VALUE')).toBeInTheDocument();
    await userEvent.setup().click(screen.getByRole('button', { name: 'Edit Starter' }));
    expect(await screen.findByLabelText('Label')).toHaveValue('best_value');
  });

  it('changes the order of the plans, leaving out retired ones (HO-97)', async () => {
    const ids = { a: 'a'.repeat(32), b: 'b'.repeat(32), c: 'c'.repeat(32) };
    const list = [plan({ id: ids.a, name: 'Business', state: 'active' }), plan({ id: 'd'.repeat(32), name: 'Old', state: 'retired' }), plan({ id: ids.b, name: 'Grow' }), plan({ id: ids.c, name: 'Start' })];
    const fetchImpl = api({ 'GET /admin-api/v1/hosting-plans': plans(list), 'POST /admin-api/v1/hosting-plans/order': { status: 200, body: { status: 'saved' } } });
    render(<HostingPlansPage session={session} fetchImpl={fetchImpl} />);
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: 'Change order' }));
    const form = within(await screen.findByRole('form', { name: 'Save order' }));
    expect(form.queryByText('Old')).not.toBeInTheDocument();
    expect(form.getByRole('button', { name: 'Move Business up' })).toBeDisabled();
    expect(form.getByRole('button', { name: 'Move Start down' })).toBeDisabled();

    await user.type(form.getByLabelText(/code/i), '123456');
    await user.click(form.getByRole('button', { name: 'Save order' }));
    expect(form.getByText('Move a plan first.')).toBeInTheDocument();

    await user.click(form.getByRole('button', { name: 'Move Start up' }));
    await user.click(form.getByRole('button', { name: 'Move Start up' }));
    expect(form.getByRole('status')).toHaveTextContent('Start is now number 1 of 3.');
    await user.click(form.getByRole('button', { name: 'Save order' }));

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(sent(fetchImpl, '/admin-api/v1/hosting-plans/order')).toEqual({ from: [ids.a, ids.b, ids.c], to: [ids.c, ids.a, ids.b], code: '123456' });
  });

  it('offers no changes to staff who may only look', async () => {
    render(<HostingPlansPage session={session} fetchImpl={api({ 'GET /admin-api/v1/hosting-plans': plans([plan()], false) })} />);
    await screen.findByRole('table', { name: 'Prices of Starter' });
    expect(screen.queryAllByRole('button')).toEqual([]);
  });

  it('compares cost and price only in the same currency', () => {
    const cycle = { cycle: 'annual', ngnFirst: 100, ngnRenewal: 100, usdFirst: 2000, usdRenewal: 2000, cost: 1500, costCurrency: 'USD' as const };
    expect(belowCost(cycle)).toBe(false);
    expect(belowCost({ ...cycle, usdRenewal: 1499 })).toBe(true);
    expect(belowCost({ ...cycle, costCurrency: 'NGN' })).toBe(true);
  });
});

describe('HostingServersPage', () => {
  it('shows the last check and says the servers are simulated', async () => {
    render(<HostingServersPage session={session} fetchImpl={api({ 'GET /admin-api/v1/hosting-servers': servers([server({ reading_fresh: false, last_code: 'unreachable' })]) })} />);
    expect(await screen.findByText('3 of 200')).toBeInTheDocument();
    expect(screen.getByText(/Servers here are simulated/)).toBeInTheDocument();
    expect(screen.getByText('The server did not answer the last check.')).toBeInTheDocument();
    expect(screen.getByText('Too old')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Open: Web 1' })).toBeDisabled();
  });

  it('adds a server only under our address ending', async () => {
    const fetchImpl = api({ 'GET /admin-api/v1/hosting-servers': servers([]), 'POST /admin-api/v1/hosting-servers': { status: 200, body: { status: 'saved' } } });
    render(<HostingServersPage session={session} fetchImpl={fetchImpl} />);
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: 'Add a server' }));
    const form = await screen.findByRole('form', { name: 'Hosting server' });
    await user.type(within(form).getByLabelText('Name'), 'Web 1');
    await user.type(within(form).getByLabelText('Server address'), 'web1.other.test');
    await user.type(within(form).getByLabelText('Authenticator code'), '123456');
    await user.click(within(form).getByRole('button', { name: 'Save server' }));
    expect(await within(form).findByText('The server address must end in .hosting.test')).toBeInTheDocument();

    await user.clear(within(form).getByLabelText('Server address'));
    await user.type(within(form).getByLabelText('Server address'), 'Web1.hosting.test');
    await user.click(within(form).getByRole('button', { name: 'Save server' }));
    expect(await within(form).findByText('Enter the disk space for accounts, from 10 to 60000 GB.')).toBeInTheDocument();

    await user.type(within(form).getByLabelText(/Disk space for accounts/), '140');
    await user.click(within(form).getByRole('button', { name: 'Save server' }));
    await waitFor(() =>
      expect(sent(fetchImpl, '/admin-api/v1/hosting-servers')).toEqual({ id: null, name: 'Web 1', host_name: 'web1.hosting.test', max_accounts: 200, max_disk_percent: 80, disk_gb: 140, code: '123456' }),
    );
  });

  it('cannot add a server where no address ending is set', async () => {
    render(<HostingServersPage session={session} fetchImpl={api({ 'GET /admin-api/v1/hosting-servers': servers([], { simulated: false, host_suffix: '' }) })} />);
    expect(await screen.findByRole('button', { name: 'Add a server' })).toBeDisabled();
    expect(screen.getByText(/No server address ending is set/)).toBeInTheDocument();
  });

  it('shows on real servers whether there is a token and when it runs out (HO-78)', async () => {
    const soon = new Date(Date.now() + 10 * 86_400_000).toISOString().slice(0, 10);
    const list = [
      server({ name: 'Web 1', token_expires_on: '2099-06-30' }),
      server({ id: 'b'.repeat(32), name: 'Web 2', token_expires_on: soon }),
      server({ id: 'c'.repeat(32), name: 'Web 3', token_expires_on: null, last_code: 'no_token' }),
    ];
    render(<HostingServersPage session={session} fetchImpl={api({ 'GET /admin-api/v1/hosting-servers': servers(list, { simulated: false, host_suffix: 'example.com' }) })} />);
    expect(await screen.findByText(/Runs out on 30 June 2099/)).toBeInTheDocument();
    expect(screen.getAllByText('Replace it')).toHaveLength(1);
    expect(screen.getByText('Not entered yet')).toBeInTheDocument();
    expect(screen.getByText(/This server has no API token yet/)).toBeInTheDocument();
  });
});
