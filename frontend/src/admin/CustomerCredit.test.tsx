import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { expectLabelledCells } from '../test/stackedTable';
import type { StaffSession } from './adminApi';
import { CustomerCreditPage } from './CustomerCredit';

const session = { csrfToken: 'c'.repeat(43), permissions: ['billing.refund.issue'] } as StaffSession;
const ACCOUNT = 'a'.repeat(32);
const REFERENCE = 'PXC-01JEXAMP00000000000000000Z';

const topUp = (over: Record<string, unknown> = {}) => ({
  number: 'PXT-2026-000001',
  reference: REFERENCE,
  gateway: 'paystack',
  state: 'added',
  credit: 1_000_000,
  fee: 25_381,
  refunded: 0,
  refundable: 600_000,
  currency: 'NGN',
  created_at: '2026-12-26T10:00:00+00:00',
  paid_at: '2026-12-26T10:02:00+00:00',
  outside: [],
  ...over,
});
const customer = (over: Record<string, unknown> = {}) => ({
  account_id: ACCOUNT,
  account_name: 'Ada Stores',
  owner_name: 'Ada Okafor',
  owner_email: 'ada@example.ng',
  currency: 'NGN',
  credit: 600_000,
  hold: null,
  top_ups: [topUp()],
  ...over,
});
const HOLD = { held_at: '2026-12-26T12:00:00+00:00', held_by_name: 'Bola', note: 'The bank took the payment back.', mine: false };
const REFUNDS = { can_approve: false, threshold_minor: { NGN: 50_000_000, USD: 50_000 }, reasons: [{ code: 'customer_request', label: 'Customer request' }], refunds: [] };

function api(customers: unknown[], write: { status: number; body: unknown } = { status: 200, body: { status: 'held', state: 'approved' } }) {
  return vi.fn((path: string, init?: RequestInit) => {
    const reply = path.endsWith('/customer-credit/search')
      ? { status: 200, body: { customers } }
      : init?.method === 'POST'
        ? write
        : path.endsWith('/manual-credits')
          ? { status: 200, body: { enabled: true, credits: [] } }
          : { status: 200, body: REFUNDS };
    return Promise.resolve(new Response(JSON.stringify(reply.body), { status: reply.status, headers: { 'content-type': 'application/json' } }));
  });
}
const sent = (f: ReturnType<typeof api>, path: string): unknown => {
  const call = f.mock.calls.find(([p, init]) => p.endsWith(path) && init?.method === 'POST');
  return call ? (JSON.parse(String(call[1]?.body)) as unknown) : null;
};

async function open(fetchImpl: ReturnType<typeof api>) {
  const user = userEvent.setup();
  render(<CustomerCreditPage session={session} fetchImpl={fetchImpl as unknown as typeof fetch} />);
  await user.type(screen.getByLabelText(/Email, account ID/), ' ada@example.ng {Enter}');
  return user;
}

describe('CustomerCreditPage (Payments TF-10, TF-11)', () => {
  it('finds a customer by an exact match and shows what each top-up can still return', async () => {
    const fetchImpl = api([customer()]);
    await open(fetchImpl);

    const card = (await screen.findByRole('heading', { name: 'Ada Okafor' })).closest('section') as HTMLElement;
    expect(sent(fetchImpl, '/customer-credit/search')).toEqual({ search: 'ada@example.ng' });
    const table = within(card).getByRole('table', { name: 'Top-ups, newest first' });
    expectLabelledCells(table);
    expect(within(table).getByText('plus ₦253.81 fee')).toBeInTheDocument();
    expect(within(table).getByRole('cell', { name: '₦6,000.00' })).toBeInTheDocument();
  });

  it('says so when nobody matches, and does not send a text that is too short', async () => {
    const fetchImpl = api([]);
    const user = await open(fetchImpl);
    expect(await screen.findByText(/No customer matches that exactly/)).toBeInTheDocument();
    await user.clear(screen.getByLabelText(/Email, account ID/));
    await user.type(screen.getByLabelText(/Email, account ID/), 'ab{Enter}');
    expect(await screen.findByText(/Enter the full email address/)).toBeInTheDocument();
    expect(fetchImpl.mock.calls.filter(([path]) => !path.endsWith('/manual-credits'))).toHaveLength(1);
  });

  it('refunds a top-up only to where it came from, at most what is unspent', async () => {
    const fetchImpl = api([customer()]);
    const user = await open(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'Refund top-up PXT-2026-000001' }));
    const form = await screen.findByRole('form', { name: 'Request a refund' });

    expect(within(form).getByLabelText('Back to the card or bank')).toBeChecked();
    expect(within(form).queryByLabelText('Account credit')).toBeNull();
    expect(within(form).getByLabelText(/^Amount/)).toHaveValue('6000');
    await user.type(within(form).getByLabelText('Authenticator code'), '123456');
    await user.click(within(form).getByRole('button', { name: 'Request refund' }));

    await waitFor(() => expect(sent(fetchImpl, '/refunds')).toEqual({ payment_reference: REFERENCE, amount_minor: 600_000, destination: 'gateway', reason: 'customer_request', note: null, code: '123456' }));
    expect(await screen.findByText(/Refund approved/)).toBeInTheDocument();
  });

  it('puts credit on hold with a reason and a code', async () => {
    const fetchImpl = api([customer()]);
    const user = await open(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'Put credit on hold' }));
    const form = screen.getByRole('form', { name: 'Put credit on hold' });
    await user.type(within(form).getByLabelText('Authenticator code'), '123456');
    await user.click(within(form).getByRole('button', { name: 'Put credit on hold' }));
    expect(within(form).getByText(/Say why/)).toBeInTheDocument();
    await user.type(within(form).getByLabelText('Reason'), 'Bank dispute');
    await user.click(within(form).getByRole('button', { name: 'Put credit on hold' }));

    await waitFor(() => expect(sent(fetchImpl, '/customer-credit/hold')).toEqual({ account_id: ACCOUNT, note: 'Bank dispute', code: '123456' }));
    expect(await screen.findByText('The credit of Ada Okafor is on hold.')).toBeInTheDocument();
  });

  it('shows a hold, stops refunds, and lets only another member lift it', async () => {
    const first = api([customer({ hold: HOLD })], { status: 403, body: { code: 'own_hold' } });
    const user = await open(first);
    expect(await screen.findByText(/by Bola: The bank took the payment back/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Refund top-up/ })).toBeNull();
    await user.click(screen.getByRole('button', { name: 'Lift the hold' }));
    const form = screen.getByRole('form', { name: 'Lift the hold' });
    await user.type(within(form).getByLabelText('Reason'), 'Settled');
    await user.type(within(form).getByLabelText('Authenticator code'), '123456');
    await user.click(within(form).getByRole('button', { name: 'Lift the hold' }));
    expect(await within(form).findByText(/another staff member must lift it/)).toBeInTheDocument();
  });

  it('does not offer lifting to the member who placed the hold', async () => {
    await open(api([customer({ hold: { ...HOLD, mine: true } })]));
    expect(await screen.findByText(/Another staff member must lift it/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Lift the hold' })).toBeNull();
  });

  it('records a bank payment for approval, naira customers only', async () => {
    const fetchImpl = api([customer()], { status: 200, body: { status: 'pending_approval', id: 'f'.repeat(32), number: 'PXM-2027-000001' } });
    const user = await open(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'Record a bank payment' }));
    const form = screen.getByRole('form', { name: 'Record a bank payment' });
    await user.type(within(form).getByLabelText('Amount received (₦)'), '25,000');
    await user.type(within(form).getByLabelText('Day it arrived'), '2026-12-30');
    await user.type(within(form).getByLabelText('Bank reference'), 'FT26364A1B');
    await user.type(within(form).getByLabelText('Sender’s name'), 'ADA OBI STORES');
    await user.type(within(form).getByLabelText('Last 4 digits of our account it went into'), '4821');
    await user.type(within(form).getByLabelText('Authenticator code'), '123456');
    await user.click(within(form).getByRole('button', { name: 'Ask for approval' }));
    expect(within(form).getByText(/Say how the customer told us/)).toBeInTheDocument();
    await user.type(within(form).getByLabelText('Note'), 'Customer emailed the transfer.');
    await user.click(within(form).getByRole('button', { name: 'Ask for approval' }));

    await waitFor(() =>
      expect(sent(fetchImpl, '/manual-credits')).toEqual({
        account_id: ACCOUNT, amount_minor: 2_500_000, received_on: '2026-12-30', reference: 'FT26364A1B', sender_name: 'ADA OBI STORES', receiving_last4: '4821', note: 'Customer emailed the transfer.', code: '123456',
      }),
    );
    expect(await screen.findByText(/PXM-2027-000001 for ₦25,000.00 to Ada Okafor waits for another staff member/)).toBeInTheDocument();
  });

  it('does not offer a bank payment to a customer billed in dollars', async () => {
    await open(api([customer({ currency: 'USD', top_ups: [] })]));
    await screen.findByRole('heading', { name: 'Ada Okafor' });
    expect(screen.queryByRole('button', { name: 'Record a bank payment' })).toBeNull();
  });

  it('records a refund made in the gateway dashboard', async () => {
    const outside = { gateway: 'paystack', gateway_refund_id: '3018284', amount_minor: 1_025_381, currency: 'NGN', status: 'completed', first_seen_at: '2026-12-26T11:00:00+00:00', awaiting_approval: false };
    const fetchImpl = api([customer({ credit: 0, top_ups: [topUp({ refundable: 0, outside: [outside] })] })]);
    const user = await open(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'Record it' }));
    const form = await screen.findByRole('form', { name: 'Record an outside refund' });
    expect(form).not.toHaveTextContent(/credit note|order/);
    await user.type(within(form).getByLabelText('Authenticator code'), '123456');
    await user.click(within(form).getByRole('button', { name: 'Send for approval' }));
    await waitFor(() => expect(sent(fetchImpl, '/refunds/record-external')).toMatchObject({ gateway: 'paystack', gateway_refund_id: '3018284' }));
  });
});
