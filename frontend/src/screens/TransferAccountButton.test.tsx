import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { TransferAccountButton } from './TransferAccountButton';

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
const ACTIVE = { enabled: true, state: 'active', account_number: '9930000902', account_name: 'PAXOFICLOUD/ADA OBI', bank_name: 'Test Bank', currency_ok: true };
const NONE = { enabled: true, state: 'none', account_number: null, account_name: null, bank_name: null, currency_ok: true };

function api(answers: Record<string, unknown>[], post: Response = json(202, { state: 'requested' })) {
  const calls: { path: string; init?: RequestInit | undefined }[] = [];
  const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
    calls.push({ path, init });
    if (init?.method === 'POST') return Promise.resolve(post);
    const next = answers.length > 1 ? answers.shift() : answers[0];
    return Promise.resolve(json(200, next));
  }) as unknown as typeof fetch;
  return { fetchImpl, calls };
}

describe('TransferAccountButton (THREAT-MODEL-PAYMENTS.md BT-1, BT-2, BT-13)', () => {
  it('says what Paystack gets, asks with an empty body and shows the number once it is ready', async () => {
    const { fetchImpl, calls } = api([NONE, { ...NONE, state: 'requested' }, ACTIVE]);
    const user = userEvent.setup();
    render(<TransferAccountButton csrfToken="csrf-1" fetchImpl={fetchImpl} pollMs={1} />);

    await user.click(await screen.findByRole('button', { name: 'Pay by bank transfer' }));
    expect(screen.getByText(/name and phone number in your billing details and your email address/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Get my account number' }));

    expect(await screen.findByText('9930000902')).toBeInTheDocument();
    expect(screen.getByText('Test Bank')).toBeInTheDocument();
    const post = calls.find((c) => c.init?.method === 'POST');
    expect(post?.path).toBe('/api/v1/credit/transfer-account');
    expect(JSON.parse(String(post?.init?.body))).toEqual({});
    expect(new Headers(post?.init?.headers).get('X-CSRF-Token')).toBe('csrf-1');
  });

  it('keeps showing a number already given out when new ones are switched off', async () => {
    const { fetchImpl } = api([{ ...ACTIVE, enabled: false }]);
    const user = userEvent.setup();
    render(<TransferAccountButton csrfToken="csrf-1" fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'Pay by bank transfer' }));
    expect(screen.getByText('9930000902')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Get my account number' })).not.toBeInTheDocument();
  });

  it('is not offered when switched off without a number, or for an account billed in dollars', async () => {
    for (const answer of [{ ...NONE, enabled: false }, { ...NONE, currency_ok: false }]) {
      const { fetchImpl } = api([answer]);
      const { unmount } = render(<TransferAccountButton csrfToken="csrf-1" fetchImpl={fetchImpl} />);
      await vi.waitFor(() => expect(fetchImpl).toHaveBeenCalled());
      expect(screen.queryByRole('button', { name: 'Pay by bank transfer' })).not.toBeInTheDocument();
      unmount();
    }
  });

  it('explains a refusal in words', async () => {
    const { fetchImpl } = api([NONE], json(409, { code: 'email_unconfirmed', title: 'x' }));
    const user = userEvent.setup();
    render(<TransferAccountButton csrfToken="csrf-1" fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'Pay by bank transfer' }));
    await user.click(screen.getByRole('button', { name: 'Get my account number' }));
    expect(await screen.findByText('Confirm your email address first, then ask for an account number.')).toBeInTheDocument();
  });

  it('never shows an active account without a real number', async () => {
    const { fetchImpl } = api([{ ...ACTIVE, account_number: '12ab' }]);
    render(<TransferAccountButton csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    await vi.waitFor(() => expect(fetchImpl).toHaveBeenCalled());
    expect(screen.queryByRole('button', { name: 'Pay by bank transfer' })).not.toBeInTheDocument();
  });
});
