import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { readReview } from '../lib/checkout';
import { CheckoutScreen } from './CheckoutScreen';
import { expectLabelledCells } from '../test/stackedTable';

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

const ID = 'a'.repeat(32);
const review = (status: 'pending' | 'ready', lines: Record<string, unknown>[], extra: Record<string, unknown> = {}) => ({
  id: ID,
  status,
  expires_at: '2026-10-25T12:30:00+00:00',
  currency: 'NGN',
  lines,
  subtotal: 1_650_000,
  tax: { name: 'VAT', rate_bp: 750, amount: 123_750 },
  total: 1_773_750,
  blocked: false,
  confirm_billing_country: false,
  billing_country: 'NG',
  terms_version: '2026-10-01',
  auto_renew: false,
  ...extra,
});
const LINE = { domain: 'paxofi-test.com', years: 1, status: 'available', price: 1_650_000, tax: 123_750, total: 1_773_750, renewal_price: 1_815_000, privacy_offered: true };

describe('CheckoutScreen (CRT-003, CRT-005, CMP-010)', () => {
  it('polls until the registry answers, shows totals and renewal, and places the order once with one key', async () => {
    const user = userEvent.setup();
    const keys: string[] = [];
    let bodies: unknown[] = [];
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (path === '/api/v1/checkout/review' && init?.method === 'POST') return Promise.resolve(json(201, review('pending', [{ ...LINE, status: 'checking' }])));
      if (path.startsWith('/api/v1/checkout/review?id=')) return Promise.resolve(json(200, review('ready', [LINE])));
      if (path === '/api/v1/checkout/orders') {
        keys.push(new Headers(init?.headers).get('Idempotency-Key') ?? '');
        bodies = [...bodies, JSON.parse(String(init?.body))];
        return Promise.resolve(json(201, { order_id: 'b'.repeat(32), order_number: 'PXO-2026-000001', invoice_number: 'PXC-2026-000001', status: 'pending_payment' }));
      }
      return Promise.resolve(json(404, {}));
    }) as unknown as typeof fetch;

    render(<CheckoutScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onBack={vi.fn()} onBilling={vi.fn()} pollMs={5} />);

    expect(await screen.findByText('Available')).toBeInTheDocument();
    expectLabelledCells(screen.getByRole('table'));
    expect(screen.getByText('₦18,150.00/yr')).toBeInTheDocument();
    expect(screen.getByText('VAT (7.5%)')).toBeInTheDocument();
    expect(screen.getByText(/Auto-renew is off/)).toBeInTheDocument();
    const place = screen.getByRole('button', { name: /Place order/ });
    expect(place).toBeDisabled();

    await user.click(screen.getByLabelText(/Terms of Service \(version 2026-10-01\)/));
    // PV-383: the sharing tick starts empty and the order waits for it.
    expect(screen.getByLabelText(/contact details are shared with the registrar/)).not.toBeChecked();
    expect(screen.getByRole('button', { name: /Place order/ })).toBeDisabled();
    await user.click(screen.getByLabelText(/contact details are shared with the registrar/));
    await user.click(place);

    expect(await screen.findByText('Order PXO-2026-000001')).toBeInTheDocument();
    expect(screen.getByText(/nothing is charged, and no domain is registered or hosting set up, until you pay/)).toBeInTheDocument();
    expect(keys).toHaveLength(1);
    expect(keys[0]).toMatch(/^[a-f0-9]{32}$/);
    expect(bodies[0]).toEqual({ review_id: ID, accept_terms: true, contact_consent: true });
  });

  it('blocks taken and premium names and offers to remove them', async () => {
    const fetchImpl = vi.fn(() =>
      Promise.resolve(
        json(201, review('ready', [{ ...LINE, domain: 'taken-test.com', status: 'taken' }, { ...LINE, domain: 'gold-test.com', status: 'premium' }], { blocked: true })),
      ),
    ) as unknown as typeof fetch;
    render(<CheckoutScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onBack={vi.fn()} onBilling={vi.fn()} />);

    expect(await screen.findByText('Premium names are not sold yet. Remove it to continue.')).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: 'Remove' })).toHaveLength(2);
    expect(screen.queryByRole('button', { name: /Place order/ })).toBeNull();
  });

  it('orders hosting alone without asking to share contact details (HO-7, PV-383)', async () => {
    const user = userEvent.setup();
    let body: unknown;
    const hosting = { domain: 'mine-test.com', plan: 'Starter', cycle: 'annual', source: 'account', problem: null, price: 2_000_000, tax: 150_000, renewal_price: 2_500_000 };
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (path === '/api/v1/checkout/orders') {
        body = JSON.parse(String(init?.body));
        return Promise.resolve(json(201, { order_id: 'b'.repeat(32), order_number: 'PXO-2026-000002', invoice_number: 'PXC-2026-000002' }));
      }
      return Promise.resolve(json(201, review('ready', [], { hosting: [hosting] })));
    }) as unknown as typeof fetch;
    render(<CheckoutScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onBack={vi.fn()} onBilling={vi.fn()} />);

    expect(await screen.findByText('Starter hosting, 1 year')).toBeInTheDocument();
    expectLabelledCells(screen.getByRole('table', { name: 'Web hosting' }));
    expect(screen.getByText('₦25,000.00')).toBeInTheDocument();
    expect(screen.queryByLabelText(/contact details are shared/)).toBeNull();
    await user.click(screen.getByLabelText(/Terms of Service/));
    await user.click(screen.getByRole('button', { name: /Place order/ }));
    expect(await screen.findByText('Order PXO-2026-000002')).toBeInTheDocument();
    expect(body).toEqual({ review_id: ID, accept_terms: true, contact_consent: false });
  });

  it('says why a hosting plan stops the order and removes only that plan', async () => {
    const user = userEvent.setup();
    let removed: unknown;
    const hosting = { domain: 'paxofi-test.com', plan: 'Starter', cycle: 'annual', source: 'outside', problem: 'domain_unproven', price: 2_000_000, tax: 0, renewal_price: 2_500_000 };
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (path === '/api/v1/cart') {
        return Promise.resolve(json(200, { lines: [{ id: '1'.repeat(16), domain: 'paxofi-test.com', available: true, register: { usd: 1, ngn: 1 } }], hosting: [{ id: '2'.repeat(16), plan_name: 'Starter', cycle: 'annual', domain: 'paxofi-test.com', problem: null, price: null }], total: { usd: 1, ngn: 1 } }));
      }
      if (path === '/api/v1/cart/remove') {
        removed = JSON.parse(String(init?.body));
        return Promise.resolve(json(200, {}));
      }
      return Promise.resolve(json(201, review('ready', [LINE], { hosting: [hosting], blocked: true })));
    }) as unknown as typeof fetch;
    render(<CheckoutScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onBack={vi.fn()} onBilling={vi.fn()} />);

    expect(await screen.findByText(/We need to see the TXT record again/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Place order/ })).toBeNull();
    await user.click(screen.getByRole('button', { name: 'Remove hosting for paxofi-test.com' }));
    await vi.waitFor(() => expect(removed).toEqual({ id: '2'.repeat(16) }));
  });

  it('says when a name cannot be registered for now, and takes no order', async () => {
    const fetchImpl = vi.fn(() => Promise.resolve(json(201, review('ready', [{ ...LINE, status: 'try_later' }], { blocked: true })))) as unknown as typeof fetch;
    render(<CheckoutScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onBack={vi.fn()} onBilling={vi.fn()} />);

    expect(await screen.findByText('Temporarily unavailable')).toBeInTheDocument();
    expect(screen.getByText("We can't register this name right now. Remove it, or try again later.")).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Place order/ })).toBeNull();
  });

  it('sends people without billing details to the billing page', async () => {
    const user = userEvent.setup();
    const onBilling = vi.fn();
    const fetchImpl = vi.fn(() => Promise.resolve(json(422, { code: 'billing_details_required' }))) as unknown as typeof fetch;
    render(<CheckoutScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onBack={vi.fn()} onBilling={onBilling} />);

    await user.click(await screen.findByRole('button', { name: 'Add billing details' }));
    expect(onBilling).toHaveBeenCalled();
  });

  it('asks for a postcode before checkout when the saved details have none', async () => {
    // CD-30: details saved before the postcode was required.
    const user = userEvent.setup();
    const onBilling = vi.fn();
    const fetchImpl = vi.fn(() => Promise.resolve(json(422, { code: 'billing_postcode_required' }))) as unknown as typeof fetch;
    render(<CheckoutScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onBack={vi.fn()} onBilling={onBilling} />);

    expect(await screen.findByText(/Add a postcode to your billing details first/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Add billing details' }));
    expect(onBilling).toHaveBeenCalled();
  });

  it('asks to confirm a lower-tax billing country and sends the confirmation', async () => {
    const user = userEvent.setup();
    let body: unknown = null;
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (path === '/api/v1/checkout/orders') {
        body = JSON.parse(String(init?.body));
        return Promise.resolve(json(409, { code: 'price_changed' }));
      }
      return Promise.resolve(json(201, review('ready', [LINE], { confirm_billing_country: true, billing_country: 'GH' })));
    }) as unknown as typeof fetch;
    render(<CheckoutScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onBack={vi.fn()} onBilling={vi.fn()} />);

    await user.click(await screen.findByLabelText(/Terms of Service/));
    await user.click(screen.getByLabelText(/contact details are shared with the registrar/));
    expect(screen.getByRole('button', { name: /Place order/ })).toBeDisabled();
    await user.click(screen.getByLabelText(/billing address is in GH/));
    await user.click(screen.getByRole('button', { name: /Place order/ }));

    expect(await screen.findByText(/A price changed since you started/)).toBeInTheDocument();
    expect(body).toEqual({ review_id: ID, accept_terms: true, contact_consent: true, confirm_billing_country: true });
  });

  it('keeps every line private unless the customer opts out, and needs consent to publish (PV-102 to PV-104)', async () => {
    const user = userEvent.setup();
    let body: unknown = null;
    const NET = { ...LINE, domain: 'paxofi-test.net', privacy_offered: false };
    const NG = { ...LINE, domain: 'paxofi-test.ng', privacy_offered: true, privacy_by_registry: true };
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (path === '/api/v1/checkout/orders') {
        body = JSON.parse(String(init?.body));
        return Promise.resolve(json(201, { order_id: 'b'.repeat(32), order_number: 'PXO-2026-000002', invoice_number: 'PXC-2026-000002', status: 'pending_payment' }));
      }
      return Promise.resolve(json(201, review('ready', [LINE, NET, NG])));
    }) as unknown as typeof fetch;
    render(<CheckoutScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onBack={vi.fn()} onBilling={vi.fn()} />);

    const keep = await screen.findByLabelText('Privacy Protection Enabled for paxofi-test.com');
    expect(keep).toBeChecked();
    expect(screen.getByText(/Not available for this extension/)).toBeInTheDocument();
    // PV-112: nothing to untick for .ng, and it is never sent as public.
    expect(screen.getByText('Privacy Protection Enabled (by the .ng registry)')).toBeInTheDocument();
    // R-29: said on the .ng line only.
    expect(screen.getAllByText('Your organisation name and country stay public.')).toHaveLength(1);
    expect(screen.queryByLabelText('Privacy Protection Enabled for paxofi-test.ng')).toBeNull();
    await user.click(screen.getByLabelText(/Terms of Service/));
    await user.click(screen.getByLabelText(/contact details are shared with the registrar/));
    const place = screen.getByRole('button', { name: /Place order/ });
    expect(place).toBeDisabled();
    expect(screen.getByLabelText(/published in the public WHOIS for paxofi-test.net\./)).not.toBeChecked();

    await user.click(keep);
    const consent = screen.getByLabelText(/published in the public WHOIS for paxofi-test.com, paxofi-test.net\./);
    await user.click(consent);
    await user.click(place);

    expect(await screen.findByText('Order PXO-2026-000002')).toBeInTheDocument();
    expect(body).toEqual({ review_id: ID, accept_terms: true, contact_consent: true, whois_public: ['paxofi-test.com', 'paxofi-test.net'], whois_public_consent: true });
  });

  it('ignores malformed reviews', () => {
    expect(readReview({ id: 'x', currency: 'NGN' })).toBeNull();
    expect(readReview({ ...review('ready', [{ ...LINE, status: 'weird', price: 1.5 }]) })?.lines[0]).toMatchObject({ status: 'unknown', price: null });
    expect(readReview(review('ready', [{ ...LINE, privacy_offered: 'yes' }]))?.lines[0]?.privacyOffered).toBe(false);
  });
});
