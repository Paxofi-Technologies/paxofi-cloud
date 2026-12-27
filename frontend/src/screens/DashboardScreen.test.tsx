import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { DashboardScreen } from './DashboardScreen';
import { expectLabelledCells } from '../test/stackedTable';

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

const order = (n: number, status: string, total: number, domains: string[]) => ({
  id: String(n).padStart(32, 'a'),
  number: `ORD-2026-00${n}`,
  status,
  currency: 'NGN',
  subtotal: total,
  tax: 0,
  total,
  tax_name: 'VAT',
  tax_rate_bp: 750,
  placed_at: '2026-12-0' + String(n) + 'T10:00:00Z',
  invoice_number: `INV-2026-00${n}`,
  invoice_status: status === 'pending_payment' ? 'unpaid' : 'paid',
  lines: domains.map((domain) => ({ domain, years: 1, price: total, tax: 0, total, renewal_price: total })),
});

function setup(body: unknown, status = 200) {
  const fetchImpl = vi.fn(() => Promise.resolve(json(status, body))) as unknown as typeof fetch;
  const onBilling = vi.fn();
  const onFindDomain = vi.fn();
  render(<DashboardScreen fullName="Ada Obi" onFindDomain={onFindDomain} onBilling={onBilling} fetchImpl={fetchImpl} />);
  return { fetchImpl, onBilling, onFindDomain };
}

describe('DashboardScreen', () => {
  it('shows figures from the account orders only, never sample data (CD-29)', async () => {
    const { fetchImpl, onBilling } = setup({
      orders: [order(3, 'pending_payment', 1_500_000, ['new.ng']), order(2, 'fulfilled', 700_000, ['a.com.ng', 'b.com.ng']), order(1, 'pending_payment', 2_000_000, ['old.com'])],
      has_more: false,
    });

    const stats = await screen.findByRole('list', { name: 'Account summary' });
    expect(within(stats).getByText('Awaiting payment').nextSibling).toHaveTextContent('2');
    // Domains and hosting were not read here, so nothing is said about them.
    expect(within(stats).getAllByRole('listitem')).toHaveLength(1);
    expect(fetchImpl).toHaveBeenCalledWith('/api/v1/orders?page=1', expect.anything());
    expect(screen.queryByText(/okafordesigns/)).not.toBeInTheDocument();
    expect(screen.queryByText('Account credit')).not.toBeInTheDocument();

    // The oldest unpaid invoice is the next one to pay.
    expect(screen.getByText(/Invoice INV-2026-001/)).toBeInTheDocument();
    expect(screen.getAllByText('₦20,000.00').some((el) => el.classList.contains('pc-amount'))).toBe(true);
    expect(screen.getByText('You have 2 unpaid invoices.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Pay now' }));
    expect(onBilling).toHaveBeenCalled();
  });

  it('shows the credit balance to those who may see Billing, and only then', async () => {
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(path.startsWith('/api/v1/orders') ? json(200, { orders: [], has_more: false }) : json(200, { details: null, currency: 'NGN', currency_locked: true, tax: null, credit: 1_250_000, credit_on_hold: true, countries: [] })),
    ) as unknown as typeof fetch;
    const { unmount } = render(<DashboardScreen fullName="Ada Obi" onBilling={() => {}} fetchImpl={fetchImpl} />);
    expect(await screen.findByRole('region', { name: 'Account credit' })).toHaveTextContent('₦12,500.00 On hold');
    unmount();

    const viewer = vi.fn(() => Promise.resolve(json(200, { orders: [], has_more: false }))) as unknown as typeof fetch;
    render(<DashboardScreen fullName="Ada Obi" fetchImpl={viewer} />);
    await screen.findByText('Nothing to pay right now.');
    expect(viewer).not.toHaveBeenCalledWith('/api/v1/account/billing', expect.anything());
    expect(screen.queryByRole('region', { name: 'Account credit' })).toBeNull();
  });

  it('lists the account\'s services and what needs the customer, the most urgent first (CD-32)', async () => {
    const soon = new Date(Date.now() + 10 * 86_400_000).toISOString();
    const far = new Date(Date.now() + 300 * 86_400_000).toISOString();
    const own = (id: number, name: string, expires: string, more = {}) => ({ id: String(id).repeat(32), name, expires_at: expires, privacy: 'private', change: null, changeable: true, unchangeable_reason: null, ...more });
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(
        path.startsWith('/api/v1/domains')
          ? json(200, { domains: [own(1, 'later.com', far), own(2, 'soon.com', soon), own(3, 'held.com', far, { suspended: 'phishing' })], more: false })
          : path.startsWith('/api/v1/hosting')
            ? json(200, { services: [{ id: '4'.repeat(32), domain: 'late.ng', plan: 'Cloud Grow', cycle: 'annual', state: 'suspended', stopped_for: 'unpaid', paid_until: '2026-12-01T10:00:00Z' }] })
            : json(200, { orders: [], has_more: false }),
      ),
    ) as unknown as typeof fetch;
    const onMyDomains = vi.fn();
    render(<DashboardScreen fullName="Ada Obi" onBilling={() => {}} onMyDomains={onMyDomains} onMyHosting={() => {}} mfaEnabled={false} fetchImpl={fetchImpl} />);

    const titles = (list: ReturnType<typeof within>) => list.getAllByRole('listitem').map((li: HTMLElement) => li.querySelector('strong')?.textContent);
    const todo = within(await screen.findByRole('region', { name: 'Needs your attention' }));
    const all = await todo.findByRole('button', { name: 'View all (4)' });
    expect(titles(todo)).toEqual(['Hosting for late.ng is suspended', 'held.com is suspended']);
    await userEvent.click(all);
    const dialog = within(await screen.findByRole('dialog', { name: 'Needs your attention' }));
    expect(titles(dialog)).toEqual(['Hosting for late.ng is suspended', 'held.com is suspended', 'Protect your account', 'soon.com expires soon']);
    await userEvent.click(dialog.getByRole('button', { name: 'See details: soon.com expires soon' }));
    expect(onMyDomains).toHaveBeenCalledTimes(1);
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    const services = within(await screen.findByRole('list', { name: 'Your services' }));
    expect(services.getAllByRole('listitem').map((li) => li.querySelector('strong')?.textContent)).toEqual(['late.ng', 'soon.com', 'later.com', 'held.com']);
    const stats = within(screen.getByRole('list', { name: 'Account summary' }));
    expect(stats.getByText('Domains').nextSibling).toHaveTextContent('3');
    expect(stats.getByText('Hosting').nextSibling).toHaveTextContent('1');
    expect(stats.getByText('Due in 30 days').nextSibling).toHaveTextContent('2');
    await userEvent.click(services.getByRole('button', { name: 'Manage soon.com (Domain)' }));
    expect(onMyDomains).toHaveBeenCalledTimes(2);
  });

  it('says that ended hosting can still come back, for as long as its files are kept (HOSTING HO-82, HO-85)', async () => {
    const days = (n: number) => new Date(Date.now() + n * 86_400_000).toISOString();
    const ended = (domain: string, closure: Record<string, unknown> | null) => ({ id: domain.padEnd(32, 'x'), domain, plan: 'Cloud Grow', cycle: 'annual', state: 'terminated', paid_until: '2026-12-01T10:00:00Z', closure });
    const kept = { kept_until: days(6), pay_until: null, comeback: null, can_ask: true };
    const services = [ended('kept.ng', kept), ended('asked.ng', { ...kept, comeback: 'invoiced', pay_until: days(2), can_ask: false }), ended('paid.ng', { ...kept, comeback: 'paid', can_ask: false }), ended('over.ng', { ...kept, kept_until: days(-1) }), ended('old.ng', null)];
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(path.startsWith('/api/v1/domains') ? json(200, { domains: [], more: false }) : path.startsWith('/api/v1/hosting') ? json(200, { services }) : json(200, { orders: [], has_more: false })),
    ) as unknown as typeof fetch;
    render(<DashboardScreen fullName="Ada Obi" onBilling={() => {}} onMyDomains={() => {}} onMyHosting={() => {}} mfaEnabled fetchImpl={fetchImpl} />);
    const todo = within(await screen.findByRole('region', { name: 'Needs your attention' }));
    expect((await todo.findAllByRole('listitem')).map((li) => li.querySelector('strong')?.textContent)).toEqual(['Hosting for kept.ng has ended', 'Hosting for asked.ng can come back']);
    expect(todo.getByText(/You can still get it back/)).toBeInTheDocument();
  });

  it('marks staging orders handled by the simulated registrar (PV-66)', async () => {
    setup({ orders: [{ ...order(2, 'fulfilled', 700_000, ['abokinh.com']), simulated: true }, order(1, 'fulfilled', 700_000, ['real.ng'])], has_more: false });

    const table = await screen.findByRole('table');
    expectLabelledCells(table);
    const rows = within(table).getAllByRole('row');
    expect(within(rows[1] as HTMLElement).getByText('Simulated')).toBeInTheDocument();
    expect(within(rows[2] as HTMLElement).queryByText('Simulated')).not.toBeInTheDocument();
    expect(screen.getByText(/no real domain was registered and no registrar was charged/)).toBeInTheDocument();
  });

  it('shows no simulated note when no order is simulated', async () => {
    setup({ orders: [order(1, 'fulfilled', 700_000, ['real.ng'])], has_more: false });

    await screen.findByRole('table');
    expect(screen.queryByText('Simulated')).not.toBeInTheDocument();
    expect(screen.queryByText(/Test orders on staging/)).not.toBeInTheDocument();
  });

  it('puts the orders table in a horizontal scroll box, so it never widens the page on a phone', async () => {
    setup({ orders: [order(1, 'paid', 700_000, ['a.ng'])], has_more: false });

    const table = await screen.findByRole('table');
    expect(table.parentElement).toHaveClass('pc-table-scroll');
  });

  it('invites a new customer to find a domain and shows nothing to pay', async () => {
    const { onFindDomain } = setup({ orders: [], has_more: false });

    expect(await screen.findByText('Nothing to pay right now.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Find a domain' }));
    expect(onFindDomain).toHaveBeenCalled();
  });

  it('shows an error, not made-up figures, when orders cannot be loaded', async () => {
    setup({}, 500);

    expect(await screen.findByRole('alert')).toHaveTextContent('Your orders could not be loaded');
    expect(screen.queryByRole('list', { name: 'Account summary' })).not.toBeInTheDocument();
  });
});
