import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { RefundsPage } from './Refunds';
import type { StaffSession } from './adminApi';

const session = { csrfToken: 'c'.repeat(43) } as StaffSession;

type Reply = { status: number; body: unknown };

function api(routes: Record<string, Reply | Reply[]>) {
  return vi.fn((path: string, init?: RequestInit) => {
    const key = `${init?.method ?? 'GET'} ${path.split('?')[0]}`;
    const entry = routes[key];
    const reply = Array.isArray(entry) ? entry.shift() : entry;
    if (!reply) return Promise.reject(new Error(`unexpected ${key}`));
    return Promise.resolve(new Response(JSON.stringify(reply.body), { status: reply.status, headers: { 'content-type': 'application/json' } }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

const REFUND_ID = 'a0000000000000000000000000000001';

const refund = (over: Record<string, unknown> = {}) => ({
  id: REFUND_ID,
  state: 'pending_approval',
  destination: 'gateway',
  reason: 'customer_request',
  note: 'Called on 9 Dec',
  amount_minor: 107_500_000,
  currency: 'NGN',
  needs_approval: true,
  payment_reference: 'PXC-01JEXAMP00000000000000000Z',
  gateway: 'paystack',
  invoice_number: 'PXC-2026-000002',
  order_id: 'e0000000000000000000000000000002',
  order_number: 'PXO-2026-000002',
  requested_by_name: 'Bola',
  requested_at: '2026-12-09T10:00:00+00:00',
  approved_by_name: null,
  approved_at: null,
  closed_by_name: null,
  closed_at: null,
  credit_note_number: null,
  failure_reason: null,
  completed_at: null,
  mine: false,
  ...over,
});

const listing = (refunds: unknown[], canApprove = true) => ({
  can_approve: canApprove,
  threshold_minor: { NGN: 50_000_000, USD: 50_000 },
  reasons: [
    { code: 'customer_request', label: 'Customer request' },
    { code: 'duplicate_payment', label: 'Duplicate payment' },
  ],
  refunds,
});

const LIST = 'GET /admin-api/v1/refunds';

function sentBody(fetchImpl: ReturnType<typeof api>, path: string): unknown {
  const call = fetchImpl.mock.calls.find(([p, init]) => p === path && (init as RequestInit | undefined)?.method === 'POST');
  return JSON.parse(String((call?.[1] as RequestInit).body)) as unknown;
}

describe('RefundsPage (PY-22 to PY-31)', () => {
  it('lists refunds with the internal note, the approval rule and the limit', async () => {
    render(<RefundsPage session={session} fetchImpl={api({ [LIST]: { status: 200, body: listing([refund()]) } })} />);

    const row = (await screen.findByText('PXO-2026-000002')).closest('tr');
    expect(row).not.toBeNull();
    const cells = within(row as HTMLElement);
    expect(cells.getByText('Waiting for approval')).toBeInTheDocument();
    expect(cells.getByText('Needs a second approver')).toBeInTheDocument();
    expect(cells.getByText('Internal note: Called on 9 Dec')).toBeInTheDocument();
    expect(cells.getByText('Back to the card or bank')).toBeInTheDocument();
    expect(screen.getByText(/needs a second staff member to approve it/)).toHaveTextContent(/₦500,000\.00 or (US)?\$500\.00 on one payment/);
  });

  it('shows a credit return, which has no payment, as paid from account credit (Payments RC-1)', async () => {
    const creditReturn = refund({ destination: 'credit', reason: 'provisioning_failed', note: null, payment_reference: null, gateway: null, requested_by_name: 'PaxofiCloud (automatic)', automatic: true });
    render(<RefundsPage session={session} fetchImpl={api({ [LIST]: { status: 200, body: listing([creditReturn]) } })} />);

    const row = (await screen.findByText('PXO-2026-000002')).closest('tr');
    expect(row).not.toBeNull();
    const cells = within(row as HTMLElement);
    expect(cells.getByText(/Paid from account credit/)).toBeInTheDocument();
    expect(cells.getByText('Account credit')).toBeInTheDocument();
  });

  it('shows a refund of a top-up by its number, and that it waits while the credit is on hold (Payments TF-10, TF-11)', async () => {
    const topUp = refund({ state: 'approved', needs_approval: false, invoice_number: null, order_id: null, order_number: null, topup_number: 'PXT-2026-000001', credit_on_hold: true });
    render(<RefundsPage session={session} fetchImpl={api({ [LIST]: { status: 200, body: listing([topUp, refund({ id: 'x', order_number: null })]) } })} />);

    const row = (await screen.findByText('PXT-2026-000001')).closest('tr') as HTMLElement;
    expect(row).toHaveTextContent('Account credit top-up · PXC-');
    expect(row).toHaveTextContent('Not sent: the customer’s credit is on hold.');
    expect(screen.getAllByRole('row')).toHaveLength(2);
  });

  it('never offers approval of your own request, only cancelling it', async () => {
    render(<RefundsPage session={session} fetchImpl={api({ [LIST]: { status: 200, body: listing([refund({ mine: true })]) } })} />);

    await screen.findByText('PXO-2026-000002');
    expect(screen.queryByRole('button', { name: /Approve the refund/ })).toBeNull();
    expect(screen.getByRole('button', { name: /Cancel the refund/ })).toBeInTheDocument();
    expect(screen.getByText('by you')).toBeInTheDocument();
  });

  it('offers no decisions without refund approval', async () => {
    render(<RefundsPage session={session} fetchImpl={api({ [LIST]: { status: 200, body: listing([refund(), refund({ id: 'a0000000000000000000000000000002', state: 'failed', failure_reason: 'gateway_refused', order_number: 'PXO-2026-000003' })], false) } })} />);

    await screen.findByText('PXO-2026-000003');
    expect(screen.queryByRole('button', { name: /Approve/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /Send the payout/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /Cancel the refund/ })).toBeNull();
  });

  it('approves with a fresh code and reloads the list', async () => {
    const fetchImpl = api({
      [LIST]: [
        { status: 200, body: listing([refund()]) },
        { status: 200, body: listing([refund({ state: 'approved', approved_by_name: 'Chika', credit_note_number: 'CN-2026-000001' })]) },
      ],
      'POST /admin-api/v1/refunds/approve': { status: 200, body: { refund_id: REFUND_ID, state: 'approved' } },
    });
    render(<RefundsPage session={session} fetchImpl={fetchImpl} />);

    await userEvent.click(await screen.findByRole('button', { name: /Approve the refund/ }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Approve' }));
    expect(within(dialog).getByText(/Enter the 6-digit code/)).toBeInTheDocument();
    await userEvent.type(within(dialog).getByLabelText('Authenticator code'), '123456');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Approve' }));

    expect(await screen.findByText(/is approved/)).toBeInTheDocument();
    expect(await screen.findByText('Credit note CN-2026-000001')).toBeInTheDocument();
    expect(sentBody(fetchImpl, '/admin-api/v1/refunds/approve')).toEqual({ refund_id: REFUND_ID, code: '123456' });
  });

  it('says an outside refund is only recorded when approved (Payments ER-11, ER-12)', async () => {
    const fetchImpl = api({
      [LIST]: [
        { status: 200, body: listing([refund({ outside: true })]) },
        { status: 200, body: listing([refund({ outside: true, state: 'completed', credit_note_number: 'CN-2026-000002' })]) },
      ],
      'POST /admin-api/v1/refunds/approve': { status: 200, body: { refund_id: REFUND_ID, state: 'completed' } },
    });
    render(<RefundsPage session={session} fetchImpl={fetchImpl} />);

    expect(await screen.findByText('Made in the gateway dashboard')).toBeInTheDocument();
    await userEvent.click(await screen.findByRole('button', { name: /Approve the refund/ }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText(/Nothing is sent to the gateway/)).toBeInTheDocument();
    await userEvent.type(within(dialog).getByLabelText('Authenticator code'), '123456');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Approve' }));

    expect(await screen.findByText(/is recorded with its credit note/)).toBeInTheDocument();
  });

  it('explains a refused approval in words', async () => {
    const fetchImpl = api({
      [LIST]: { status: 200, body: listing([refund()]) },
      'POST /admin-api/v1/refunds/approve': { status: 403, body: { code: 'own_refund' } },
    });
    render(<RefundsPage session={session} fetchImpl={fetchImpl} />);

    await userEvent.click(await screen.findByRole('button', { name: /Approve the refund/ }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.type(within(dialog).getByLabelText('Authenticator code'), '123456');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Approve' }));

    expect(await within(dialog).findByText(/another staff member must approve or reject it/)).toBeInTheDocument();
  });

  it('warns before sending an unconfirmed payout again', async () => {
    const failed = refund({ state: 'failed', failure_reason: 'unconfirmed', needs_approval: false });
    const fetchImpl = api({
      [LIST]: [
        { status: 200, body: listing([failed]) },
        { status: 200, body: listing([refund({ state: 'approved' })]) },
      ],
      'POST /admin-api/v1/refunds/retry': { status: 200, body: { refund_id: REFUND_ID, state: 'approved' } },
    });
    render(<RefundsPage session={session} fetchImpl={fetchImpl} />);

    expect(await screen.findByText(/never confirmed the refund/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: /Send the payout/ }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText(/Check the gateway dashboard first/)).toBeInTheDocument();
    await userEvent.type(within(dialog).getByLabelText('Authenticator code'), '654321');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send again' }));

    expect(await screen.findByText(/goes to the gateway again/)).toBeInTheDocument();
    expect(sentBody(fetchImpl, '/admin-api/v1/refunds/retry')).toEqual({ refund_id: REFUND_ID, code: '654321' });
  });

  it('asks what the gateway dashboard shows for a refund with no answer (PS-2)', async () => {
    const open = refund({ state: 'submitted', needs_approval: false, needs_decision: true, settle_answer: null });
    const fetchImpl = api({
      [LIST]: [
        { status: 200, body: listing([open]) },
        { status: 200, body: listing([refund({ ...open, settle_answer: 'not_paid', settle_by_name: 'Bola', settle_mine: true })]) },
      ],
      'POST /admin-api/v1/refunds/settle': { status: 200, body: { refund_id: REFUND_ID, state: 'submitted' } },
    });
    render(<RefundsPage session={session} fetchImpl={fetchImpl} />);

    expect(await screen.findByText('Needs a decision')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: /Say whether the refund/ }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.type(within(dialog).getByLabelText('Authenticator code'), '654321');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save answer' }));
    expect(within(dialog).getByText('Choose what the gateway dashboard shows.')).toBeInTheDocument();
    await userEvent.click(within(dialog).getByLabelText('It was not paid'));
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save answer' }));

    expect(await screen.findByText(/Your answer is saved/)).toBeInTheDocument();
    expect(sentBody(fetchImpl, '/admin-api/v1/refunds/settle')).toEqual({ refund_id: REFUND_ID, paid: false, code: '654321' });
    expect(await screen.findByText(/You said: it was not paid. Another staff member must confirm it/)).toBeInTheDocument();
  });

  it('shows who said what, and hides the decision from members who may not approve (PS-2)', async () => {
    const open = refund({ state: 'submitted', needs_decision: true, settle_answer: 'paid', settle_by_name: 'Bola', settle_mine: false });
    render(<RefundsPage session={session} fetchImpl={api({ [LIST]: { status: 200, body: listing([open], false) } })} />);

    expect(await screen.findByText(/Bola said: it was paid. A different staff member must confirm it/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Say whether the refund/ })).not.toBeInTheDocument();
  });

  it('cancels a pending refund without a code', async () => {
    const fetchImpl = api({
      [LIST]: [
        { status: 200, body: listing([refund({ mine: true })]) },
        { status: 200, body: listing([refund({ mine: true, state: 'cancelled', closed_by_name: 'Bola' })]) },
      ],
      'POST /admin-api/v1/refunds/cancel': { status: 200, body: { refund_id: REFUND_ID, state: 'cancelled' } },
    });
    render(<RefundsPage session={session} fetchImpl={fetchImpl} />);

    await userEvent.click(await screen.findByRole('button', { name: /Cancel the refund/ }));

    expect(await screen.findByText(/was cancelled/)).toBeInTheDocument();
    expect(sentBody(fetchImpl, '/admin-api/v1/refunds/cancel')).toEqual({ refund_id: REFUND_ID });
  });

  it('requests a refund in minor units with the chosen destination, reason and note', async () => {
    const fetchImpl = api({
      [LIST]: [
        { status: 200, body: listing([]) },
        { status: 200, body: listing([refund()]) },
      ],
      'POST /admin-api/v1/refunds': { status: 200, body: { refund_id: REFUND_ID, state: 'pending_approval', needs_approval: true } },
    });
    render(<RefundsPage session={session} fetchImpl={fetchImpl} />);

    expect(await screen.findByText('No refunds yet.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Request a refund' }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.type(within(dialog).getByLabelText('Payment reference'), 'not-a-reference');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Request refund' }));
    expect(within(dialog).getByText(/Enter the payment reference/)).toBeInTheDocument();

    await userEvent.clear(within(dialog).getByLabelText('Payment reference'));
    await userEvent.type(within(dialog).getByLabelText('Payment reference'), 'pxc-01jexamp00000000000000000z');
    await userEvent.type(within(dialog).getByLabelText('Amount'), '1075000.50');
    await userEvent.click(within(dialog).getByLabelText('Account credit'));
    await userEvent.selectOptions(within(dialog).getByLabelText('Reason'), 'duplicate_payment');
    await userEvent.type(within(dialog).getByLabelText('Internal note (optional)'), '  Paid twice  ');
    await userEvent.type(within(dialog).getByLabelText('Authenticator code'), '123456');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Request refund' }));

    expect(await screen.findByText(/above the approval limit/)).toBeInTheDocument();
    expect(sentBody(fetchImpl, '/admin-api/v1/refunds')).toEqual({
      payment_reference: 'PXC-01JEXAMP00000000000000000Z',
      amount_minor: 107_500_050,
      destination: 'credit',
      reason: 'duplicate_payment',
      note: 'Paid twice',
      code: '123456',
    });
  });

  it('says what is wrong when the amount is more than is left', async () => {
    const fetchImpl = api({
      [LIST]: { status: 200, body: listing([]) },
      'POST /admin-api/v1/refunds': { status: 409, body: { code: 'exceeds_refundable' } },
    });
    render(<RefundsPage session={session} fetchImpl={fetchImpl} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Request a refund' }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.type(within(dialog).getByLabelText('Payment reference'), 'PXC-01JEXAMP00000000000000000Z');
    await userEvent.type(within(dialog).getByLabelText('Amount'), '10');
    await userEvent.type(within(dialog).getByLabelText('Authenticator code'), '123456');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Request refund' }));

    expect(await within(dialog).findByText(/more than is left to refund/)).toBeInTheDocument();
  });

  it('says so when the role does not include refunds', async () => {
    render(<RefundsPage session={session} fetchImpl={api({ [LIST]: { status: 403, body: { code: 'permission_denied' } } })} />);

    expect(await screen.findByText('Your roles do not include refunds.')).toBeInTheDocument();
  });
});
