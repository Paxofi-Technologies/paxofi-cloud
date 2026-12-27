import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { MyHostingScreen } from './MyHostingScreen';

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
const URL_ = 'https://web1.hosting.test:2083/cpsess1234567890/login/?session=abc';
const service = (over: Record<string, unknown> = {}) => ({ id: 's'.repeat(32), domain: 'shop-test.com', plan: 'Starter', cycle: 'annual', state: 'active', paid_until: '2027-12-26T12:00:00+00:00', simulated: false, ...over });

function setup(services: unknown[], results: unknown[] = [], props: { canManage?: boolean; onOrder?: () => void; onBilling?: () => void } = {}, asked: Response = json(202, { request: 'r'.repeat(32), key: 'the-key' })) {
  const calls: { path: string; body: unknown }[] = [];
  const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
    if (init?.method === 'POST') calls.push({ path, body: JSON.parse(String(init.body)) });
    if (path === '/api/v1/hosting/services') return Promise.resolve(json(200, { services }));
    if (path === '/api/v1/hosting/open') return Promise.resolve(asked);
    return Promise.resolve(json(200, results.shift() ?? { state: 'failed', url: null, code: 'expired' }));
  }) as unknown as typeof fetch;
  render(<MyHostingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canManage={props.canManage ?? true} canPoint onOrder={props.onOrder} onBilling={props.onBilling} pollMs={1} />);
  return calls;
}

const tab = () => ({ opener: {} as unknown, close: vi.fn(), location: { replace: vi.fn() } });

describe('MyHostingScreen (THREAT-MODEL-HOSTING.md HO-16, HO-18, HO-33)', () => {
  afterEach(() => vi.restoreAllMocks());

  it('opens cPanel in a new tab once the link arrives', async () => {
    const win = tab();
    const open = vi.spyOn(window, 'open').mockReturnValue(win as unknown as Window);
    const calls = setup([service()], [{ state: 'waiting', url: null }, { state: 'ready', url: URL_ }]);

    expect(await screen.findByText('Starter hosting, 1 year')).toBeInTheDocument();
    expect(screen.getByText('26 December 2027')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Open cPanel for shop-test.com' }));
    await waitFor(() => expect(win.location.replace).toHaveBeenCalledWith(URL_));
    expect(win.opener).toBeNull();
    expect(open).toHaveBeenCalledWith('', '_blank');
    expect(calls[0]).toEqual({ path: '/api/v1/hosting/open', body: { service_id: 's'.repeat(32), app: 'cpanel' } });
    expect(calls[2]).toEqual({ path: '/api/v1/hosting/open/result', body: { request: 'r'.repeat(32), key: 'the-key' } });
    expect(document.body).not.toHaveTextContent('cpsess');
  });

  it('shows what to pay for a renewal, a changed price, and when it is overdue (HO-45, HO-49)', async () => {
    const onBilling = vi.fn();
    const renewal = { invoice_number: 'PXC-2027-000042', total: 2_687_500, price: 2_500_000, last_price: 2_000_000, currency: 'NGN', paying: false };
    setup(
      [
        service({ renewal }),
        service({ id: 't'.repeat(32), domain: 'late-test.com', renewal: { ...renewal, last_price: 2_500_000 }, overdue: true }),
        service({ id: 'u'.repeat(32), domain: 'paying-test.com', renewal: { ...renewal, last_price: 2_500_000, paying: true } }),
        service({ id: 'v'.repeat(32), domain: 'odd-test.com', renewal: { invoice_number: 7 } }),
      ],
      [],
      { onBilling },
    );
    expect(await screen.findByText(/Time to renew\. Pay invoice PXC-2027-000042, ₦26,875\.00 with tax.*₦25,000\.00 before tax; the last period was ₦20,000\.00/)).toBeInTheDocument();
    expect(screen.getByText(/The paid period is over\. Pay invoice/)).not.toHaveTextContent('last period was');
    expect(screen.getByText('Your payment for renewal invoice PXC-2027-000042 is being processed.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /renewal of (paying|odd)-test/ })).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Pay the renewal of late-test.com in Billing' }));
    expect(onBilling).toHaveBeenCalledOnce();
  });

  it('says why hosting is suspended and how it comes back (HO-52, HO-53)', async () => {
    setup([service({ state: 'suspended', stopped_for: 'unpaid' }), service({ id: 't'.repeat(32), domain: 'other-test.com', state: 'suspended', stopped_for: 'other' }), service({ id: 'u'.repeat(32), domain: 'over-test.com', state: 'terminated' })]);
    expect(await screen.findByText(/comes back by itself, usually within a few minutes/)).toBeInTheDocument();
    expect(screen.getByText(/Contact support and quote the domain name/)).toBeInTheDocument();
    expect(screen.getByText(/its files may be deleted at any time/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /renewal|Open cPanel/ })).toBeNull();
  });

  it('turns renewal off after saying what happens, and shows when the hosting ends (HO-56)', async () => {
    let renews = true;
    let refuse = true;
    const bodies: unknown[] = [];
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (path === '/api/v1/hosting/renewal') {
        bodies.push(JSON.parse(String(init?.body)));
        if (refuse) {
          refuse = false;
          return Promise.resolve(json(409, { code: 'renewal_payment_pending' }));
        }
        renews = !renews;
        return Promise.resolve(json(200, { renews }));
      }
      return Promise.resolve(json(200, { services: [service({ renews, can_choose_renewal: true })] }));
    }) as unknown as typeof fetch;
    render(<MyHostingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canManage canPoint onOrder={vi.fn()} />);
    await userEvent.click(await screen.findByRole('switch', { name: 'Renewal for shop-test.com', checked: true }));
    const dialog = within(screen.getByRole('dialog'));
    expect(dialog.getByText('The hosting keeps working until 26 December 2027.')).toBeInTheDocument();
    await userEvent.click(dialog.getByRole('button', { name: 'Turn off renewal' }));
    expect(await dialog.findByText(/payment for the renewal is being processed/)).toBeInTheDocument();
    await userEvent.click(dialog.getByRole('button', { name: 'Turn off renewal' }));
    expect(await screen.findByText(/This hosting ends on 26 December 2027/)).toBeInTheDocument();
    expect(bodies[1]).toEqual({ service_id: 's'.repeat(32), renew: false });
    expect(screen.getByRole('switch', { name: 'Renewal for shop-test.com', checked: false })).toBeInTheDocument();
  });

  it('offers the link when the browser blocks the new tab, and opens mailboxes the same way', async () => {
    vi.spyOn(window, 'open').mockReturnValue(null);
    const calls = setup([service()], [{ state: 'ready', url: URL_ }]);
    await userEvent.click(await screen.findByRole('button', { name: 'Mailboxes for shop-test.com' }));
    const link = await screen.findByRole('link', { name: 'Open it now' });
    expect(link).toHaveAttribute('href', URL_);
    expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    expect(calls[0]?.body).toEqual({ service_id: 's'.repeat(32), app: 'email' });
  });

  it('closes the empty tab and explains when the server does not answer or the link is not https', async () => {
    const win = tab();
    vi.spyOn(window, 'open').mockReturnValue(win as unknown as Window);
    setup([service()], [{ state: 'failed', url: null, code: 'server_unavailable' }, { state: 'ready', url: 'javascript:alert(1)' }]);
    const button = await screen.findByRole('button', { name: 'Open cPanel for shop-test.com' });
    await userEvent.click(button);
    expect(await screen.findByText(/hosting server did not answer/)).toBeInTheDocument();
    expect(win.close).toHaveBeenCalledOnce();
    await userEvent.click(button);
    await waitFor(() => expect(win.close).toHaveBeenCalledTimes(2));
    expect(win.location.replace).not.toHaveBeenCalled();
  });

  it('says why a refused request was refused', async () => {
    const win = tab();
    vi.spyOn(window, 'open').mockReturnValue(win as unknown as Window);
    setup([service()], [], {}, json(409, { code: 'service_not_active' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Open cPanel for shop-test.com' }));
    expect(await screen.findByText(/not active now/)).toBeInTheDocument();
  });

  it('opens no tab on a test site', async () => {
    const open = vi.spyOn(window, 'open');
    setup([service({ simulated: true })], [{ state: 'ready', url: URL_ }]);
    await userEvent.click(await screen.findByRole('button', { name: 'Open cPanel for shop-test.com' }));
    expect(await screen.findByText(/no real server to show/)).toBeInTheDocument();
    expect(open).not.toHaveBeenCalled();
  });

  it('shows hosting being set up without buttons, and hides them from roles that may not open it', async () => {
    setup([service({ id: null, state: 'creating', paid_until: null }), service({ domain: 'two-test.com' })], [], { canManage: false });
    expect(await screen.findByText('Being set up')).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
  });

  it('offers a change of plan to roles that may order, and shows one under way', async () => {
    setup([service({ change: { plan: 'Business', state: 'ordered' } })], [], { onOrder: vi.fn() });
    expect(await screen.findByText('Waiting for payment to change to Business.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Change plan for shop-test.com' }));
    expect(await screen.findByRole('dialog', { name: 'Change plan for shop-test.com' })).toBeInTheDocument();
  });

  it('points an empty page to the plans', async () => {
    const onOrder = vi.fn();
    setup([], [], { onOrder });
    await userEvent.click(await screen.findByRole('button', { name: 'See hosting plans' }));
    expect(onOrder).toHaveBeenCalledOnce();
  });

  it('says why staff stopped it, and when an unpaid one is suspended (HO-70, HO-72)', async () => {
    const renewal = { invoice_number: 'PXC-2027-000042', total: 2_687_500, price: 2_500_000, last_price: 2_500_000, currency: 'NGN', paying: false };
    setup([
      service({ state: 'suspended', stopped_for: 'other', stop_text: 'it is sending unwanted email' }),
      service({ id: 't'.repeat(32), domain: 'late-test.com', renewal, overdue: true, suspends_on: '2027-12-11T12:00:00+00:00' }),
    ]);
    expect(await screen.findByText(/We suspended this hosting because it is sending unwanted email\. .*tell us why/)).toBeInTheDocument();
    expect(screen.getByText(/the hosting is suspended on 11 December 2027/)).toBeInTheDocument();
  });

  it('turns renewal from account credit on with the terms, and off again (HO-46)', async () => {
    let enabled = false;
    const posts: unknown[] = [];
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (path === '/api/v1/hosting/services') return Promise.resolve(json(200, { services: [service(), service({ id: 't'.repeat(32), domain: 'off-test.com', renews: false })] }));
      if (init?.method === 'POST') {
        const body = JSON.parse(String(init.body)) as { enabled: boolean };
        posts.push(body);
        enabled = body.enabled;
        return Promise.resolve(json(200, { enabled }));
      }
      return Promise.resolve(json(200, { credit: { amount: 1_000_000, currency: 'NGN' }, terms_version: '2026-12-26', services: [{ service_id: 's'.repeat(32), enabled, last_outcome: null }, { service_id: 't'.repeat(32), enabled: false, last_outcome: null }] }));
    });
    const props = { csrfToken: 'csrf-1', fetchImpl: fetchImpl as unknown as typeof fetch, canManage: true, canPoint: true };
    const { rerender } = render(<MyHostingScreen {...props} />);
    await screen.findByText('shop-test.com');
    expect(fetchImpl).toHaveBeenCalledTimes(1);
    rerender(<MyHostingScreen {...props} canPay />);
    await userEvent.click(await screen.findByRole('switch', { name: 'Renew shop-test.com from account credit', checked: false }));
    expect(screen.queryByRole('switch', { name: 'Renew off-test.com from account credit' })).toBeNull();
    const dialog = within(screen.getByRole('dialog'));
    expect(dialog.getByText('₦10,000.00')).toBeInTheDocument();
    expect(dialog.getByRole('button', { name: 'Turn on' })).toBeDisabled();
    await userEvent.click(dialog.getByRole('checkbox', { name: /version 2026-12-26/ }));
    await userEvent.click(dialog.getByRole('button', { name: 'Turn on' }));
    await userEvent.click(await screen.findByRole('switch', { name: 'Renew shop-test.com from account credit', checked: true }));
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Turn off' }));
    expect(await screen.findByRole('switch', { name: 'Renew shop-test.com from account credit', checked: false })).toBeInTheDocument();
    expect(posts).toEqual([{ service_id: 's'.repeat(32), enabled: true, accept_terms: true }, { service_id: 's'.repeat(32), enabled: false }]);
  });

  it('says until when the files of ended hosting are kept, and makes one invoice to get it back (HO-82, HO-85)', async () => {
    const kept = new Date(Date.now() + 9 * 86_400_000).toISOString();
    const pay = new Date(Date.now() + 3 * 86_400_000).toISOString();
    let asked = false;
    const posts: unknown[] = [];
    const onBilling = vi.fn();
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (init?.method === 'POST') {
        posts.push([path, JSON.parse(String(init.body))]);
        if (posts.length === 1) return Promise.resolve(json(409, { code: 'price_changed' }));
        asked = true;
        return Promise.resolve(json(200, { status: 'invoiced' }));
      }
      if (path.startsWith('/api/v1/hosting/comeback?')) return Promise.resolve(json(200, { plan: 'Starter', cycle: 'annual', price: 2_500_000, tax: 187_500, total: 2_687_500, currency: 'NGN', kept_until: kept, pay_days: 3 }));
      if (path !== '/api/v1/hosting/services') return Promise.resolve(json(404, {}));
      const renewal = asked ? { invoice_number: 'PXC-2027-000050', total: 2_687_500, price: 2_500_000, last_price: 2_500_000, currency: 'NGN', paying: false } : null;
      return Promise.resolve(json(200, { services: [service({ state: 'terminated', renewal, closure: { kept_until: kept, pay_until: asked ? pay : null, comeback: asked ? 'invoiced' : null, can_ask: !asked } })] }));
    }) as unknown as typeof fetch;
    render(<MyHostingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canManage canPoint canPay onBilling={onBilling} />);
    expect(await screen.findByText(/after that they are deleted for good\. You can get it back as it was/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Get the hosting for shop-test.com back' }));
    const dialog = within(screen.getByRole('dialog'));
    expect(await dialog.findByText('₦26,875.00')).toBeInTheDocument();
    expect(dialog.getByText(/You have 3 days to pay/)).toBeInTheDocument();
    await userEvent.click(dialog.getByRole('button', { name: 'Make the invoice' }));
    expect(await dialog.findByText(/The price has changed/)).toBeInTheDocument();
    await userEvent.click(dialog.getByRole('button', { name: 'Make the invoice' }));
    expect(await screen.findByText(/Pay invoice PXC-2027-000050, ₦26,875\.00 with tax, by .* to get this hosting back/)).toBeInTheDocument();
    expect(posts[1]).toEqual(['/api/v1/hosting/comeback', { service_id: 's'.repeat(32), total: 2_687_500 }]);
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await userEvent.click(screen.getByRole('button', { name: 'Pay to get shop-test.com back in Billing' }));
    expect(onBilling).toHaveBeenCalledOnce();
  });

  it('offers no return when it is too late, was not paid in time, or the role may not pay (HO-85)', async () => {
    const later = new Date(Date.now() + 5 * 86_400_000).toISOString();
    const ended = (id: string, closure: Record<string, unknown>) => service({ id: id.repeat(32), domain: `${id}-test.com`, state: 'terminated', closure: { kept_until: later, pay_until: null, comeback: null, can_ask: false, ...closure } });
    setup([
      ended('a', { kept_until: '2026-01-01T12:00:00+00:00' }),
      ended('b', { comeback: 'lapsed' }),
      ended('c', {}),
      ended('d', { can_ask: true }),
      ended('e', { comeback: 'paid' }),
    ]);
    expect(await screen.findByText(/may be deleted at any time\. If you still need them, contact support today/)).toBeInTheDocument();
    expect(screen.getByText(/was not paid in time/)).toBeInTheDocument();
    expect(screen.getByText(/If you want it back or need a copy, contact support/)).toBeInTheDocument();
    expect(screen.getByText(/An owner or billing member of this account can get it back/)).toBeInTheDocument();
    expect(screen.getByText(/Your payment has arrived/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Get the hosting/ })).toBeNull();
  });
});
