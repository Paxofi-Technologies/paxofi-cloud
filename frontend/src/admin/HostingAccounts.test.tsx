import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { expectLabelledCells } from '../test/stackedTable';
import type { StaffSession } from './adminApi';
import { HostingAccountsPage } from './HostingAccounts';

const row = (over: Record<string, unknown> = {}) => ({
  id: 's'.repeat(32), order_id: 'o'.repeat(32), order_number: 'PXO-2026-000001', domain: 'shop-test.com', plan: 'Starter', state: 'active', server: 'Web 1', user_name: 'k3abcdef', simulated: true,
  created_at: '2026-12-26T12:00:00+00:00', paid_until: '2027-12-26T12:00:00+00:00', ...over,
});
const session = (permissions: string[] = ['customer.view']) => ({ csrfToken: 'csrf-1', permissions }) as unknown as StaffSession;
const reply = (status: number, services: unknown[]) => Promise.resolve(new Response(JSON.stringify({ services, limit: 100 }), { status, headers: { 'content-type': 'application/json' } }));

describe('HostingAccountsPage (THREAT-MODEL-HOSTING.md HO-34)', () => {
  it('lists accounts and searches by domain', async () => {
    const fetchImpl = vi.fn((path: string) => reply(200, path.endsWith('domain=') ? [row(), row({ id: 't'.repeat(32), domain: 'two-test.com', state: 'creating', paid_until: null })] : []));
    render(<HostingAccountsPage session={session()} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    const table = await screen.findByRole('table');
    expectLabelledCells(table);
    expect(table).toHaveTextContent('k3abcdef');
    expect(table).toHaveTextContent('Being set up');
    expect(screen.queryByRole('button', { name: /cPanel/ })).toBeNull();

    await userEvent.type(screen.getByLabelText('Domain starts with'), 'Nothing');
    await userEvent.click(screen.getByRole('button', { name: 'Search' }));
    expect(await screen.findByText(/No hosting account for a domain that starts with nothing/)).toBeInTheDocument();
    expect(fetchImpl).toHaveBeenLastCalledWith('/admin-api/v1/hosting-services?domain=nothing', expect.anything());
  });

  it('shows a change of plan that waits, and a credit that could not be booked (HO-43)', async () => {
    const services = [row({ change: { plan: 'Business', state: 'applying', code: 'hosting_writes_off' }, credit_stuck: true })];
    render(<HostingAccountsPage session={session()} fetchImpl={vi.fn(() => reply(200, services)) as unknown as typeof fetch} />);
    expect(await screen.findByText(/Changing to Business: being applied\. Hosting changes are switched off/)).toBeInTheDocument();
    expect(screen.getByText(/not booked: refund it by hand/)).toBeInTheDocument();
  });

  it('shows an unpaid renewal and a refunded one (HO-44, HO-57)', async () => {
    const services = [row({ renewal_invoice: 'PXC-2027-000042' }), row({ id: 't'.repeat(32), renewal_refunded: 'before_start' }), row({ id: 'u'.repeat(32), renewal_refunded: 'after_start' })];
    render(<HostingAccountsPage session={session()} fetchImpl={vi.fn(() => reply(200, services)) as unknown as typeof fetch} />);
    expect(await screen.findByText('Renewal invoice PXC-2027-000042 is not paid')).toBeInTheDocument();
    expect(screen.getByText(/taken back/)).toBeInTheDocument();
    expect(screen.getByText(/decide whether to keep it/)).toBeInTheDocument();
  });

  it('shows why hosting is off, what the server waits for and what was not renewed (HO-53, HO-56, HO-64)', async () => {
    const services = [
      row({ state: 'suspended', stop_reasons: ['abuse', 'billing'] }),
      row({ id: 't'.repeat(32), stop_reasons: ['billing'], server_waits: true, server_code: 'hosting_writes_off', late_and_running: true }),
      row({ id: 'u'.repeat(32), state: 'suspended', server_waits: true, renews: false }),
    ];
    render(<HostingAccountsPage session={session()} fetchImpl={vi.fn(() => reply(200, services)) as unknown as typeof fetch} />);
    expect(await screen.findByText('Reason: abuse, not paid or not renewed')).toBeInTheDocument();
    expect(screen.getByText('Waiting to be suspended on the server: Hosting changes are switched off on Operating switches')).toBeInTheDocument();
    expect(screen.getByText('Waiting to be brought back on the server')).toBeInTheDocument();
    expect(screen.getByText('Period over, still running')).toBeInTheDocument();
    expect(screen.getByText('The customer turned renewal off')).toBeInTheDocument();
  });

  it('lets billing staff release a held list with a fresh code, and nobody else (HO-51)', async () => {
    const hold = { day: '2027-12-04', wanted: 11, running: 20, services: [{ domain: 'late-test.com', paid_until: '2027-12-01T12:00:00+00:00' }] };
    let released = false;
    const fetchImpl = vi.fn((_path: string, init?: RequestInit) => {
      if (init?.method === 'POST') released = true;
      return Promise.resolve(new Response(JSON.stringify({ services: [], limit: 100, hold: released ? null : hold }), { status: 200, headers: { 'content-type': 'application/json' } }));
    });
    const { unmount } = render(<HostingAccountsPage session={session()} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    expect(await screen.findByText(/11 of 20 running services were due/)).toBeInTheDocument();
    expect(screen.getByText(/late-test\.com, paid until/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Release the list' })).toBeNull();
    unmount();

    render(<HostingAccountsPage session={session(['customer.view', 'service.suspend.billing'])} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    await userEvent.click(await screen.findByRole('button', { name: 'Release the list' }));
    const dialog = within(screen.getByRole('dialog'));
    await userEvent.type(dialog.getByRole('textbox'), '123456');
    await userEvent.click(dialog.getByRole('button', { name: 'Release the list' }));
    await waitFor(() => expect(screen.queryByText(/11 of 20 running services/)).toBeNull());
    const post = fetchImpl.mock.calls.find(([, init]) => init?.method === 'POST');
    expect(post?.[0]).toBe('/admin-api/v1/hosting-suspensions/release');
    expect(JSON.parse(String(post?.[1]?.body))).toEqual({ day: '2027-12-04', code: '123456' });
  });

  it('says when the list cannot be loaded', async () => {
    render(<HostingAccountsPage session={session()} fetchImpl={vi.fn(() => reply(500, [])) as unknown as typeof fetch} />);
    expect(await screen.findByText(/could not be loaded/)).toBeInTheDocument();
  });
});
