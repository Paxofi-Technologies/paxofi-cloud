import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { PaymentFeesPage } from './PaymentFees';
import type { StaffSession } from './adminApi';

const session = { csrfToken: 'c'.repeat(43) } as StaffSession;

function api(routes: Record<string, { status: number; body: unknown }>) {
  return vi.fn((path: string, init?: RequestInit) => {
    const key = `${init?.method ?? 'GET'} ${path.split('?')[0]}`;
    const reply = routes[key];
    if (!reply) return Promise.reject(new Error(`unexpected ${key}`));
    return Promise.resolve(new Response(JSON.stringify(reply.body), { status: reply.status, headers: { 'content-type': 'application/json' } }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

const overview = (canManage = true) => ({
  can_manage: canManage,
  limits: { max_percent_bp: 500, max_flat_minor: 50000, max_waived_below_minor: 10000000, max_cap_minor: 1000000 },
  settings: [
    {
      gateway: 'paystack',
      gateway_label: 'Paystack',
      currency: 'NGN',
      enabled: true,
      percent_bp: 150,
      flat_minor: 10000,
      flat_waived_below_minor: 250000,
      cap_minor: 200000,
      updated_at: '2026-12-08T12:00:00+00:00',
      examples: [
        { amount: 500000, fee: 17767 },
        { amount: 2000000, fee: 40610 },
        { amount: 10000000, fee: 162437 },
      ],
    },
    {
      gateway: 'flutterwave',
      gateway_label: 'Flutterwave',
      currency: 'NGN',
      enabled: false,
      percent_bp: 0,
      flat_minor: 0,
      flat_waived_below_minor: null,
      cap_minor: null,
      updated_at: null,
      examples: [
        { amount: 500000, fee: 0 },
        { amount: 2000000, fee: 0 },
        { amount: 10000000, fee: 0 },
      ],
    },
  ],
});

describe('PaymentFeesPage (PY-20)', () => {
  it('shows each gateway’s setting and what it charges on example invoices', async () => {
    render(<PaymentFeesPage session={session} fetchImpl={api({ 'GET /admin-api/v1/payment-fees': { status: 200, body: overview() } })} />);

    const table = await screen.findByRole('table', { name: 'Payment fee settings' });
    const paystack = within(table).getByRole('row', { name: /Paystack/ });
    expect(paystack).toHaveTextContent('1.5% + ₦100.00 (not below ₦2,500.00), at most ₦2,000.00');
    expect(paystack).toHaveTextContent('₦177.67');
    expect(paystack).toHaveTextContent('₦1,624.37');
    const flutterwave = within(table).getByRole('row', { name: /Flutterwave/ });
    expect(flutterwave).toHaveTextContent('Off: customers pay the invoice amount');
    expect(flutterwave).toHaveTextContent('Never');
    expect(screen.getByText(/Keep each gateway's own "charge the customer the fee" option turned off/)).toBeInTheDocument();
  });

  it('changes a setting with an authenticator code and reloads', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({
      'GET /admin-api/v1/payment-fees': { status: 200, body: overview() },
      'POST /admin-api/v1/payment-fees': { status: 200, body: { status: 'saved' } },
    });
    render(<PaymentFeesPage session={session} fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'Change the fee for Flutterwave' }));
    const dialog = await screen.findByRole('dialog');
    await user.click(within(dialog).getByLabelText('Customers pay the processing fee'));
    const percent = within(dialog).getByLabelText('Percentage (%)');
    await user.clear(percent);
    await user.type(percent, '1.4');
    await user.clear(within(dialog).getByLabelText('Flat part (NGN)'));
    await user.type(within(dialog).getByLabelText('Flat part (NGN)'), '100.50');
    await user.type(within(dialog).getByLabelText('Cap (NGN)'), '2000');
    await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
    await user.click(within(dialog).getByRole('button', { name: 'Save' }));

    const post = fetchImpl.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST');
    expect(JSON.parse(String((post?.[1] as RequestInit).body))).toEqual({
      gateway: 'flutterwave',
      currency: 'NGN',
      enabled: true,
      percent_bp: 140,
      flat_minor: 10050,
      flat_waived_below_minor: null,
      cap_minor: 200000,
      code: '123456',
    });
    expect((post?.[1] as RequestInit).headers).toMatchObject({ 'X-CSRF-Token': session.csrfToken });
    await vi.waitFor(() => expect(fetchImpl.mock.calls.filter(([, init]) => (init as RequestInit | undefined)?.method !== 'POST').length).toBe(2));
  });

  it('checks the limits before sending and explains a wrong code', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({
      'GET /admin-api/v1/payment-fees': { status: 200, body: overview() },
      'POST /admin-api/v1/payment-fees': { status: 403, body: { type: 'about:blank', title: 'step_up_failed', code: 'step_up_failed' } },
    });
    render(<PaymentFeesPage session={session} fetchImpl={fetchImpl} />);
    await user.click(await screen.findByRole('button', { name: 'Change the fee for Paystack' }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByLabelText('Percentage (%)')).toHaveValue('1.5');
    expect(within(dialog).getByLabelText('No flat part below (NGN)')).toHaveValue('2500');

    const percent = within(dialog).getByLabelText('Percentage (%)');
    await user.clear(percent);
    await user.type(percent, '6');
    await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
    await user.click(within(dialog).getByRole('button', { name: 'Save' }));
    expect(within(dialog).getByText(/percentage from 0 to 5%/)).toBeInTheDocument();
    expect(fetchImpl.mock.calls.some(([, init]) => (init as RequestInit | undefined)?.method === 'POST')).toBe(false);

    await user.clear(percent);
    await user.type(percent, '1.5');
    await user.click(within(dialog).getByRole('button', { name: 'Save' }));
    expect(await within(dialog).findByText(/authenticator code is not right/)).toBeInTheDocument();
  });

  it('shows no change buttons to staff who may only read', async () => {
    render(<PaymentFeesPage session={session} fetchImpl={api({ 'GET /admin-api/v1/payment-fees': { status: 200, body: overview(false) } })} />);
    await screen.findByRole('table', { name: 'Payment fee settings' });
    expect(screen.queryByRole('button', { name: /Change the fee/ })).not.toBeInTheDocument();
  });
});
