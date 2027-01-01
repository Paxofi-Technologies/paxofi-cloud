import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { expectLabelledCells } from '../test/stackedTable';
import type { StaffSession } from './adminApi';
import { CustomerCreditPage } from './CustomerCredit';
import { parseNaira } from './ManualCredits';

const approver = { csrfToken: 'c'.repeat(43), permissions: ['billing.refund.issue', 'billing.refund.approve'] } as StaffSession;
const asker = { csrfToken: 'c'.repeat(43), permissions: ['billing.refund.issue'] } as StaffSession;
const ID = 'f'.repeat(32);

const credit = (over: Record<string, unknown> = {}) => ({
  id: ID,
  number: 'PXM-2027-000001',
  account_id: 'a'.repeat(32),
  account_name: 'Ada Stores',
  owner_name: 'Ada Okafor',
  owner_email: 'ada@example.ng',
  amount_minor: 2_500_000,
  currency: 'NGN',
  received_on: '2026-12-30',
  bank_reference: 'FT26364A1B',
  sender_name: 'ADA OBI STORES',
  receiving_last4: '4821',
  note: 'Customer emailed the transfer.',
  state: 'pending_approval',
  requested_by_name: 'Femi',
  requested_at: '2027-01-01T10:00:00+00:00',
  decided_by_name: null,
  decided_at: null,
  decision_note: null,
  reversal_reason: null,
  reversal_note: null,
  reversal_requested_by_name: null,
  reversal_requested_at: null,
  reversal_decided_by_name: null,
  reversal_decided_at: null,
  mine: false,
  reversal_mine: false,
  ...over,
});

function api(credits: unknown[], enabled = true, write: { status: number; body: unknown } = { status: 200, body: { status: 'credited' } }) {
  return vi.fn((path: string, init?: RequestInit) => {
    const reply = init?.method === 'POST' ? write : path.endsWith('/manual-credits') ? { status: 200, body: { enabled, credits } } : { status: 200, body: {} };
    return Promise.resolve(new Response(JSON.stringify(reply.body), { status: reply.status, headers: { 'content-type': 'application/json' } }));
  });
}
const sent = (f: ReturnType<typeof api>, path: string): unknown => {
  const call = f.mock.calls.find(([p, init]) => p.endsWith(path) && init?.method === 'POST');
  return call ? (JSON.parse(String(call[1]?.body)) as unknown) : null;
};

function show(fetchImpl: ReturnType<typeof api>, session: StaffSession = approver) {
  render(<CustomerCreditPage session={session} fetchImpl={fetchImpl as unknown as typeof fetch} />);
  return userEvent.setup();
}

describe('Manual bank credit on the Customer credit page (Payments §22)', () => {
  it('reads naira amounts as kobo', () => {
    expect(parseNaira('25,000')).toBe(2_500_000);
    expect(parseNaira('₦ 100.5')).toBe(10_050);
    expect(parseNaira('1e5')).toBeNull();
    expect(parseNaira('12.345')).toBeNull();
  });

  it('lists what waits and lets an approver add it only after ticking the statement box', async () => {
    const fetchImpl = api([credit()]);
    const user = show(fetchImpl);
    const table = await screen.findByRole('table', { name: 'Bank payments recorded by staff, waiting first' });
    expectLabelledCells(table);
    expect(within(table).getByText('FT26364A1B')).toBeInTheDocument();

    await user.click(within(table).getByRole('button', { name: 'Approve PXM-2027-000001' }));
    const form = screen.getByRole('form', { name: 'Add the bank payment to credit' });
    await user.type(within(form).getByLabelText('Note'), 'Seen on the GTBank statement.');
    await user.type(within(form).getByLabelText('Authenticator code'), '123456');
    await user.click(within(form).getByRole('button', { name: 'Add the bank payment to credit' }));
    expect(within(form).getByText(/Tick the box/)).toBeInTheDocument();
    expect(sent(fetchImpl, '/manual-credits/approve')).toBeNull();

    await user.click(within(form).getByLabelText('I found this payment in our own bank statement'));
    await user.click(within(form).getByRole('button', { name: 'Add the bank payment to credit' }));
    await waitFor(() => expect(sent(fetchImpl, '/manual-credits/approve')).toEqual({ id: ID, stage: 'credit', note: 'Seen on the GTBank statement.', code: '123456', statement_checked: true }));
    expect(await screen.findByText(/₦25,000.00 was added to the credit of Ada Okafor/)).toBeInTheDocument();
  });

  it('offers the asker only Cancel, and a member without approval rights nothing to decide', async () => {
    const { unmount } = render(<CustomerCreditPage session={approver} fetchImpl={api([credit({ mine: true })]) as unknown as typeof fetch} />);
    expect(await screen.findByRole('button', { name: 'Cancel PXM-2027-000001' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Approve PXM-2027-000001' })).toBeNull();
    unmount();
    show(api([credit()]), asker);
    expect(await screen.findByText('Waits for an approver')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Approve PXM-2027-000001' })).toBeNull();
  });

  it('asks to take a credit back with a reason, and says when the switch is off', async () => {
    const fetchImpl = api([credit({ state: 'credited', decided_by_name: 'Bola' })], false, { status: 200, body: { status: 'reversal_pending' } });
    const user = show(fetchImpl);
    expect(await screen.findByText(/Manual bank credit is switched off/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Take back PXM-2027-000001' }));
    const form = screen.getByRole('form', { name: 'Take the credit back' });
    await user.selectOptions(within(form).getByLabelText('Why'), 'bank_recalled');
    await user.type(within(form).getByLabelText('Note'), 'The bank recalled it.');
    await user.type(within(form).getByLabelText('Authenticator code'), '123456');
    await user.click(within(form).getByRole('button', { name: 'Take the credit back' }));
    await waitFor(() => expect(sent(fetchImpl, '/manual-credits/reverse')).toEqual({ id: ID, reason: 'bank_recalled', note: 'The bank recalled it.', code: '123456' }));
  });

  it('explains a refusal in words', async () => {
    const user = show(api([credit({ state: 'reversal_pending', reversal_reason: 'recorded_in_error', reversal_requested_by_name: 'Chika' })], true, { status: 409, body: { code: 'not_enough_credit' } }));
    await user.click(await screen.findByRole('button', { name: 'Approve PXM-2027-000001' }));
    const form = screen.getByRole('form', { name: 'Take the credit back' });
    await user.type(within(form).getByLabelText('Note'), 'Agreed.');
    await user.type(within(form).getByLabelText('Authenticator code'), '123456');
    await user.click(within(form).getByRole('button', { name: 'Take the credit back' }));
    expect(await within(form).findByText(/already spent part of this credit/)).toBeInTheDocument();
  });
});
