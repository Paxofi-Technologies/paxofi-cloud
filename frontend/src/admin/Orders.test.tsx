import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { OrdersPage } from './Orders';
import type { StaffSession } from './adminApi';

function api(routes: Record<string, { status: number; body: unknown }>) {
  return vi.fn((path: string, init?: RequestInit) => {
    const key = `${init?.method ?? 'GET'} ${path.split('?')[0]}`;
    const reply = routes[key];
    if (!reply) return Promise.reject(new Error(`unexpected ${key}`));
    return Promise.resolve(new Response(JSON.stringify(reply.body), { status: reply.status, headers: { 'content-type': 'application/json' } }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

const ORDER_ID = 'e0000000000000000000000000000002';

const row = {
  id: ORDER_ID,
  number: 'PXO-2026-000002',
  status: 'pending_payment',
  currency: 'NGN',
  total_minor: 1_773_750,
  placed_at: '2026-10-31T12:00:00+00:00',
  flagged_for_review: true,
  account_id: 'd1000000000000000000000000000001',
  invoice_number: 'PXC-2026-000002',
  invoice_status: 'unpaid',
  attempts: 2,
  last_attempt_state: 'amount_mismatch',
  owner_name: 'Alice',
  owner_email: 'alice@example.test',
};

const list = (nextBefore: string | null = null) => ({ statuses: ['pending_payment', 'paid'], next_before: nextBefore, orders: [row] });

const detail = {
  order: {
    id: ORDER_ID,
    number: 'PXO-2026-000002',
    status: 'pending_payment',
    currency: 'NGN',
    subtotal_minor: 1_650_000,
    tax_minor: 123_750,
    total_minor: 1_773_750,
    tax_country: 'NG',
    tax_name: 'VAT',
    tax_rate_bp: 750,
    billing_country: 'NG',
    visitor_country: 'GB',
    flagged_for_review: true,
    placed_at: '2026-10-31T12:00:00+00:00',
    expires_at: '2026-11-03T12:00:00+00:00',
    status_changed_at: '2026-10-31T12:00:00+00:00',
  },
  lines: [{ domain: 'paxofi-2.com', years: 1, price_minor: 1_650_000, tax_minor: 123_750, total_minor: 1_773_750, registrar: 'domainnameapi' }],
  invoice: {
    number: 'PXC-2026-000002',
    status: 'unpaid',
    currency: 'NGN',
    subtotal_minor: 1_650_000,
    tax_minor: 123_750,
    total_minor: 1_773_750,
    bill_to_name: 'Alice Test',
    bill_to_company: null,
    bill_to_country: 'NG',
    issued_at: '2026-10-31T12:00:00+00:00',
    due_at: '2026-11-03T12:00:00+00:00',
    expires_at: '2026-11-03T12:00:00+00:00',
    status_changed_at: '2026-10-31T12:00:00+00:00',
  },
  attempts: [
    {
      reference: 'PXC-01JEXAMP00000000000000000Z',
      gateway: 'paystack',
      state: 'amount_mismatch',
      currency: 'NGN',
      amount_minor: 1_972_625,
      surcharge_minor: 198_875,
      paid_minor: 2_012_818,
      paid_currency: 'NGN',
      gateway_fee_minor: 40_193,
      gateway_transaction_id: '4099260516',
      failure_reason: null,
      created_at: '2026-10-31T12:05:00+00:00',
      paid_at: '2026-10-31T12:06:00+00:00',
      state_changed_at: '2026-10-31T12:06:00+00:00',
    },
  ],
  customer: { account_id: 'd1000000000000000000000000000001', owner_name: 'Alice', owner_email: 'alice@example.test' },
};

describe('OrdersPage (PY-21)', () => {
  it('lists orders newest first with the customer, total and payment state', async () => {
    render(<OrdersPage fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 200, body: list() } })} />);

    const table = await screen.findByRole('table', { name: 'Orders, newest first' });
    const cells = within(table).getAllByRole('row')[1];
    expect(cells).toHaveTextContent('PXO-2026-000002');
    expect(cells).toHaveTextContent('Flagged');
    expect(cells).toHaveTextContent('Alice');
    expect(cells).toHaveTextContent('alice@example.test');
    expect(cells).toHaveTextContent('17,737.50');
    expect(cells).toHaveTextContent('Awaiting payment');
    expect(cells).toHaveTextContent('Amount mismatch');
    expect(cells).toHaveTextContent('2 tries');
    expect(screen.getByRole('button', { name: 'Older' })).toBeDisabled();
  });

  it('sends the search, status and attention filters and pages with the cursor', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({ 'GET /admin-api/v1/orders': { status: 200, body: list('2026-10-31T12:00:00.000000_' + ORDER_ID) } });
    render(<OrdersPage fetchImpl={fetchImpl} />);
    await screen.findByRole('table', { name: 'Orders, newest first' });

    await user.type(screen.getByLabelText(/Search/), '  alice@example.test ');
    await user.selectOptions(screen.getByLabelText('Status'), 'pending_payment');
    await user.click(screen.getByLabelText('Needs attention only'));
    await user.click(screen.getByRole('button', { name: 'Search' }));
    await screen.findByRole('table', { name: 'Orders, newest first' });

    const searched = new URL(String(fetchImpl.mock.calls.at(-1)?.[0]), 'https://admin.example.test');
    expect(searched.searchParams.get('q')).toBe('alice@example.test');
    expect(searched.searchParams.get('status')).toBe('pending_payment');
    expect(searched.searchParams.get('attention')).toBe('1');

    await user.click(screen.getByRole('button', { name: 'Older' }));
    await screen.findByRole('table', { name: 'Orders, newest first' });
    const paged = new URL(String(fetchImpl.mock.calls.at(-1)?.[0]), 'https://admin.example.test');
    expect(paged.searchParams.get('before')).toBe('2026-10-31T12:00:00.000000_' + ORDER_ID);
    expect(screen.getByRole('button', { name: 'Newer' })).toBeEnabled();
  });

  it('explains that search needs a whole value', async () => {
    render(<OrdersPage fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 422, body: { code: 'invalid_filter' } } })} />);

    expect(await screen.findByText(/Search needs a whole value/)).toBeInTheDocument();
  });

  it('says so when the role does not include orders', async () => {
    render(<OrdersPage fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 403, body: { code: 'permission_denied' } } })} />);

    expect(await screen.findByText('Your roles do not include customer orders.')).toBeInTheDocument();
  });

  it('opens an order with its items, invoice and payment attempts, and goes back to the list', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({
      'GET /admin-api/v1/orders': { status: 200, body: list() },
      'GET /admin-api/v1/orders/detail': { status: 200, body: detail },
    });
    render(<OrdersPage fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));

    expect(await screen.findByRole('heading', { name: /Order PXO-2026-000002/ })).toBeInTheDocument();
    expect(new URL(String(fetchImpl.mock.calls.at(-1)?.[0]), 'https://admin.example.test').searchParams.get('id')).toBe(ORDER_ID);
    expect(screen.getByText(/flagged for review/)).toHaveTextContent('visitor country GB');
    expect(screen.getByText(/different amount than the invoice/)).toBeInTheDocument();
    expect(screen.getByText('paxofi-2.com')).toBeInTheDocument();
    expect(screen.getByText('domainnameapi')).toBeInTheDocument();
    const attempts = screen.getByRole('table', { name: 'Payment attempts, newest first' });
    expect(attempts).toHaveTextContent('PXC-01JEXAMP00000000000000000Z');
    expect(attempts).toHaveTextContent('Paystack');
    expect(attempts).toHaveTextContent('Gateway transaction 4099260516');
    expect(attempts).toHaveTextContent('includes ₦1,988.75 processing fee');
    expect(attempts).toHaveTextContent('20,128.18');
    expect(attempts).toHaveTextContent('gateway fee ₦401.93');
    expect(screen.getByText('d1000000000000000000000000000001')).toBeInTheDocument();
    expect(screen.getByText(/No refunds on this order/)).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: 'Back to orders' }));
    expect(await screen.findByRole('heading', { name: 'Orders', level: 1 })).toBeInTheDocument();
  });

  it('shows what is left to refund on each payment and the order’s refunds, without the internal note', async () => {
    const paid = {
      ...detail,
      attempts: [{ ...detail.attempts[0], state: 'partially_refunded', refundable_minor: 1_000_000 }],
      refunds: [
        {
          id: 'a0000000000000000000000000000001',
          payment_reference: 'PXC-01JEXAMP00000000000000000Z',
          state: 'completed',
          destination: 'gateway',
          reason: 'customer_request',
          amount_minor: 1_012_818,
          currency: 'NGN',
          credit_note_id: 'c4000000000000000000000000000001',
          credit_note_number: 'CN-2026-000001',
          failure_reason: null,
          requested_at: '2026-12-09T10:00:00+00:00',
          completed_at: '2026-12-09T10:12:00+00:00',
        },
        {
          id: 'a0000000000000000000000000000002',
          payment_reference: 'PXC-01JEXAMP00000000000000000Z',
          state: 'failed',
          destination: 'gateway',
          reason: 'other',
          amount_minor: 1_000,
          currency: 'NGN',
          credit_note_number: 'CN-2026-000002',
          failure_reason: 'gateway_refused',
          requested_at: '2026-12-09T11:00:00+00:00',
          completed_at: null,
        },
      ],
    };
    const user = userEvent.setup();
    render(<OrdersPage fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: paid } })} />);

    await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));

    const attempts = await screen.findByRole('table', { name: 'Payment attempts, newest first' });
    expect(attempts).toHaveTextContent('₦10,000.00');
    expect(attempts).toHaveTextContent('Part refunded');
    const refunds = screen.getByRole('table', { name: 'Refunds on this order, newest first' });
    expect(refunds).toHaveTextContent('₦10,128.18');
    expect(refunds).toHaveTextContent('Completed');
    expect(refunds).toHaveTextContent('CN-2026-000001');
    expect(refunds).toHaveTextContent('The gateway refused the refund for a reason we could not read.');
    expect(refunds).not.toHaveTextContent('Internal note');
  });

  it('shows a credit return as paid from account credit (Payments RC-1)', async () => {
    const withReturn = {
      ...detail,
      refunds: [
        {
          id: 'a0000000000000000000000000000002',
          payment_reference: null,
          state: 'completed',
          destination: 'credit',
          reason: 'provisioning_failed',
          amount_minor: 1_075_000,
          currency: 'NGN',
          credit_note_id: 'c4000000000000000000000000000002',
          credit_note_number: 'CN-2026-000002',
          failure_reason: null,
          requested_at: '2026-12-09T10:00:00+00:00',
          completed_at: '2026-12-09T10:00:00+00:00',
          automatic: true,
        },
      ],
    };
    const user = userEvent.setup();
    render(<OrdersPage fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: withReturn } })} />);
    await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));

    const refunds = await screen.findByRole('table', { name: 'Refunds on this order, newest first' });
    expect(refunds).toHaveTextContent('Paid from account credit');
    expect(refunds).toHaveTextContent('₦10,750.00');
    expect(refunds).toHaveTextContent('CN-2026-000002');
  });

  it('downloads the invoice and credit note PDFs (INV-005)', async () => {
    const withNote = {
      ...detail,
      refunds: [
        {
          id: 'a0000000000000000000000000000001',
          payment_reference: 'PXC-01JEXAMP00000000000000000Z',
          state: 'approved',
          destination: 'gateway',
          reason: 'customer_request',
          amount_minor: 1_000,
          currency: 'NGN',
          credit_note_id: 'c4000000000000000000000000000001',
          credit_note_number: 'CN-2026-000001',
          failure_reason: null,
          requested_at: '2026-12-09T10:00:00+00:00',
          completed_at: null,
        },
      ],
    };
    const json = api({ 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: withNote } });
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (path.startsWith('/admin-api/v1/orders/invoice/pdf')) return Promise.resolve(new Response('%PDF-1.4', { status: 200, headers: { 'content-type': 'application/pdf' } }));
      if (path.startsWith('/admin-api/v1/orders/credit-note/pdf')) return Promise.resolve(new Response('{}', { status: 503, headers: { 'content-type': 'application/problem+json' } }));
      return json(path, init);
    }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
    const createObjectURL = vi.fn(() => 'blob:pdf');
    Object.assign(URL, { createObjectURL, revokeObjectURL: vi.fn() });
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined);
    const user = userEvent.setup();
    render(<OrdersPage fetchImpl={fetchImpl} />);
    await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));

    await user.click(await screen.findByRole('button', { name: 'Download invoice PXC-2026-000002 as PDF' }));
    expect(fetchImpl).toHaveBeenCalledWith(`/admin-api/v1/orders/invoice/pdf?id=${ORDER_ID}`, expect.objectContaining({ credentials: 'same-origin' }));
    expect(createObjectURL).toHaveBeenCalledTimes(1);
    expect(click).toHaveBeenCalledTimes(1);

    await user.click(screen.getByRole('button', { name: 'Download credit note CN-2026-000001 as PDF' }));
    expect(fetchImpl).toHaveBeenCalledWith('/admin-api/v1/orders/credit-note/pdf?id=c4000000000000000000000000000001', expect.anything());
    expect(await screen.findByText('PDF downloads are not available yet. Please try again later.')).toHaveAttribute('role', 'alert');
    expect(click).toHaveBeenCalledTimes(1);
    click.mockRestore();
  });

  it('shows refunds made outside PaxofiCloud with a warning, and skips a malformed row', async () => {
    const user = userEvent.setup();
    const withOutside = {
      ...detail,
      outside_refunds: [
        { payment_reference: 'PXC-01JEXAMP00000000000000000Z', gateway: 'paystack', gateway_refund_id: '18734562', amount_minor: 1_978_000, currency: 'NGN', status: 'pending', first_seen_at: '2026-12-09T10:00:00+00:00' },
        { payment_reference: 'PXC-01JEXAMP00000000000000000Z', gateway: 'paystack', gateway_refund_id: '18734563', amount_minor: 100, currency: 'NGN', status: 'reversed', first_seen_at: '2026-12-09T10:00:00+00:00' },
      ],
    };
    const fetchImpl = api({
      'GET /admin-api/v1/orders': { status: 200, body: list() },
      'GET /admin-api/v1/orders/detail': { status: 200, body: withOutside },
    });
    render(<OrdersPage fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));

    expect(await screen.findByText(/refunded on this order from a payment gateway/)).toBeInTheDocument();
    const table = screen.getByRole('table', { name: 'Refunds made outside PaxofiCloud' });
    expect(table).toHaveTextContent('18734562');
    expect(table).toHaveTextContent('₦19,780.00');
    expect(table).toHaveTextContent('Processing');
    expect(table).not.toHaveTextContent('18734563');
  });

  it('shows no outside refunds card when there are none', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({
      'GET /admin-api/v1/orders': { status: 200, body: list() },
      'GET /admin-api/v1/orders/detail': { status: 200, body: detail },
    });
    render(<OrdersPage fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));

    expect(await screen.findByRole('heading', { name: /Order PXO-2026-000002/ })).toBeInTheDocument();
    expect(screen.queryByRole('table', { name: 'Refunds made outside PaxofiCloud' })).not.toBeInTheDocument();
  });

  it('shows each line’s provisioning job with its state, result and timeline, and skips a malformed job', async () => {
    const user = userEvent.setup();
    const withJobs = {
      ...detail,
      provisioning: [
        {
          id: 'j1', line_no: 1, domain: 'paxofi-test.com', kind: 'domain_register', state: 'retry_wait', attempts: 2, uncertain: true,
          next_attempt_at: '2026-12-09T10:05:00+00:00', last_code: 'rate_limited', provider_ref: null,
          events: [
            { at: '2026-12-09T10:00:00+00:00', event: 'created', attempt: 0, code: null },
            { at: '2026-12-09T10:00:01+00:00', event: 'lease_expired', attempt: 1, code: 'worker_lost' },
          ],
        },
        { id: 'j2', line_no: 2, domain: 'paxofi-test.ng', kind: 'domain_register', state: 'deleted', attempts: 0, events: [] },
      ],
    };
    const fetchImpl = api({
      'GET /admin-api/v1/orders': { status: 200, body: list() },
      'GET /admin-api/v1/orders/detail': { status: 200, body: withJobs },
    });
    render(<OrdersPage fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));

    const table = await screen.findByRole('table', { name: 'Provisioning jobs for this order, by line' });
    expect(table).toHaveTextContent('paxofi-test.com');
    expect(table).toHaveTextContent('Retrying');
    expect(table).toHaveTextContent('May have reached the registrar');
    expect(table).toHaveTextContent('rate_limited');
    expect(table).toHaveTextContent('lease expired (attempt 1)');
    expect(table).not.toHaveTextContent('paxofi-test.ng');
  });

  it('says nothing is provisioned until payment when an order has no jobs', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({
      'GET /admin-api/v1/orders': { status: 200, body: list() },
      'GET /admin-api/v1/orders/detail': { status: 200, body: detail },
    });
    render(<OrdersPage fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));

    expect(await screen.findByText('Nothing is provisioned until the order is paid.')).toBeInTheDocument();
  });

  it('shows what the automatic refund of undelivered lines did (PV-40)', async () => {
    const user = userEvent.setup();
    const refund = {
      id: 'a0000000000000000000000000000009',
      payment_reference: 'PXC-01JEXAMP00000000000000000Z',
      state: 'approved',
      destination: 'gateway',
      reason: 'provisioning_failed',
      amount_minor: 2_150_000,
      currency: 'NGN',
      credit_note_id: null,
      credit_note_number: 'CN-2026-000003',
      failure_reason: null,
      requested_at: '2026-12-11T10:00:00+00:00',
      completed_at: null,
      automatic: true,
    };
    const compensated = {
      ...detail,
      refunds: [refund],
      compensation: { outcome: 'requested', code: null, refund_id: refund.id, amount_minor: 2_150_000, currency: 'NGN', created_at: '2026-12-11T10:00:00+00:00' },
    };
    const fetchImpl = api({ 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: compensated } });
    render(<OrdersPage fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));

    expect(await screen.findByText(/Lines that could not be delivered were refunded automatically/)).toHaveTextContent('₦21,500.00');
    expect(screen.getByText('Automatic: lines not delivered')).toBeInTheDocument();
  });

  it('says in plain words when an automatic refund was left to staff, and ignores a malformed one', async () => {
    const user = userEvent.setup();
    const left = { ...detail, compensation: { outcome: 'needs_staff', code: 'refund_exists', refund_id: null, amount_minor: null, currency: null, created_at: '2026-12-11T10:00:00+00:00' } };
    const fetchImpl = api({ 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: left } });
    const { unmount } = render(<OrdersPage fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));

    const status = await screen.findByText(/This payment already had a refund/);
    expect(status.closest('p')).toHaveTextContent('Needs staff:');
    expect(status.closest('p')).toHaveTextContent('refund_exists');
    unmount();

    const bad = { ...detail, compensation: { outcome: 'paid_out', created_at: '2026-12-11T10:00:00+00:00' } };
    render(<OrdersPage fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: bad } })} />);
    await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
    await screen.findByText('Nothing is provisioned until the order is paid.');
    expect(screen.queryByText(/Needs staff:/)).not.toBeInTheDocument();
    expect(screen.queryByText(/refunded automatically/)).not.toBeInTheDocument();
  });

  it('says when an order does not exist', async () => {
    const user = userEvent.setup();
    render(
      <OrdersPage
        fetchImpl={api({
          'GET /admin-api/v1/orders': { status: 200, body: list() },
          'GET /admin-api/v1/orders/detail': { status: 404, body: { code: 'not_found' } },
        })}
      />,
    );

    await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));

    expect(await screen.findByText('That order does not exist.')).toBeInTheDocument();
  });
  describe('Refund this payment', () => {
    const refundable = { ...detail, attempts: [{ ...detail.attempts[0], state: 'succeeded', refundable_minor: 2_012_818 }], refunds: [] };
    const member = (permissions: string[]) => ({ csrfToken: 'c'.repeat(43), permissions } as StaffSession);
    const refundsSetup = {
      can_approve: false,
      threshold_minor: { NGN: 50_000_000, USD: 50_000 },
      reasons: [{ code: 'customer_request', label: 'Customer request' }],
      refunds: [],
    };

    it('is offered only to members with refund access, on a payment with money left to refund', async () => {
      const user = userEvent.setup();
      const routes = { 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: refundable } };
      const { unmount } = render(<OrdersPage fetchImpl={api(routes)} session={member(['customer.view'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await screen.findByRole('heading', { name: /Order PXO-2026-000002/ });
      expect(screen.queryByRole('button', { name: /Refund payment/ })).toBeNull();
      unmount();

      render(<OrdersPage fetchImpl={api({ ...routes, 'GET /admin-api/v1/orders/detail': { status: 200, body: { ...refundable, attempts: [{ ...refundable.attempts[0], refundable_minor: 0 }] } } })} session={member(['customer.view', 'billing.refund.issue'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await screen.findByRole('heading', { name: /Order PXO-2026-000002/ });
      expect(screen.queryByRole('button', { name: /Refund payment/ })).toBeNull();
    });

    it('opens the request form for that payment, keeps the amount within what is left, and reloads the order', async () => {
      const user = userEvent.setup();
      const fetchImpl = api({
        'GET /admin-api/v1/orders': { status: 200, body: list() },
        'GET /admin-api/v1/orders/detail': { status: 200, body: refundable },
        'GET /admin-api/v1/refunds': { status: 200, body: refundsSetup },
        'POST /admin-api/v1/refunds': { status: 200, body: { refund_id: 'a0000000000000000000000000000001', state: 'approved' } },
      });
      render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view', 'billing.refund.issue'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));

      await user.click(await screen.findByRole('button', { name: 'Refund payment PXC-01JEXAMP00000000000000000Z' }));
      const dialog = await screen.findByRole('dialog');
      expect(await within(dialog).findByLabelText('Payment reference')).toHaveValue('PXC-01JEXAMP00000000000000000Z');
      expect(within(dialog).getByLabelText('Payment reference')).toHaveAttribute('readonly');
      expect(within(dialog).getByLabelText('Amount (NGN)')).toHaveValue('20128.18');

      await user.clear(within(dialog).getByLabelText('Amount (NGN)'));
      await user.type(within(dialog).getByLabelText('Amount (NGN)'), '20128.19');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Request refund' }));
      expect(within(dialog).getByText(/Enter at most ₦20,128\.18/)).toBeInTheDocument();

      await user.clear(within(dialog).getByLabelText('Amount (NGN)'));
      await user.type(within(dialog).getByLabelText('Amount (NGN)'), '5000');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Request refund' }));

      expect(await screen.findByText(/sends it to the gateway within a few minutes/)).toBeInTheDocument();
      const post = fetchImpl.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST');
      expect(JSON.parse(String((post?.[1] as RequestInit).body))).toMatchObject({ payment_reference: 'PXC-01JEXAMP00000000000000000Z', amount_minor: 500_000, destination: 'gateway' });
      await waitFor(() => expect(fetchImpl.mock.calls.filter(([p]) => String(p).startsWith('/admin-api/v1/orders/detail'))).toHaveLength(2));
    });
  });

  describe('Check the gateway for refunds (Payments ER-7, ER-8)', () => {
    const member = (permissions: string[]) => ({ csrfToken: 'c'.repeat(43), permissions } as StaffSession);
    const paid = { ...detail, attempts: [{ ...detail.attempts[0], state: 'succeeded', refundable_minor: 2_012_818 }], refunds: [] };
    const label = 'Check the gateway for refunds on PXC-01JEXAMP00000000000000000Z';

    it('is offered only with refund access, and only on a paid payment with a gateway transaction', async () => {
      const user = userEvent.setup();
      const routes = { 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: paid } };
      const first = render(<OrdersPage fetchImpl={api(routes)} session={member(['customer.view'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await screen.findByRole('heading', { name: /Order PXO-2026-000002/ });
      expect(screen.queryByRole('button', { name: label })).toBeNull();
      first.unmount();

      const unpaid = { ...paid, attempts: [{ ...paid.attempts[0], state: 'amount_mismatch' }] };
      render(<OrdersPage fetchImpl={api({ ...routes, 'GET /admin-api/v1/orders/detail': { status: 200, body: unpaid } })} session={member(['customer.view', 'billing.refund.issue'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await screen.findByRole('heading', { name: /Order PXO-2026-000002/ });
      expect(screen.queryByRole('button', { name: label })).toBeNull();
    });

    it('queues a check, says so and reloads the order', async () => {
      const user = userEvent.setup();
      const fetchImpl = api({
        'GET /admin-api/v1/orders': { status: 200, body: list() },
        'GET /admin-api/v1/orders/detail': { status: 200, body: paid },
        'POST /admin-api/v1/refunds/external-check': { status: 200, body: { status: 'queued' } },
      });
      render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view', 'billing.refund.issue'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await user.click(await screen.findByRole('button', { name: label }));

      expect(await screen.findByText(/A gateway check for PXC-01JEXAMP00000000000000000Z is queued/)).toBeInTheDocument();
      const post = fetchImpl.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST');
      expect(JSON.parse(String((post?.[1] as RequestInit).body))).toEqual({ payment_reference: 'PXC-01JEXAMP00000000000000000Z' });
      await waitFor(() => expect(fetchImpl.mock.calls.filter(([p]) => String(p).startsWith('/admin-api/v1/orders/detail'))).toHaveLength(2));
    });

    it('explains a refusal and a throttle', async () => {
      const user = userEvent.setup();
      const routes = { 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: paid } };
      const first = render(
        <OrdersPage
          fetchImpl={api({ ...routes, 'POST /admin-api/v1/refunds/external-check': { status: 409, body: { code: 'payment_not_checkable' } } })}
          session={member(['customer.view', 'billing.refund.issue'])}
        />,
      );
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await user.click(await screen.findByRole('button', { name: label }));
      expect(await screen.findByText(/Only a paid payment with a gateway transaction can be checked/)).toBeInTheDocument();
      first.unmount();

      render(
        <OrdersPage
          fetchImpl={api({ ...routes, 'POST /admin-api/v1/refunds/external-check': { status: 429, body: { code: 'throttled' } } })}
          session={member(['customer.view', 'billing.refund.issue'])}
        />,
      );
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await user.click(await screen.findByRole('button', { name: label }));
      expect(await screen.findByText(/Too many checks asked for/)).toBeInTheDocument();
    });

    it('shows the last check outcome in words', async () => {
      const user = userEvent.setup();
      const checked = {
        ...paid,
        attempts: [
          {
            ...paid.attempts[0],
            refund_check: { queued: false, requested_at: '2026-12-10T08:59:00+00:00', last_checked_at: '2026-12-10T09:00:00+00:00', last_result: 'failed', last_error: 'transport' },
          },
        ],
      };
      render(<OrdersPage fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: checked } })} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(await screen.findByText(/the gateway did not answer \(transport\)/)).toBeInTheDocument();
    });
  });

  describe('Record an outside refund (Payments ER-10, ER-11)', () => {
    const member = (permissions: string[]) => ({ csrfToken: 'c'.repeat(43), permissions } as StaffSession);
    const outside = { payment_reference: 'PXC-01JEXAMP00000000000000000Z', gateway: 'paystack', gateway_refund_id: '18734562', amount_minor: 1_978_000, currency: 'NGN', status: 'completed', first_seen_at: '2026-12-09T10:00:00+00:00', recorded_credit_note: null };
    const withOutside = { ...detail, outside_refunds: [outside] };
    const setup = { can_approve: true, threshold_minor: { NGN: 5_000_000, USD: 10_000 }, reasons: [{ code: 'customer_request', label: 'Customer asked' }, { code: 'duplicate_payment', label: 'Paid twice' }], refunds: [] };
    const label = 'Record refund 18734562';

    it('marks an order with an unrecorded outside refund on the list', async () => {
      render(<OrdersPage fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 200, body: { ...list(), orders: [{ ...row, outside_refund: true }] } } })} />);
      expect(await screen.findByText('Outside refund')).toBeInTheDocument();
    });

    it('marks an order with a job that needs staff on the list (provisioning PV-48)', async () => {
      render(<OrdersPage fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 200, body: { ...list(), orders: [{ ...row, needs_staff: true }] } } })} />);
      expect(await screen.findByText('Needs staff')).toBeInTheDocument();
    });

    it('marks an order whose refund failed, even when the invoice says refunded', async () => {
      render(<OrdersPage fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 200, body: { ...list(), orders: [{ ...row, invoice_status: 'refunded', refund_failed: true }] } } })} />);
      expect(await screen.findByText('Refund failed')).toBeInTheDocument();
      expect(screen.getByText('Refunded')).toBeInTheDocument();
    });

    it('shows no needs-staff badge otherwise', async () => {
      render(<OrdersPage fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 200, body: list() } })} />);
      expect(await screen.findByRole('button', { name: 'PXO-2026-000002' })).toBeInTheDocument();
      expect(screen.queryByText('Needs staff')).toBeNull();
    });

    it('is offered only to members who may refund, and only for a completed refund', async () => {
      const user = userEvent.setup();
      const routes = { 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: withOutside } };
      const first = render(<OrdersPage fetchImpl={api(routes)} session={member(['customer.view'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(await screen.findByText('Not recorded')).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: label })).toBeNull();
      first.unmount();

      const pending = { ...detail, outside_refunds: [{ ...outside, status: 'pending' }] };
      render(<OrdersPage fetchImpl={api({ ...routes, 'GET /admin-api/v1/orders/detail': { status: 200, body: pending } })} session={member(['customer.view', 'billing.refund.issue'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(await screen.findByText('Wait until completed')).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: label })).toBeNull();
    });

    it('sends it for a second approver with a reason and a code, and reloads', async () => {
      const user = userEvent.setup();
      const fetchImpl = api({
        'GET /admin-api/v1/orders': { status: 200, body: list() },
        'GET /admin-api/v1/orders/detail': { status: 200, body: withOutside },
        'GET /admin-api/v1/refunds': { status: 200, body: setup },
        'POST /admin-api/v1/refunds/record-external': { status: 200, body: { refund_id: 'a0000000000000000000000000000001', state: 'pending_approval', credit_note_number: null } },
      });
      render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view', 'billing.refund.issue'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await user.click(await screen.findByRole('button', { name: label }));
      const dialog = await screen.findByRole('dialog');
      await within(dialog).findByLabelText('Reason');
      await user.click(within(dialog).getByRole('button', { name: 'Send for approval' }));
      expect(await within(dialog).findByRole('alert')).toBeInTheDocument();

      await user.selectOptions(within(dialog).getByLabelText('Reason'), 'duplicate_payment');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Send for approval' }));

      expect(await screen.findByText(/Sent for approval. Another staff member with refund approval must approve it/)).toBeInTheDocument();
      const post = fetchImpl.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST');
      expect(JSON.parse(String((post?.[1] as RequestInit).body))).toEqual({ gateway: 'paystack', gateway_refund_id: '18734562', reason: 'duplicate_payment', note: null, code: '123456' });
      await waitFor(() => expect(fetchImpl.mock.calls.filter(([p]) => String(p).startsWith('/admin-api/v1/orders/detail'))).toHaveLength(2));
    });

    it('explains a refusal, and shows a recorded refund with its credit note and no warning', async () => {
      const user = userEvent.setup();
      const routes = {
        'GET /admin-api/v1/orders': { status: 200, body: list() },
        'GET /admin-api/v1/orders/detail': { status: 200, body: withOutside },
        'GET /admin-api/v1/refunds': { status: 200, body: setup },
        'POST /admin-api/v1/refunds/record-external': { status: 409, body: { code: 'not_recordable' } },
      };
      const first = render(<OrdersPage fetchImpl={api(routes)} session={member(['customer.view', 'billing.refund.issue'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await user.click(await screen.findByRole('button', { name: label }));
      const dialog = await screen.findByRole('dialog');
      await within(dialog).findByLabelText('Reason');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Send for approval' }));
      expect(await within(dialog).findByText(/not yet recorded, can be recorded/)).toBeInTheDocument();
      first.unmount();

      const recorded = { ...detail, outside_refunds: [{ ...outside, recorded_credit_note: 'CN-2026-000002' }] };
      render(<OrdersPage fetchImpl={api({ ...routes, 'GET /admin-api/v1/orders/detail': { status: 200, body: recorded } })} session={member(['customer.view', 'billing.refund.issue'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(await screen.findByText('Recorded as CN-2026-000002')).toBeInTheDocument();
      expect(screen.queryByText(/refunded on this order from a payment gateway/)).toBeNull();
    });

    it('shows a refund waiting for its second approver without the button', async () => {
      const user = userEvent.setup();
      const waiting = { ...detail, outside_refunds: [{ ...outside, awaiting_approval: true }] };
      render(<OrdersPage fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: waiting } })} session={member(['customer.view', 'billing.refund.issue'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(await screen.findByText('Waiting for a second approver')).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: label })).toBeNull();
    });
  });

  describe('Staff cancel actions (Payments SC-1 to SC-5)', () => {
    const member = (permissions: string[]) => ({ csrfToken: 'c'.repeat(43), permissions } as StaffSession);
    const unpaid = { ...detail, attempts: [{ ...detail.attempts[0], state: 'failed', refundable_minor: null }], refunds: [] };
    const routes = { 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: unpaid } };

    it('offers Cancel order only with refund access, on an unpaid order', async () => {
      const user = userEvent.setup();
      const first = render(<OrdersPage fetchImpl={api(routes)} session={member(['customer.view'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await screen.findByRole('heading', { name: /Order PXO-2026-000002/ });
      expect(screen.queryByRole('button', { name: 'Cancel order' })).toBeNull();
      first.unmount();

      const paid = { ...unpaid, order: { ...unpaid.order, status: 'paid' }, invoice: { ...unpaid.invoice, status: 'paid' } };
      render(<OrdersPage fetchImpl={api({ ...routes, 'GET /admin-api/v1/orders/detail': { status: 200, body: paid } })} session={member(['customer.view', 'billing.refund.issue'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await screen.findByRole('heading', { name: /Order PXO-2026-000002/ });
      expect(screen.queryByRole('button', { name: 'Cancel order' })).toBeNull();
    });

    it('cancels with a reason and a fresh code, then reloads the order', async () => {
      const user = userEvent.setup();
      const fetchImpl = api({ ...routes, 'POST /admin-api/v1/orders/cancel': { status: 200, body: { status: 'cancelled' } } });
      render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view', 'billing.refund.issue'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await user.click(await screen.findByRole('button', { name: 'Cancel order' }));

      const dialog = await screen.findByRole('dialog');
      expect(within(dialog).getByText(/the reason is not sent to them/)).toBeInTheDocument();
      await user.selectOptions(within(dialog).getByLabelText('Reason'), 'duplicate_order');
      await user.click(within(dialog).getByRole('button', { name: 'Cancel order' }));
      expect(within(dialog).getByText(/Enter the 6-digit code/)).toBeInTheDocument();

      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Cancel order' }));

      expect(await screen.findByText(/Order PXO-2026-000002 is cancelled and its invoice too/)).toBeInTheDocument();
      const post = fetchImpl.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST');
      expect(JSON.parse(String((post?.[1] as RequestInit).body))).toEqual({ order_id: ORDER_ID, reason: 'duplicate_order', code: '123456' });
      await waitFor(() => expect(fetchImpl.mock.calls.filter(([p]) => String(p).startsWith('/admin-api/v1/orders/detail'))).toHaveLength(2));
    });

    it('explains a payment in progress', async () => {
      const user = userEvent.setup();
      render(
        <OrdersPage
          fetchImpl={api({ ...routes, 'POST /admin-api/v1/orders/cancel': { status: 409, body: { code: 'payment_in_progress' } } })}
          session={member(['customer.view', 'billing.refund.issue'])}
        />,
      );
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await user.click(await screen.findByRole('button', { name: 'Cancel order' }));
      const dialog = await screen.findByRole('dialog');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Cancel order' }));
      expect(await within(dialog).findByText(/still in progress/)).toBeInTheDocument();
    });

    it('opens the refund form for the full amount on a paid order', async () => {
      const user = userEvent.setup();
      const paid = {
        ...detail,
        order: { ...detail.order, status: 'paid' },
        invoice: { ...detail.invoice, status: 'paid' },
        attempts: [{ ...detail.attempts[0], state: 'succeeded', refundable_minor: 2_012_818 }],
        refunds: [],
      };
      render(
        <OrdersPage
          fetchImpl={api({
            'GET /admin-api/v1/orders': { status: 200, body: list() },
            'GET /admin-api/v1/orders/detail': { status: 200, body: paid },
            'GET /admin-api/v1/refunds': { status: 200, body: { can_approve: false, threshold_minor: { NGN: 50_000_000, USD: 50_000 }, reasons: [{ code: 'customer_request', label: 'Customer request' }], refunds: [] } },
          })}
          session={member(['customer.view', 'billing.refund.issue'])}
        />,
      );
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(screen.queryByRole('button', { name: 'Cancel order' })).toBeNull();
      await user.click(await screen.findByRole('button', { name: 'Cancel and refund in full' }));
      const dialog = await screen.findByRole('dialog');
      expect(await within(dialog).findByLabelText('Amount (NGN)')).toHaveValue('20128.18');
    });
  });

  describe('Release a held order (Provisioning PV-60 to PV-65)', () => {
    const member = (permissions: string[]) => ({ csrfToken: 'c'.repeat(43), permissions } as StaffSession);
    const held = {
      ...detail,
      order: { ...detail.order, status: 'fraud_review', flagged_for_review: true, billing_country: 'GB', visitor_country: 'NG' },
      invoice: { ...detail.invoice, status: 'paid' },
      provisioning: [],
    };
    const routes = { 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: held } };

    it('offers the release only with the provisioning role, on a held order with a paid invoice', async () => {
      const user = userEvent.setup();
      const first = render(<OrdersPage fetchImpl={api(routes)} session={member(['customer.view', 'billing.refund.issue'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(await screen.findByText(/Held for fraud review/)).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Release for delivery' })).toBeNull();
      first.unmount();

      const refunded = { ...held, invoice: { ...held.invoice, status: 'refunded' } };
      const second = render(<OrdersPage fetchImpl={api({ ...routes, 'GET /admin-api/v1/orders/detail': { status: 200, body: refunded } })} session={member(['customer.view', 'provisioning.job.manage'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await screen.findByRole('heading', { name: /Order PXO-2026-000002/ });
      expect(screen.queryByRole('button', { name: 'Release for delivery' })).toBeNull();
      second.unmount();

      render(<OrdersPage fetchImpl={api(routes)} session={member(['customer.view', 'provisioning.job.manage'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(await screen.findByRole('button', { name: 'Release for delivery' })).toBeInTheDocument();
    });

    it('releases with a reason and a fresh code, then reloads the order', async () => {
      const user = userEvent.setup();
      const fetchImpl = api({ ...routes, 'POST /admin-api/v1/orders/release': { status: 200, body: { status: 'fulfilling', jobs: 1 } } });
      render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view', 'provisioning.job.manage'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await user.click(await screen.findByRole('button', { name: 'Release for delivery' }));

      const dialog = await screen.findByRole('dialog');
      expect(within(dialog).getByText(/billing country \(GB\)/)).toBeInTheDocument();
      expect(within(dialog).getByText(/\(NG\)/)).toBeInTheDocument();
      await user.selectOptions(within(dialog).getByLabelText('Reason'), 'payment_confirmed');
      await user.click(within(dialog).getByRole('button', { name: 'Release for delivery' }));
      expect(within(dialog).getByText(/Enter the 6-digit code/)).toBeInTheDocument();
      expect(fetchImpl.mock.calls.some(([, init]) => (init as RequestInit | undefined)?.method === 'POST')).toBe(false);

      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Release for delivery' }));

      expect(await screen.findByText(/Order PXO-2026-000002 is released/)).toBeInTheDocument();
      const post = fetchImpl.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST');
      expect(String(post?.[0])).toBe('/admin-api/v1/orders/release');
      expect(JSON.parse(String((post?.[1] as RequestInit).body))).toEqual({ order_id: ORDER_ID, reason: 'payment_confirmed', code: '123456' });
      await waitFor(() => expect(fetchImpl.mock.calls.filter(([p]) => String(p).startsWith('/admin-api/v1/orders/detail'))).toHaveLength(2));
    });

    it('explains a refund that blocks the release', async () => {
      const user = userEvent.setup();
      render(
        <OrdersPage
          fetchImpl={api({ ...routes, 'POST /admin-api/v1/orders/release': { status: 409, body: { code: 'refund_open' } } })}
          session={member(['customer.view', 'provisioning.job.manage'])}
        />,
      );
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await user.click(await screen.findByRole('button', { name: 'Release for delivery' }));
      const dialog = await screen.findByRole('dialog');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Release for delivery' }));
      expect(await within(dialog).findByText(/Cancel that refund first/)).toBeInTheDocument();
    });

    it('shows the plan, period and domain source of a hosting line, and no registrar (HO-7)', async () => {
      const user = userEvent.setup();
      const hosted = { ...detail, lines: [detail.lines[0], { ...detail.lines[0], kind: 'hosting_create', years: 0, registrar: '', hosting: { plan: 'Starter', cycle: 'annual', domain_source: 'outside' } }] };
      render(<OrdersPage fetchImpl={api({ ...routes, 'GET /admin-api/v1/orders/detail': { status: 200, body: hosted } })} session={member(['customer.view'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      const row = (await screen.findByText('Starter hosting, 1 year · domain held elsewhere')).closest('tr');
      expect(within(row as HTMLElement).getAllByText('—')).toHaveLength(3);
    });

    it('names a hosting renewal as one (HO-44)', async () => {
      const user = userEvent.setup();
      const renewed = { ...detail, lines: [{ ...detail.lines[0], kind: 'hosting_renew', years: 0, registrar: '', hosting: { plan: 'Starter', cycle: 'annual', domain_source: 'account' } }] };
      render(<OrdersPage fetchImpl={api({ ...routes, 'GET /admin-api/v1/orders/detail': { status: 200, body: renewed } })} session={member(['customer.view'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(await screen.findByText(/^Renewal of Starter hosting, 1 year/)).toBeInTheDocument();
    });

    it('explains a held transfer in as the staff check every transfer gets, not a country mismatch (PV-287)', async () => {
      const user = userEvent.setup();
      const transfer = { ...held, order: { ...held.order, billing_country: 'NG', visitor_country: 'NG' }, lines: [{ ...detail.lines[0], kind: 'domain_transfer_in' }] };
      render(
        <OrdersPage
          fetchImpl={api({ ...routes, 'GET /admin-api/v1/orders/detail': { status: 200, body: transfer } })}
          session={member(['customer.view', 'provisioning.job.manage'])}
        />,
      );
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(await screen.findByText(/Every domain transfer in is held for a staff check/)).toBeInTheDocument();
      expect(screen.queryByText(/flagged for review when it was placed/)).toBeNull();
      await user.click(screen.getByRole('button', { name: 'Release for delivery' }));
      const dialog = await screen.findByRole('dialog');
      expect(within(dialog).getByText(/checked by a person before it starts/)).toBeInTheDocument();
      expect(within(dialog).queryByText(/lower tax rate/)).toBeNull();
    });

    it('shows the transfer check signals, flagging what differs, without refusing anything (PV-341, PV-342)', async () => {
      const user = userEvent.setup();
      const transfer = {
        ...held,
        lines: [{ ...detail.lines[0], kind: 'domain_transfer_in' }],
        transfer_check: { account_created_at: '2026-12-20T08:00:00+00:00', first_paid_order: true, billing_country: 'NG', ip_country: 'GB', transfers_in_24h: 5, domains_on_hold: 1 },
      };
      render(
        <OrdersPage
          fetchImpl={api({ ...routes, 'GET /admin-api/v1/orders/detail': { status: 200, body: transfer } })}
          session={member(['customer.view', 'provisioning.job.manage'])}
        />,
      );
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      const signals = await screen.findByLabelText('Transfer check signals');
      expect(signals).toHaveTextContent('NG / GB');
      expect(within(signals).getByText('Different')).toBeInTheDocument();
      expect(within(signals).getByText('Many')).toBeInTheDocument();
      expect(within(signals).getByText('Yes')).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Release for delivery' })).toBeEnabled();
    });
  });

  describe('Staff actions on provisioning jobs (Provisioning PV-25 to PV-32)', () => {
    const member = (permissions: string[]) => ({ csrfToken: 'c'.repeat(43), permissions } as StaffSession);
    const JOB_ID = 'f1000000000000000000000000000001';
    const job = (over: Record<string, unknown>) => ({
      id: JOB_ID, line_no: 1, domain: 'paxofi-test.com.ng', kind: 'domain_register', state: 'needs_staff', attempts: 6, uncertain: false,
      loss_approved: false, actions: ['retry', 'approve_price', 'give_up'], next_attempt_at: null, last_code: 'loss_hold', provider_ref: null, events: [],
      ...over,
    });
    const routes = (j: Record<string, unknown>) => ({
      'GET /admin-api/v1/orders': { status: 200, body: list() },
      'GET /admin-api/v1/orders/detail': { status: 200, body: { ...detail, provisioning: [job(j)] } },
    });

    it('explains the code in plain words and offers the actions only with the provisioning role', async () => {
      const user = userEvent.setup();
      const first = render(<OrdersPage fetchImpl={api(routes({}))} session={member(['customer.view'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      const table = await screen.findByRole('table', { name: 'Provisioning jobs for this order, by line' });
      expect(table).toHaveTextContent('The registrar now costs more than the customer paid');
      expect(table).toHaveTextContent('loss_hold');
      expect(within(table).queryByRole('button', { name: 'Retry' })).toBeNull();
      first.unmount();

      render(<OrdersPage fetchImpl={api(routes({ actions: ['retry', 'delete', 'give_up'] }))} session={member(['customer.view', 'provisioning.job.manage'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      const again = await screen.findByRole('table', { name: 'Provisioning jobs for this order, by line' });
      expect(within(again).getByRole('button', { name: 'Retry' })).toBeInTheDocument();
      expect(within(again).getByRole('button', { name: 'Give up' })).toBeInTheDocument();
      expect(within(again).queryByRole('button', { name: 'Approve the price' })).toBeNull();
      expect(within(again).getAllByRole('button')).toHaveLength(2);
    });

    it('switches a public line to WHOIS privacy with a reason and a fresh code (PV-108)', async () => {
      const user = userEvent.setup();
      const publicLine = { domain: 'paxofi-test.com.ng', years: 1, price_minor: 1_650_000, tax_minor: 123_750, total_minor: 1_773_750, registrar: 'namecheap', whois_privacy: 'public', whois_staff_private: false };
      const fetchImpl = api({
        'GET /admin-api/v1/orders': { status: 200, body: list() },
        'GET /admin-api/v1/orders/detail': { status: 200, body: { ...detail, lines: [publicLine], provisioning: [job({})] } },
        'POST /admin-api/v1/orders/jobs/make-private': { status: 200, body: { privacy: 'private' } },
      });
      render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view', 'provisioning.job.manage'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(await screen.findByText('Public (customer agreed)')).toBeInTheDocument();
      await user.click(screen.getByRole('button', { name: 'Make WHOIS private' }));

      const dialog = await screen.findByRole('dialog');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Make WHOIS private' }));
      expect(await within(dialog).findByText(/Give a reason/)).toBeInTheDocument();
      await user.type(within(dialog).getByLabelText('Reason'), '  Customer asked by email  ');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Make WHOIS private' }));

      expect(await screen.findByText(/paxofi-test.com.ng will be registered with WHOIS privacy/)).toBeInTheDocument();
      const post = fetchImpl.mock.calls.find(([p]) => String(p).endsWith('/orders/jobs/make-private'));
      expect(JSON.parse(String((post?.[1] as RequestInit).body))).toEqual({ job_id: JOB_ID, reason: 'Customer asked by email', code: '123456' });
    });

    it('shows the registrar a failover moved a line to, and the one it was priced at (PV-318)', async () => {
      const user = userEvent.setup();
      const line = { domain: 'paxofi-test.com', years: 1, price_minor: 1_650_000, tax_minor: 123_750, total_minor: 1_773_750, whois_privacy: 'private', whois_staff_private: false };
      render(
        <OrdersPage
          fetchImpl={api({
            'GET /admin-api/v1/orders': { status: 200, body: list() },
            'GET /admin-api/v1/orders/detail': {
              status: 200,
              body: { ...detail, lines: [{ ...line, registrar: 'namecheap', priced_registrar: 'domainnameapi' }, { ...line, domain: 'paxofi-stay.com', registrar: 'spaceship', priced_registrar: null }] },
            },
          })}
          session={member(['customer.view'])}
        />,
      );
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      const moved = (await screen.findByText('paxofi-test.com')).closest('tr') as HTMLElement;
      expect(moved).toHaveTextContent('namecheap');
      expect(within(moved).getByText('Moved from domainnameapi (registrar was down)')).toBeInTheDocument();
      const stayed = screen.getByText('paxofi-stay.com').closest('tr') as HTMLElement;
      expect(within(stayed).queryByText(/Moved from/)).toBeNull();
    });

    it('does not offer WHOIS privacy on a private line or an uncertain job', async () => {
      const user = userEvent.setup();
      const line = { domain: 'paxofi-test.com.ng', years: 1, price_minor: 1_650_000, tax_minor: 123_750, total_minor: 1_773_750, registrar: 'namecheap', whois_privacy: 'private', whois_staff_private: true };
      const first = render(
        <OrdersPage
          fetchImpl={api({ 'GET /admin-api/v1/orders': { status: 200, body: list() }, 'GET /admin-api/v1/orders/detail': { status: 200, body: { ...detail, lines: [line], provisioning: [job({})] } } })}
          session={member(['customer.view', 'provisioning.job.manage'])}
        />,
      );
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(await screen.findByText('Private (set by staff)')).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Make WHOIS private' })).toBeNull();
      first.unmount();

      render(
        <OrdersPage
          fetchImpl={api({
            'GET /admin-api/v1/orders': { status: 200, body: list() },
            'GET /admin-api/v1/orders/detail': { status: 200, body: { ...detail, lines: [{ ...line, whois_privacy: 'public', whois_staff_private: false }], provisioning: [job({ uncertain: true })] } },
          })}
          session={member(['customer.view', 'provisioning.job.manage'])}
        />,
      );
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      expect(await screen.findByText('Public (customer agreed)')).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Make WHOIS private' })).toBeNull();
    });

    it('shows registered domains with their privacy and makes a public one private, never public (PV-123)', async () => {
      const user = userEvent.setup();
      const registered = (over: Record<string, unknown>) => ({
        id: 'f1000000000000000000000000000001',
        name: 'paxofi-test.com',
        expires_at: '2027-12-01T10:00:00+00:00',
        privacy: 'public',
        change: null,
        changeable: true,
        unchangeable_reason: null,
        registrar: 'spaceship',
        simulated: false,
        ...over,
      });
      const domains = [
        registered({}),
        registered({ id: 'f2000000000000000000000000000002', name: 'paxofi-test.com.ng', privacy: 'private', changeable: false, unchangeable_reason: 'registry', registrar: 'go54' }),
        registered({ id: 'f3000000000000000000000000000003', name: 'paxofi-other.com', change: { privacy: 'private', state: 'needs_staff', code: 'registrar_unauthorised', requested_at: '2026-12-14T09:00:00+00:00' } }),
      ];
      const fetchImpl = api({
        'GET /admin-api/v1/orders': { status: 200, body: list() },
        'GET /admin-api/v1/orders/detail': { status: 200, body: { ...detail, domains } },
        'POST /admin-api/v1/domains/make-private': { status: 200, body: { domain: registered({}) } },
      });
      const first = render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      const view = await screen.findByRole('table', { name: 'Domains registered from this order, with their WHOIS privacy and name servers' });
      expect(view).toHaveTextContent('Hidden by the .ng registry');
      expect(view).toHaveTextContent('registrar_unauthorised');
      expect(within(view).queryByRole('button')).toBeNull();
      first.unmount();

      // PV-359: from the console, each domain also leads to its DNS records.
      const openDns = vi.fn();
      const linked = render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view'])} initialOrder={detail.order.id} onOpenDns={openDns} />);
      await user.click(await screen.findByRole('button', { name: 'DNS records of paxofi-test.com.ng' }));
      expect(openDns).toHaveBeenCalledWith('paxofi-test.com.ng');
      linked.unmount();

      render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view', 'provisioning.job.manage'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      const table = await screen.findByRole('table', { name: 'Domains registered from this order, with their WHOIS privacy and name servers' });
      expect(within(table).getAllByRole('button', { name: 'Make WHOIS private' })).toHaveLength(2);
      expect(within(table).queryByRole('button', { name: /public/i })).toBeNull();
      await user.click(within(table).getAllByRole('button', { name: 'Make WHOIS private' })[0] as HTMLElement);

      const dialog = await screen.findByRole('dialog');
      await user.type(within(dialog).getByLabelText('Reason'), 'Customer asked by phone');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Make WHOIS private' }));

      expect(await screen.findByText(/paxofi-test.com will be made private at the registrar/)).toBeInTheDocument();
      const post = fetchImpl.mock.calls.find(([p]) => String(p).endsWith('/domains/make-private'));
      expect(JSON.parse(String((post?.[1] as RequestInit).body))).toEqual({ domain_id: 'f1000000000000000000000000000001', reason: 'Customer asked by phone', code: '123456' });
    });

    it('shows a domain gone at its registrar and a registrar expiry that differs from ours (PV-305, PV-306)', async () => {
      const user = userEvent.setup();
      const registered = (over: Record<string, unknown>) => ({
        id: 'f1000000000000000000000000000001',
        name: 'paxofi-test.com',
        expires_at: '2027-11-20T10:00:00+00:00',
        privacy: 'private',
        change: null,
        changeable: true,
        unchangeable_reason: null,
        registrar: 'namecheap',
        simulated: false,
        ...over,
      });
      const domains = [
        registered({ registry_expires_at: '2027-11-20T00:00:00+00:00', our_expires_at: '2027-12-01T10:00:00+00:00' }),
        registered({ id: 'f2000000000000000000000000000002', name: 'paxofi-gone.com', gone_at_registrar: true, our_expires_at: '2027-11-20T10:00:00+00:00' }),
        registered({ id: 'f3000000000000000000000000000003', name: 'paxofi-same.com', registry_expires_at: '2027-11-20T00:00:00+00:00', our_expires_at: '2027-11-20T10:00:00+00:00' }),
      ];
      const fetchImpl = api({
        'GET /admin-api/v1/orders': { status: 200, body: list() },
        'GET /admin-api/v1/orders/detail': { status: 200, body: { ...detail, domains } },
      });
      render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      const table = await screen.findByRole('table', { name: 'Domains registered from this order, with their WHOIS privacy and name servers' });
      const row = (name: string) => within(table).getByText(name).closest('tr') as HTMLElement;
      expect(within(row('paxofi-test.com')).getByText('Registrar expiry 2027-11-20')).toBeInTheDocument();
      expect(row('paxofi-test.com')).toHaveTextContent('ours 2027-12-01');
      expect(within(row('paxofi-test.com')).queryByText('Not at registrar')).toBeNull();
      expect(within(row('paxofi-gone.com')).getByText('Not at registrar')).toBeInTheDocument();
      expect(within(row('paxofi-same.com')).queryByText(/Registrar expiry/)).toBeNull();
    });

    it('places, records and lifts an abuse hold, and never offers the placer the lift (PV-336 to PV-339)', async () => {
      const user = userEvent.setup();
      const ME = 'b1000000000000000000000000000001';
      const registered = (over: Record<string, unknown>) => ({
        id: 'f1000000000000000000000000000001',
        name: 'paxofi-test.com',
        expires_at: '2027-11-20T10:00:00+00:00',
        privacy: 'public',
        change: null,
        changeable: true,
        unchangeable_reason: null,
        registrar: 'namecheap',
        simulated: false,
        ...over,
      });
      const hold = (placedBy: string) => ({
        id: 'h1000000000000000000000000000001',
        category: 'phishing',
        reason: 'Registrar report 4411',
        placed_by: placedBy,
        placed_at: '2026-12-21T09:00:00+00:00',
        registrar_hold_by: null,
        registrar_hold_at: null,
      });
      const domains = [
        registered({}),
        registered({ id: 'f2000000000000000000000000000002', name: 'paxofi-mine.com', suspended: 'phishing', abuse_hold: hold(ME) }),
        registered({ id: 'f3000000000000000000000000000003', name: 'paxofi-theirs.com', suspended: 'phishing', abuse_hold: hold('b2000000000000000000000000000002') }),
      ];
      const fetchImpl = api({
        'GET /admin-api/v1/orders': { status: 200, body: list() },
        'GET /admin-api/v1/orders/detail': { status: 200, body: { ...detail, domains } },
        'POST /admin-api/v1/domains/abuse-hold': { status: 200, body: { abuse_hold: hold(ME) } },
        'POST /admin-api/v1/domains/abuse-hold/release': { status: 409, body: { type: 'about:blank', title: 'second_person_required', status: 409, code: 'second_person_required' } },
      });
      const abuse = { ...member(['customer.view', 'service.suspend.abuse', 'provisioning.job.manage']), id: ME } as StaffSession;
      render(<OrdersPage fetchImpl={fetchImpl} session={abuse} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      const table = await screen.findByRole('table', { name: 'Domains registered from this order, with their WHOIS privacy and name servers' });
      const row = (name: string) => within(table).getByText(name).closest('tr') as HTMLElement;

      expect(within(row('paxofi-mine.com')).getByText('Abuse hold: Phishing')).toBeInTheDocument();
      expect(row('paxofi-mine.com')).toHaveTextContent('Registrar report 4411');
      expect(row('paxofi-mine.com')).toHaveTextContent('Not yet recorded at the registrar.');
      expect(within(row('paxofi-mine.com')).queryByRole('button', { name: 'Lift hold' })).toBeNull();
      expect(row('paxofi-mine.com')).toHaveTextContent('Another member must lift a hold you placed.');
      expect(within(row('paxofi-mine.com')).queryByRole('button', { name: 'Make WHOIS private' })).toBeNull();
      expect(within(row('paxofi-theirs.com')).getByRole('button', { name: 'Lift hold' })).toBeInTheDocument();
      expect(within(row('paxofi-theirs.com')).getByRole('button', { name: 'Record registrar hold' })).toBeInTheDocument();

      await user.click(within(row('paxofi-test.com')).getByRole('button', { name: 'Put on abuse hold' }));
      let dialog = await screen.findByRole('dialog');
      await user.type(within(dialog).getByLabelText('Reason'), 'Registrar report 4412');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Put on abuse hold' }));
      expect(within(dialog).getByText('Choose what the report is about.')).toBeInTheDocument();
      await user.selectOptions(within(dialog).getByLabelText('Category'), 'malware');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Put on abuse hold' }));
      expect(await screen.findByText('paxofi-test.com is on abuse hold. The owner has been emailed.')).toBeInTheDocument();
      const post = fetchImpl.mock.calls.find(([p]) => String(p).endsWith('/domains/abuse-hold'));
      expect(JSON.parse(String((post?.[1] as RequestInit).body))).toEqual({ domain_id: 'f1000000000000000000000000000001', category: 'malware', reason: 'Registrar report 4412', code: '123456' });

      await user.click(within(row('paxofi-theirs.com')).getByRole('button', { name: 'Lift hold' }));
      dialog = await screen.findByRole('dialog');
      await user.type(within(dialog).getByLabelText('Reason'), 'Page removed');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Lift abuse hold' }));
      expect(await within(dialog).findByText('You placed this hold, so another member must lift it.')).toBeInTheDocument();
    });

    it('offers no abuse hold actions without the abuse permission', async () => {
      const user = userEvent.setup();
      const fetchImpl = api({
        'GET /admin-api/v1/orders': { status: 200, body: list() },
        'GET /admin-api/v1/orders/detail': {
          status: 200,
          body: { ...detail, domains: [{ id: 'f1000000000000000000000000000001', name: 'paxofi-test.com', expires_at: '2027-11-20T10:00:00+00:00', privacy: 'private', change: null, changeable: true, unchangeable_reason: null, registrar: 'namecheap', simulated: false }] },
        },
      });
      render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view', 'provisioning.job.manage'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      const table = await screen.findByRole('table', { name: 'Domains registered from this order, with their WHOIS privacy and name servers' });
      expect(within(table).queryByRole('button', { name: 'Put on abuse hold' })).toBeNull();
    });

    it('shows each domain\'s name servers and any change, with no way to change them (PV-176)', async () => {
      const user = userEvent.setup();
      const registered = (id: string, name: string, nameservers: Record<string, unknown>) => ({
        id,
        name,
        expires_at: '2027-12-01T10:00:00+00:00',
        privacy: 'private',
        change: null,
        changeable: true,
        unchangeable_reason: null,
        nameservers: { current: null, change: null, changeable: true, unchangeable_reason: null, ...nameservers },
        registrar: 'domainnameapi',
        simulated: false,
      });
      const domains = [
        registered('f1000000000000000000000000000001', 'paxofi-test.com', { current: ['ns1.host.net', 'ns2.host.net'] }),
        registered('f2000000000000000000000000000002', 'paxofi-other.com', {
          change: { nameservers: ['a.dns.net', 'b.dns.net'], state: 'needs_staff', code: 'domain_not_at_registrar', requested_at: '2026-12-14T09:00:00+00:00' },
        }),
      ];
      domains[1] = { ...domains[1], contact_change: { state: 'needs_staff', code: 'registrant_invalid', requested_at: '2026-12-15T09:00:00+00:00' } } as typeof domains[1];
      const fetchImpl = api({
        'GET /admin-api/v1/orders': { status: 200, body: list() },
        'GET /admin-api/v1/orders/detail': { status: 200, body: { ...detail, domains } },
      });
      render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view', 'provisioning.job.manage'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      const table = await screen.findByRole('table', { name: 'Domains registered from this order, with their WHOIS privacy and name servers' });

      const first = within(table).getByText('paxofi-test.com').closest('tr') as HTMLElement;
      expect(first).toHaveTextContent('ns1.host.net, ns2.host.net');
      const second = within(table).getByText('paxofi-other.com').closest('tr') as HTMLElement;
      expect(second).toHaveTextContent('Set at registration');
      expect(second).toHaveTextContent('To a.dns.net, b.dns.net · needs staff');
      expect(second).toHaveTextContent('domain_not_at_registrar');
      expect(second).toHaveTextContent('Owner contact change · needs staff');
      expect(second).toHaveTextContent('registrant_invalid');
      expect(first).not.toHaveTextContent('Owner contact change');
      expect(within(table).queryByRole('button', { name: /name server/i })).toBeNull();
    });

    it('approves the price with a fresh code and reloads the order', async () => {
      const user = userEvent.setup();
      const fetchImpl = api({ ...routes({}), 'POST /admin-api/v1/orders/jobs/action': { status: 200, body: { action: 'approve_price' } } });
      render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view', 'provisioning.job.manage'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await user.click(await screen.findByRole('button', { name: 'Approve the price' }));

      const dialog = await screen.findByRole('dialog');
      expect(within(dialog).queryByRole('checkbox')).toBeNull();
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Approve the price' }));

      expect(await screen.findByText(/The job for paxofi-test.com.ng is queued/)).toBeInTheDocument();
      const post = fetchImpl.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST');
      expect(JSON.parse(String((post?.[1] as RequestInit).body))).toEqual({ job_id: JOB_ID, action: 'approve_price', confirm_not_registered: false, code: '123456' });
      await waitFor(() => expect(fetchImpl.mock.calls.filter(([p]) => String(p).startsWith('/admin-api/v1/orders/detail'))).toHaveLength(2));
    });

    it('asks for the registrar check before giving up an uncertain job', async () => {
      const user = userEvent.setup();
      const fetchImpl = api({
        ...routes({ uncertain: true, last_code: 'worker_lost', actions: ['retry', 'register_again', 'give_up'] }),
        'POST /admin-api/v1/orders/jobs/action': { status: 200, body: { action: 'give_up' } },
      });
      render(<OrdersPage fetchImpl={fetchImpl} session={member(['customer.view', 'provisioning.job.manage'])} />);
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await user.click(await screen.findByRole('button', { name: 'Give up' }));

      const dialog = await screen.findByRole('dialog');
      expect(within(dialog).getByText(/It does not refund/)).toBeInTheDocument();
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Give up' }));
      expect(within(dialog).getByText(/checked the registrar account first/)).toBeInTheDocument();
      expect(fetchImpl.mock.calls.some(([, init]) => (init as RequestInit | undefined)?.method === 'POST')).toBe(false);

      await user.click(within(dialog).getByRole('checkbox', { name: /this domain is not there/ }));
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Give up' }));
      expect(await screen.findByText(/is given up. Refund the customer/)).toBeInTheDocument();
      const post = fetchImpl.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST');
      expect(JSON.parse(String((post?.[1] as RequestInit).body))).toMatchObject({ action: 'give_up', confirm_not_registered: true });
    });

    it('explains a job that is no longer waiting', async () => {
      const user = userEvent.setup();
      render(
        <OrdersPage
          fetchImpl={api({ ...routes({}), 'POST /admin-api/v1/orders/jobs/action': { status: 409, body: { code: 'job_not_waiting' } } })}
          session={member(['customer.view', 'provisioning.job.manage'])}
        />,
      );
      await user.click(await screen.findByRole('button', { name: 'PXO-2026-000002' }));
      await user.click(await screen.findByRole('button', { name: 'Retry' }));
      const dialog = await screen.findByRole('dialog');
      await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
      await user.click(within(dialog).getByRole('button', { name: 'Retry' }));
      expect(await within(dialog).findByText(/no longer waiting for staff/)).toBeInTheDocument();
    });
  });
});
