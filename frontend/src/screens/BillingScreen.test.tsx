import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { billingPhone, formatRate, readBilling } from '../lib/billing';
import { BillingScreen } from './BillingScreen';
import { expectLabelledCells } from '../test/stackedTable';

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

const COUNTRIES = [
  { code: 'GH', name: 'Ghana' },
  { code: 'NG', name: 'Nigeria' },
];
const SAVED = {
  full_name: 'Ada Test',
  company: null,
  address_line1: '1 Test Street',
  address_line2: null,
  city: 'Ikeja',
  region: 'Lagos',
  postcode: null,
  country: 'NG',
  phone: '+2348000000000',
  tin: null,
};

describe('BillingScreen (ACC-004, PRC-003, CD-21)', () => {
  it('saves the form with the CSRF token and shows the currency and tax that follow', async () => {
    const user = userEvent.setup();
    let body: Record<string, string> | null = null;
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (path === '/api/v1/account/billing' && init?.method === 'POST') {
        body = JSON.parse(String(init.body)) as Record<string, string>;
        expect(new Headers(init.headers).get('X-CSRF-Token')).toBe('csrf-1');
        return Promise.resolve(json(200, { details: SAVED, currency: 'NGN', currency_locked: false, tax: { name: 'VAT', rate_bp: 750 }, countries: COUNTRIES }));
      }
      return Promise.resolve(json(200, { details: null, currency: null, currency_locked: false, tax: null, countries: COUNTRIES }));
    }) as unknown as typeof fetch;

    render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    await user.type(await screen.findByLabelText('Full name'), 'Ada Test');
    await user.type(screen.getByLabelText('Address'), '1 Test Street');
    await user.type(screen.getByLabelText('City'), 'Ikeja');
    await user.type(screen.getByLabelText('State or region'), 'Lagos');
    await user.type(screen.getByLabelText(/^Phone/), '+2348000000000');
    await user.selectOptions(screen.getByLabelText('Country'), 'NG');
    await user.click(screen.getByRole('button', { name: 'Save billing details' }));

    expect(await screen.findByText('Billing details saved.')).toBeInTheDocument();
    expect(body).toMatchObject({ full_name: 'Ada Test', country: 'NG', phone: '+2348000000000', company: '' });
    expect(Object.keys(body ?? {})).not.toContain('billing_currency');
    expect(screen.getByText('Nigerian naira (NGN)')).toBeInTheDocument();
    expect(screen.getByText('VAT 7.5%')).toBeInTheDocument();
  });

  it('offers the sign-up name and takes a Nigerian number starting with 0, as sign-up does', async () => {
    const user = userEvent.setup();
    let body: Record<string, string> | null = null;
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (path === '/api/v1/account/billing' && init?.method === 'POST') body = JSON.parse(String(init.body)) as Record<string, string>;
      return Promise.resolve(json(200, { details: init?.method === 'POST' ? SAVED : null, currency: null, currency_locked: false, tax: null, countries: COUNTRIES }));
    }) as unknown as typeof fetch;

    render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} fullName="Ada Test" />);
    expect(await screen.findByDisplayValue('Ada Test')).toBe(screen.getByLabelText('Full name'));
    await user.selectOptions(screen.getByLabelText('Country'), 'NG');
    await user.type(screen.getByLabelText(/^Phone/), '0800 000 0000');
    await user.click(screen.getByRole('button', { name: 'Save billing details' }));

    expect(await screen.findByText('Billing details saved.')).toBeInTheDocument();
    expect(body).toMatchObject({ full_name: 'Ada Test', phone: '+2348000000000' });
  });

  it('keeps the saved name, not the sign-up name, once details are saved', async () => {
    const fetchImpl = vi.fn(() => Promise.resolve(json(200, { details: SAVED, currency: 'NGN', currency_locked: false, tax: null, countries: COUNTRIES }))) as unknown as typeof fetch;
    render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} fullName="Another Name" />);
    expect(await screen.findByDisplayValue('Ada Test')).toBeInTheDocument();
    expect(screen.queryByDisplayValue('Another Name')).not.toBeInTheDocument();
  });

  it('shows field errors from the API next to their fields', async () => {
    const user = userEvent.setup();
    const fetchImpl = vi.fn((_path: string, init?: RequestInit) =>
      Promise.resolve(
        init?.method === 'POST'
          ? json(422, { code: 'validation_failed', errors: { phone: 'Use the international format, e.g. +2348012345678.' } })
          : json(200, { details: SAVED, currency: 'NGN', currency_locked: true, tax: { name: 'VAT', rate_bp: 750 }, countries: COUNTRIES }),
      ),
    ) as unknown as typeof fetch;

    render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    expect(await screen.findByText('Fixed')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Save billing details' }));
    expect(await screen.findByText('Use the international format, e.g. +2348012345678.')).toBeInTheDocument();
  });

  it('shows the account credit in the billing currency (PV-243)', async () => {
    const fetchImpl = vi.fn(() =>
      Promise.resolve(json(200, { details: SAVED, currency: 'NGN', currency_locked: true, tax: { name: 'VAT', rate_bp: 750 }, credit: 2_000_000, countries: COUNTRIES })),
    ) as unknown as typeof fetch;
    render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    expect(await screen.findByText('Account credit')).toBeInTheDocument();
    expect(screen.getByText(/20,000\.00/)).toBeInTheDocument();
  });

  it('shows credit on hold and does not offer a top-up (Payments TF-11)', async () => {
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(
        path.startsWith('/api/v1/credit/top-ups/options')
          ? json(200, { enabled: true, currency: 'NGN', credit: 2_000_000, on_hold: true, minimum: 100_000, maximum: 0, gateways: ['paystack'], fees: [] })
          : json(200, { details: SAVED, currency: 'NGN', currency_locked: true, tax: null, credit: 2_000_000, credit_on_hold: true, countries: COUNTRIES }),
      ),
    ) as unknown as typeof fetch;
    render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canPay />);
    expect(await screen.findByRole('region', { name: 'Account credit' })).toHaveTextContent(/₦20,000\.00 On hold.*cannot be used right now/);
    expect(screen.queryByRole('button', { name: 'Top up' })).toBeNull();
  });

  it('renders hostile values as text', async () => {
    const fetchImpl = vi.fn(() =>
      Promise.resolve(json(200, { details: { ...SAVED, full_name: '<img src=x onerror=alert(1)>' }, currency: 'USD', currency_locked: false, tax: null, countries: COUNTRIES })),
    ) as unknown as typeof fetch;
    const { container } = render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    expect(await screen.findByDisplayValue('<img src=x onerror=alert(1)>')).toBeInTheDocument();
    expect(container.querySelector('img')).toBeNull();
  });
});

describe('billing helpers', () => {
  it('reads a phone starting with 0 as Nigerian only for an address in Nigeria', () => {
    expect(billingPhone('0800-000-0000', 'NG')).toBe('+2348000000000');
    expect(billingPhone(' +234 800 000 0000 ', 'GH')).toBe('+2348000000000');
    expect(billingPhone('0800 000 0000', 'GH')).toBe('0800 000 0000');
    expect(billingPhone('12', 'NG')).toBe('12');
  });

  it('drops malformed API values', () => {
    const state = readBilling({ details: { full_name: 5 }, currency: 'EUR', tax: { name: 'VAT', rate_bp: '750' }, countries: [{ code: 'ng', name: 'x' }, { code: 'NG', name: 'Nigeria' }] });
    expect(state.details?.full_name).toBe('');
    expect(state.currency).toBeNull();
    expect(state.tax).toBeNull();
    expect(state.countries).toEqual([{ code: 'NG', name: 'Nigeria' }]);
  });

  it('formats basis points', () => {
    expect([formatRate(750), formatRate(0), formatRate(1000), formatRate(1234)]).toEqual(['7.5%', '0%', '10%', '12.34%']);
  });

  it('opens the invoice for an order from the orders list (INV-001)', async () => {
    const user = userEvent.setup();
    const orderId = 'a'.repeat(32);
    const fetchImpl = vi.fn((path: string) => {
      if (path.startsWith('/api/v1/orders?')) {
        return Promise.resolve(
          json(200, {
            orders: [{ id: orderId, number: 'PXO-2026-000001', status: 'pending_payment', currency: 'NGN', subtotal: 1650000, tax: 123750, total: 1773750, tax_name: 'VAT', tax_rate_bp: 750, placed_at: '2026-10-25T12:00:00+00:00', invoice_number: 'PXC-2026-000001', invoice_status: 'unpaid', lines: [{ domain: 'paxofi-test.com', years: 1, price: 1650000, tax: 123750, total: 1773750, renewal_price: 1815000 }] }],
            has_more: false,
          }),
        );
      }
      if (path === `/api/v1/orders/invoice?id=${orderId}`) {
        return Promise.resolve(
          json(200, {
            invoice: {
              number: 'PXC-2026-000001', status: 'unpaid', currency: 'NGN', subtotal: 1650000, tax: 123750, total: 1773750, tax_name: 'VAT', tax_rate_bp: 750, tax_country: 'NG',
              issued_at: '2026-10-25T12:00:00+00:00', due_at: '2026-10-25T12:00:00+00:00', expires_at: '2026-10-28T12:00:00+00:00', order_id: orderId, order_number: 'PXO-2026-000001',
              bill_to: { ...{ name: 'Ada Test', company: null, line1: '1 Test Street', line2: null, city: 'Ikeja', region: 'Lagos', postcode: null, country: 'NG', phone: '+2348000000000', tin: null } },
              lines: [{ description: 'Domain registration: paxofi-test.com (1 year)', amount: 1650000, tax: 123750, total: 1773750 }],
            },
          }),
        );
      }
      return Promise.resolve(json(200, { details: SAVED, currency: 'NGN', currency_locked: true, tax: { name: 'VAT', rate_bp: 750 }, countries: COUNTRIES }));
    }) as unknown as typeof fetch;

    render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    const view = await screen.findByRole('button', { name: 'View invoice PXC-2026-000001' });
    expectLabelledCells(screen.getByRole('table'));
    await user.click(view);

    const dialog = await screen.findByRole('dialog');
    const invoice = await within(dialog).findByRole('article', { name: 'Invoice PXC-2026-000001' });
    expect(invoice).toHaveTextContent('Ada Test');
    expect(invoice).toHaveTextContent('Domain registration: paxofi-test.com (1 year)');
    expect(invoice).toHaveTextContent('VAT (7.5%, Nigeria)');
    expectLabelledCells(within(invoice).getByRole('table', { name: 'Invoice lines' }));
    expect(within(invoice).getByText('Unpaid')).toBeInTheDocument();
    expect(within(invoice).getByRole('button', { name: 'Download PDF' })).toBeInTheDocument();
    expect(within(invoice).getByRole('button', { name: 'Print' })).toBeInTheDocument();
    expect(within(invoice).queryByRole('region', { name: 'Credit notes' })).not.toBeInTheDocument();
  });

  it('lists the invoice’s credit notes and downloads the PDFs (INV-005)', async () => {
    const user = userEvent.setup();
    const orderId = 'c'.repeat(32);
    const noteId = 'd'.repeat(32);
    const fetchImpl = vi.fn((path: string) => {
      if (path.startsWith('/api/v1/orders?')) {
        return Promise.resolve(json(200, { orders: [{ id: orderId, number: 'PXO-2026-000003', status: 'paid', currency: 'NGN', subtotal: 1650000, tax: 123750, total: 1773750, tax_name: 'VAT', tax_rate_bp: 750, placed_at: '2026-10-25T12:00:00+00:00', invoice_number: 'PXC-2026-000003', invoice_status: 'paid', lines: [] }], has_more: false }));
      }
      if (path.startsWith('/api/v1/orders/invoice/pdf') || path.startsWith('/api/v1/orders/credit-note/pdf')) {
        return Promise.resolve(new Response(path.includes('credit-note') ? '{}' : '%PDF-1.4', { status: path.includes('credit-note') ? 429 : 200, headers: { 'content-type': path.includes('credit-note') ? 'application/problem+json' : 'application/pdf' } }));
      }
      if (path === `/api/v1/orders/invoice?id=${orderId}`) {
        return Promise.resolve(
          json(200, {
            invoice: {
              number: 'PXC-2026-000003', status: 'paid', currency: 'NGN', subtotal: 1650000, tax: 123750, total: 1773750, tax_name: 'VAT', tax_rate_bp: 750, tax_country: 'NG',
              issued_at: '2026-10-25T12:00:00+00:00', due_at: '2026-10-25T12:00:00+00:00', expires_at: '2026-10-28T12:00:00+00:00', order_id: orderId, order_number: 'PXO-2026-000003',
              bill_to: { name: 'Ada Test', company: null, line1: '1 Test Street', line2: null, city: 'Ikeja', region: 'Lagos', postcode: null, country: 'NG', phone: '+2348000000000', tin: null },
              lines: [],
              credit_notes: [{ id: noteId, number: 'CN-2026-000001', total: 1773750, issued_at: '2026-10-26T12:00:00+00:00' }, { id: 'not-an-id', number: 'CN-2026-000002', total: 1, issued_at: '' }],
            },
          }),
        );
      }
      return Promise.resolve(json(200, { details: SAVED, currency: 'NGN', currency_locked: true, tax: { name: 'VAT', rate_bp: 750 }, countries: COUNTRIES }));
    }) as unknown as typeof fetch;
    Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:pdf'), revokeObjectURL: vi.fn() });
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined);

    render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    await user.click(await screen.findByRole('button', { name: 'View invoice PXC-2026-000003' }));
    const invoice = await within(await screen.findByRole('dialog')).findByRole('article', { name: 'Invoice PXC-2026-000003' });
    const credits = within(invoice).getByRole('region', { name: 'Credit notes' });
    expect(credits).toHaveTextContent('CN-2026-000001');
    expect(credits).not.toHaveTextContent('CN-2026-000002');

    await user.click(within(invoice).getByRole('button', { name: 'Download PDF' }));
    expect(fetchImpl).toHaveBeenCalledWith(`/api/v1/orders/invoice/pdf?id=${orderId}`, expect.objectContaining({ credentials: 'same-origin' }));
    expect(click).toHaveBeenCalledTimes(1);

    await user.click(within(credits).getByRole('button', { name: 'Download credit note CN-2026-000001 as PDF' }));
    expect(fetchImpl).toHaveBeenCalledWith(`/api/v1/orders/credit-note/pdf?id=${noteId}`, expect.anything());
    expect(await within(invoice).findByText('Too many downloads. Please wait a few minutes and try again.')).toBeInTheDocument();
    expect(click).toHaveBeenCalledTimes(1);
    click.mockRestore();
  });

  it('says so when the invoice cannot be found', async () => {
    const user = userEvent.setup();
    const orderId = 'b'.repeat(32);
    const fetchImpl = vi.fn((path: string) => {
      if (path.startsWith('/api/v1/orders?')) {
        return Promise.resolve(json(200, { orders: [{ id: orderId, number: 'PXO-2026-000002', status: 'pending_payment', currency: 'USD', subtotal: 1000, tax: 0, total: 1000, tax_name: 'Tax', tax_rate_bp: 0, placed_at: '2026-10-25T12:00:00+00:00', invoice_number: 'PXC-2026-000002', invoice_status: 'unpaid', lines: [] }], has_more: false }));
      }
      if (path.startsWith('/api/v1/orders/invoice')) return Promise.resolve(json(404, { code: 'invoice_not_found' }));
      return Promise.resolve(json(200, { details: SAVED, currency: 'USD', currency_locked: true, tax: null, countries: COUNTRIES }));
    }) as unknown as typeof fetch;

    render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    await user.click(await screen.findByRole('button', { name: 'View invoice PXC-2026-000002' }));
    expect(await within(await screen.findByRole('dialog')).findByText('This invoice was not found.')).toBeInTheDocument();
  });

  it('names a hosting renewal and offers no cancel for it (HO-48)', async () => {
    const line = { domain: 'shop-test.com', years: 0, price: 1000, tax: 0, total: 1000, renewal_price: 1000, hosting: { plan: 'Starter', cycle: 'annual', renew: true } };
    const order = { id: 'e'.repeat(32), number: 'PXO-2027-000005', status: 'pending_payment', currency: 'NGN', subtotal: 1000, tax: 0, total: 1000, tax_name: 'VAT', tax_rate_bp: 0, placed_at: '2027-10-25T12:00:00+00:00', invoice_number: 'PXC-2027-000005', invoice_status: 'unpaid', lines: [line] };
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(json(200, path.startsWith('/api/v1/orders?') ? { orders: [order], has_more: false } : { details: SAVED, currency: 'NGN', currency_locked: true, tax: null, countries: COUNTRIES })),
    ) as unknown as typeof fetch;
    render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    expect(await screen.findByText(/Renewal of Starter hosting, 1 year \(shop-test\.com\)/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Cancel order/ })).toBeNull();
  });

  it('cancels an unpaid order after confirmation, with the CSRF token (PY-16)', async () => {
    const user = userEvent.setup();
    const orderId = 'c'.repeat(32);
    let status = 'pending_payment';
    const posts: { path: string; body: unknown; csrf: string | null }[] = [];
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (path === '/api/v1/orders/cancel') {
        posts.push({ path, body: JSON.parse(String(init?.body)), csrf: new Headers(init?.headers).get('X-CSRF-Token') });
        status = 'cancelled';
        return Promise.resolve(json(200, { order: null }));
      }
      if (path.startsWith('/api/v1/orders?')) {
        return Promise.resolve(json(200, { orders: [{ id: orderId, number: 'PXO-2026-000003', status, currency: 'NGN', subtotal: 1000, tax: 0, total: 1000, tax_name: 'VAT', tax_rate_bp: 0, placed_at: '2026-10-25T12:00:00+00:00', invoice_number: 'PXC-2026-000003', invoice_status: 'unpaid', lines: [] }], has_more: false }));
      }
      return Promise.resolve(json(200, { details: SAVED, currency: 'NGN', currency_locked: true, tax: null, countries: COUNTRIES }));
    }) as unknown as typeof fetch;

    render(<BillingScreen csrfToken="csrf-9" fetchImpl={fetchImpl} />);
    await user.click(await screen.findByRole('button', { name: 'Cancel order PXO-2026-000003' }));
    const dialog = await screen.findByRole('dialog');
    expect(posts).toEqual([]);
    await user.click(within(dialog).getByRole('button', { name: 'Cancel order' }));

    expect(await screen.findByText('Order PXO-2026-000003 was cancelled.')).toBeInTheDocument();
    expect(posts).toEqual([{ path: '/api/v1/orders/cancel', body: { order_id: orderId }, csrf: 'csrf-9' }]);
    expect(await screen.findByText('Cancelled')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Cancel order PXO-2026-000003' })).not.toBeInTheDocument();
  });

  it('shows a member who is not the owner the details read-only, with no cancel (THREAT-MODEL-IDENTITY §6.33)', async () => {
    const orderId = 'c'.repeat(32);
    const fetchImpl = vi.fn((path: string) => {
      if (path.startsWith('/api/v1/orders?')) {
        return Promise.resolve(json(200, { orders: [{ id: orderId, number: 'PXO-2026-000003', status: 'pending_payment', currency: 'NGN', subtotal: 1000, tax: 0, total: 1000, tax_name: 'VAT', tax_rate_bp: 0, placed_at: '2026-10-25T12:00:00+00:00', invoice_number: 'PXC-2026-000003', invoice_status: 'unpaid', lines: [] }], has_more: false }));
      }
      return Promise.resolve(json(200, { details: SAVED, currency: 'NGN', currency_locked: true, tax: null, countries: COUNTRIES }));
    }) as unknown as typeof fetch;

    render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canPay={false} canCancel={false} canEditDetails={false} />);

    expect(await screen.findByText('Only the account owner can change billing details.')).toBeInTheDocument();
    expect(await screen.findByRole('button', { name: 'View invoice PXC-2026-000003' })).toBeInTheDocument();
    expect(screen.getByLabelText('City')).toBeDisabled();
    expect(screen.queryByRole('button', { name: 'Save billing details' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Cancel order PXO-2026-000003' })).not.toBeInTheDocument();
  });

  it('explains why a cancel was refused while a payment is in progress (PT-23)', async () => {
    const user = userEvent.setup();
    const orderId = 'd'.repeat(32);
    const fetchImpl = vi.fn((path: string) => {
      if (path === '/api/v1/orders/cancel') return Promise.resolve(json(409, { code: 'payment_in_progress' }));
      if (path.startsWith('/api/v1/orders?')) {
        return Promise.resolve(json(200, { orders: [{ id: orderId, number: 'PXO-2026-000004', status: 'pending_payment', currency: 'NGN', subtotal: 1000, tax: 0, total: 1000, tax_name: 'VAT', tax_rate_bp: 0, placed_at: '2026-10-25T12:00:00+00:00', invoice_number: 'PXC-2026-000004', invoice_status: 'unpaid', lines: [] }], has_more: false }));
      }
      return Promise.resolve(json(200, { details: SAVED, currency: 'NGN', currency_locked: true, tax: null, countries: COUNTRIES }));
    }) as unknown as typeof fetch;

    render(<BillingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    await user.click(await screen.findByRole('button', { name: 'Cancel order PXO-2026-000004' }));
    const dialog = await screen.findByRole('dialog');
    await user.click(within(dialog).getByRole('button', { name: 'Cancel order' }));

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('still being processed');
    expect(within(dialog).getByRole('button', { name: 'Keep order' })).toBeEnabled();
  });
});
