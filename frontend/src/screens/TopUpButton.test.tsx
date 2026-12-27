import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { parseAmount } from '../lib/credit';
import { expectLabelledCells } from '../test/stackedTable';
import { TopUpButton } from './TopUpButton';
import { PaymentReturnScreen } from './PaymentReturnScreen';
import { TopUpsCard } from './TopUpsCard';

const PAYMENT = 'f'.repeat(32);
const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });

const payment = (state: string, extra: Record<string, unknown> = {}) => ({
  payment: { id: PAYMENT, reference: 'PXC-X', gateway: 'paystack', state, amount: 1_025_381, fee: 25_381, currency: 'NGN', invoice_number: null, order_id: null, topup_number: 'PXT-2026-000001', checkout_url: null, failure_reason: null, created_at: '2026-12-26T10:00:00+00:00', ...extra },
});

function api({ options = {}, start = json(201, { payment_id: PAYMENT }) }: { options?: Record<string, unknown>; start?: Response } = {}) {
  const calls: { path: string; init?: RequestInit | undefined }[] = [];
  const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
    calls.push({ path, init });
    if (path.startsWith('/api/v1/credit/top-ups/options')) {
      const amount = Number(new URL(path, 'https://x.test').searchParams.get('amount') ?? 0);
      const fees = amount > 0 ? [{ gateway: 'paystack', fee: 25_381, total: amount + 25_381 }, { gateway: 'flutterwave', fee: 0, total: amount }] : [];
      return Promise.resolve(json(200, { enabled: true, currency: 'NGN', credit: 0, minimum: 100_000, maximum: 50_000_000, gateways: ['flutterwave', 'paystack'], fees, ...options }));
    }
    if (path === '/api/v1/credit/top-ups') return Promise.resolve(start);
    if (path.startsWith('/api/v1/payments/detail')) return Promise.resolve(json(200, payment('pending', { checkout_url: 'https://checkout.paystack.com/abc' })));
    return Promise.resolve(json(404, {}));
  }) as unknown as typeof fetch;
  return { fetchImpl, calls };
}

const open = async (fetchImpl: typeof fetch, navigate = vi.fn()) => {
  const user = userEvent.setup();
  const { unmount } = render(<TopUpButton csrfToken="csrf-1" fetchImpl={fetchImpl} navigate={navigate} pollMs={1} quoteMs={0} />);
  await user.click(await screen.findByRole('button', { name: 'Top up' }));
  return { user, navigate, unmount };
};

describe('TopUpButton (THREAT-MODEL-PAYMENTS.md TF-1, TF-3, TF-7)', () => {
  it('shows the fee and total before paying, sends only the amount and gateway, then opens the gateway page', async () => {
    const { fetchImpl, calls } = api();
    const { user, navigate } = await open(fetchImpl);

    await user.type(screen.getByLabelText('Amount (naira)'), '10,000');
    const pay = await screen.findByRole('button', { name: 'Pay ₦10,253.81 with Paystack' });
    expect(screen.getByText('Includes a ₦253.81 payment processing fee. ₦10,000.00 is added to your credit.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Pay ₦10,000.00 with Flutterwave' })).toBeInTheDocument();
    await user.click(pay);

    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith('https://checkout.paystack.com/abc'));
    const start = calls.find((c) => c.path === '/api/v1/credit/top-ups');
    expect(JSON.parse(String(start?.init?.body))).toEqual({ amount: 1_000_000, gateway: 'paystack' });
    const headers = new Headers(start?.init?.headers);
    expect(headers.get('X-CSRF-Token')).toBe('csrf-1');
    expect(headers.get('Idempotency-Key')).toMatch(/^pay-[0-9a-f]{32}$/);
  });

  it('fills the amount from a quick choice and refuses one outside the limits without asking the server', async () => {
    const { fetchImpl, calls } = api();
    const { user } = await open(fetchImpl);
    const field = screen.getByLabelText('Amount (naira)');

    await user.type(field, '999');
    expect(field).toHaveAccessibleDescription('Between ₦1,000 and ₦500,000.');
    expect(field).toBeInvalid();
    await user.clear(field);
    await user.type(field, 'ten');
    expect(field).toHaveAccessibleDescription(/in numbers/);
    expect(calls.filter((c) => c.path.includes('amount='))).toHaveLength(0);

    await user.click(screen.getByRole('button', { name: '₦5,000' }));
    expect(field).toHaveValue('5,000');
    expect(screen.getByRole('button', { name: '₦5,000' })).toHaveAttribute('aria-pressed', 'true');
    expect(await screen.findByRole('button', { name: 'Pay ₦5,000.00 with Flutterwave' })).toBeInTheDocument();
  });

  it('is not offered while the switch is off, without a gateway, or when the server refuses', async () => {
    for (const options of [{ enabled: false }, { gateways: [] }, { currency: 'GBP' }]) {
      const { fetchImpl } = api({ options });
      const { unmount } = render(<TopUpButton csrfToken="c" fetchImpl={fetchImpl} />);
      await vi.waitFor(() => expect(fetchImpl).toHaveBeenCalled());
      expect(screen.queryByRole('button', { name: 'Top up' })).not.toBeInTheDocument();
      unmount();
    }
  });

  it('says so when the account can add no more, and explains a refusal', async () => {
    const full = api({ options: { maximum: 0 } });
    const first = await open(full.fetchImpl);
    expect(screen.getByText(/at the most an account can hold/)).toBeInTheDocument();
    expect(screen.queryByLabelText('Amount (naira)')).not.toBeInTheDocument();
    first.unmount();

    const refused = api({ start: json(429, { code: 'too_many_attempts' }) });
    const { user, navigate } = await open(refused.fetchImpl);
    await user.type(screen.getByLabelText('Amount (naira)'), '10000');
    await user.click(await screen.findByRole('button', { name: /with Paystack/ }));
    expect(await screen.findByText(/several top-ups in the last hour/)).toBeInTheDocument();
    expect(navigate).not.toHaveBeenCalled();
  });

  it('reads amounts without floating point', () => {
    expect(['10,000', '10000.5', '0.29', '1 000', '', '-5', '1e3', '1.234'].map(parseAmount)).toEqual([1_000_000, 1_000_050, 29, 100_000, null, null, null, null]);
  });
});

describe('Your credit was topped up', () => {
  it('confirms the credit, not an order, on the way back from the gateway (TF-5)', async () => {
    const fetchImpl = vi.fn(() => Promise.resolve(json(200, payment('succeeded')))) as unknown as typeof fetch;
    render(<PaymentReturnScreen paymentId={PAYMENT} csrfToken="c" fetchImpl={fetchImpl} onBilling={vi.fn()} pollMs={1} />);
    expect(await screen.findByText(/₦10,000\.00 is now in your account credit/)).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Top-up' })).toBeInTheDocument();
    expect(screen.queryByText(/order is now being processed/)).not.toBeInTheDocument();
  });

  it('lists receipts and says they are not tax invoices (TF-8)', async () => {
    const row = { number: 'PXT-2026-000001', reference: 'PXC-X', gateway: 'paystack', state: 'added', credit: 1_000_000, fee: 25_381, currency: 'NGN', created_at: '2026-12-26T10:00:00+00:00', paid_at: '2026-12-26T10:02:00+00:00' };
    const fetchImpl = vi.fn(() => Promise.resolve(json(200, { top_ups: [row, { ...row, number: 'PXT-2026-000002', state: 'open', paid_at: null }, { ...row, number: 'PXT-2026-000003', credit: 200_000, refunded: 150_000 }] }))) as unknown as typeof fetch;
    render(<TopUpsCard fetchImpl={fetchImpl} />);
    const table = await screen.findByRole('table');
    expect(screen.getByText(/not tax invoices/)).toBeInTheDocument();
    expect(screen.getAllByText('₦10,000.00')).toHaveLength(1);
    expect(screen.getByText('Waiting for payment')).toBeInTheDocument();
    expect(screen.getAllByText(/returned to you/)).toHaveLength(1);
    expect(screen.getByText('₦1,500.00 returned to you')).toBeInTheDocument();
    expectLabelledCells(table);
  });
});
