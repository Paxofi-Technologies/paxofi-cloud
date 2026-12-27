import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import type { MyHosting } from '../lib/hosting';
import { HostingPlanDialog } from './HostingPlanDialog';

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
const ID = 's'.repeat(32);
const service: MyHosting = { id: ID, domain: 'shop-test.com', plan: 'Starter', cycle: 'annual', state: 'active', paidUntil: '2027-12-26T12:00:00+00:00', simulated: false, usage: null, site: null, dnsDomainId: null, change: null, renewal: null, overdue: false, renews: true, canChooseRenewal: true, stoppedFor: null, stopText: null, suspendsOn: null, closure: null, deletedAt: null };
const BUSINESS = { plan: 'business', name: 'Business', description: 'For shops', price: 5_000_000, pay: 2_341_438, tax: 163_356, credit: 0 };
const MINI = { plan: 'mini', name: 'Mini', description: '', price: 1_000_000, pay: 0, tax: 0, credit: 500_000 };
const change = (state: string, over: Record<string, unknown> = {}) => ({ id: 'c'.repeat(32), plan: 'Business', state, code: null, order_id: null, invoice_number: null, credit: null, quote: null, ...over });
const options = (over: Record<string, unknown> = {}) => ({ plan: 'Starter', cycle: 'annual', currency: 'NGN', price: 2_000_000, paid_until: '2027-12-26T12:00:00+00:00', days_left: 265, problem: null, plans: [BUSINESS, MINI], terms_version: '2026-12-26', change: null, ...over });

/** Each GET takes the next answer and repeats the last one. */
function setup(answers: unknown[], posts: Response[] = [], onBilling?: () => void, hosting: MyHosting = service) {
  const calls: { path: string; body: unknown }[] = [];
  const queue = [...answers];
  const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
    if (init?.method === 'POST') {
      calls.push({ path, body: JSON.parse(String(init.body)) });
      return Promise.resolve(posts.shift() ?? json(200, {}));
    }
    return Promise.resolve(json(200, queue.length > 1 ? queue.shift() : queue[0]));
  }) as unknown as typeof fetch;
  render(<HostingPlanDialog service={hosting} csrfToken="csrf-1" fetchImpl={fetchImpl} onClose={vi.fn()} onBilling={onBilling} pollMs={5} />);
  return calls;
}

describe('HostingPlanDialog (THREAT-MODEL-HOSTING.md HO-40 to HO-43)', () => {
  it('checks a larger plan, shows the amount, and orders it after the terms are accepted', async () => {
    const onBilling = vi.fn();
    const calls = setup(
      [options(), options({ change: change('checking') }), options({ change: change('fits', { quote: { pay: 2_341_438, tax: 163_356, credit: 0 } }) }), options({ change: change('ordered', { invoice_number: 'INV-2026-000009' }) })],
      [],
      onBilling,
    );
    expect(await screen.findByText(/You are on Starter, paid until 26 December 2027/)).toBeInTheDocument();
    expect(screen.getByText('₦5,000.00 credit')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Choose Business' }));
    const order = await screen.findByRole('button', { name: 'Order this change' });
    expect(order).toBeDisabled();
    expect(screen.getByText('₦21,780.82')).toBeInTheDocument();
    expect(screen.getByText('₦23,414.38')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('checkbox', { name: /Terms of Service \(version 2026-12-26\)/ }));
    await userEvent.click(order);
    expect(await screen.findByText(/Pay invoice INV-2026-000009/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Open Billing' }));
    expect(onBilling).toHaveBeenCalledOnce();
    expect(calls).toEqual([
      { path: '/api/v1/hosting/change', body: { service_id: ID, plan: 'business' } },
      { path: '/api/v1/hosting/change/confirm', body: { service_id: ID, change: 'c'.repeat(32), pay: 2_341_438, credit: 0, accept_terms: true } },
    ]);
  });

  it('says that an unpaid renewal invoice is replaced (HO-48)', async () => {
    setup([options({ change: change('fits', { quote: { pay: 0, tax: 0, credit: 100 } }) })], [], undefined, { ...service, renewal: { invoiceNumber: 'PXC-2027-000042', total: 2_687_500, price: 2_500_000, lastPrice: 2_000_000, currency: 'NGN', paying: false } });
    expect(await screen.findByText(/renewal invoice PXC-2027-000042 is for Starter, so it is cancelled\. We send a new one at the price of Business/)).toBeInTheDocument();
  });

  it('gives credit for a smaller plan and says when staff still have to check it', async () => {
    const quote = { pay: 0, tax: 0, credit: 500_000 };
    setup([
      options({ change: change('fits', { plan: 'Mini', quote }) }),
      options({ change: change('applying', { plan: 'Mini' }) }),
      options({ change: change('crediting', { plan: 'Mini' }) }),
      options({ plan: 'Mini', change: change('done', { plan: 'Mini', credit: { amount: 500_000, waiting: true } }) }),
    ]);
    expect(await screen.findByText('Added to your account credit')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('checkbox'));
    await userEvent.click(screen.getByRole('button', { name: 'Change plan' }));
    expect(await screen.findByText(/₦5,000.00 of credit is waiting for a check by our staff/)).toBeInTheDocument();
  });

  it('says why a plan does not fit and lets another be chosen', async () => {
    setup([options({ change: change('refused', { plan: 'Mini', code: 'over_disk' }) })]);
    expect(await screen.findByText(/Not changed to Mini\. Your files, mail and databases take more space/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Choose Business' })).toBeEnabled();
  });

  it('shows a new amount when it changed, and goes back to the plans', async () => {
    setup(
      [options({ change: change('fits', { quote: { pay: 200, tax: 0, credit: 0 } }) }), options({ change: change('fits', { quote: { pay: 100, tax: 0, credit: 0 } }) })],
      [json(409, { code: 'price_changed' })],
    );
    await userEvent.click(await screen.findByRole('checkbox'));
    await userEvent.click(screen.getByRole('button', { name: 'Order this change' }));
    expect(await screen.findByText(/amount has changed/)).toBeInTheDocument();
    expect(screen.getAllByText('₦1.00').length).toBeGreaterThan(0);
    await userEvent.click(screen.getByRole('button', { name: 'Choose another plan' }));
    expect(screen.getByRole('button', { name: 'Choose Business' })).toBeInTheDocument();
  });

  it('explains when nothing can be changed or the server is not reached', async () => {
    setup([options({ problem: 'term_ending', plans: [] })]);
    expect(await screen.findByText(/within 7 days of the end/)).toBeInTheDocument();
    expect(screen.queryByText(/no other plan/)).toBeNull();
    setup([null]);
    await waitFor(() => expect(screen.getByText('The plans could not be loaded. Please try again.')).toBeInTheDocument());
  });
});
