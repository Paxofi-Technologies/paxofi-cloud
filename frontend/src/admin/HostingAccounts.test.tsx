import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { expectLabelledCells } from '../test/stackedTable';
import { HostingAccountsPage } from './HostingAccounts';

const row = (over: Record<string, unknown> = {}) => ({
  id: 's'.repeat(32), order_id: 'o'.repeat(32), order_number: 'PXO-2026-000001', domain: 'shop-test.com', plan: 'Starter', state: 'active', server: 'Web 1', user_name: 'k3abcdef', simulated: true,
  created_at: '2026-12-26T12:00:00+00:00', paid_until: '2027-12-26T12:00:00+00:00', ...over,
});
const reply = (status: number, services: unknown[]) => Promise.resolve(new Response(JSON.stringify({ services, limit: 100 }), { status, headers: { 'content-type': 'application/json' } }));

describe('HostingAccountsPage (THREAT-MODEL-HOSTING.md HO-34)', () => {
  it('lists accounts and searches by domain', async () => {
    const fetchImpl = vi.fn((path: string) => reply(200, path.endsWith('domain=') ? [row(), row({ id: 't'.repeat(32), domain: 'two-test.com', state: 'creating', paid_until: null })] : []));
    render(<HostingAccountsPage fetchImpl={fetchImpl as unknown as typeof fetch} />);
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
    render(<HostingAccountsPage fetchImpl={vi.fn(() => reply(200, services)) as unknown as typeof fetch} />);
    expect(await screen.findByText(/Changing to Business: being applied\. Hosting changes are switched off/)).toBeInTheDocument();
    expect(screen.getByText(/not booked: refund it by hand/)).toBeInTheDocument();
  });

  it('shows an unpaid renewal and a refunded one (HO-44, HO-57)', async () => {
    const services = [row({ renewal_invoice: 'PXC-2027-000042' }), row({ id: 't'.repeat(32), renewal_refunded: 'before_start' }), row({ id: 'u'.repeat(32), renewal_refunded: 'after_start' })];
    render(<HostingAccountsPage fetchImpl={vi.fn(() => reply(200, services)) as unknown as typeof fetch} />);
    expect(await screen.findByText('Renewal invoice PXC-2027-000042 is not paid')).toBeInTheDocument();
    expect(screen.getByText(/taken back/)).toBeInTheDocument();
    expect(screen.getByText(/decide whether to keep it/)).toBeInTheDocument();
  });

  it('says when the list cannot be loaded', async () => {
    render(<HostingAccountsPage fetchImpl={vi.fn(() => reply(500, [])) as unknown as typeof fetch} />);
    expect(await screen.findByText(/could not be loaded/)).toBeInTheDocument();
  });
});
