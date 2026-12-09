import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { SellerDetailsPage } from './SellerDetails';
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

const set = {
  can_manage: true,
  complete: true,
  details: { name: 'Paxofi Technologies Ltd', address_lines: ['12 Example Street', 'Ikeja, Lagos'], rc: '1234567', tin: '12345678-0001', vat: '', email: 'billing@example.test' },
  updated_at: '2026-12-09T12:00:00+00:00',
};

describe('SellerDetailsPage (PD-4, PD-10)', () => {
  it('says PDFs are off while nothing is entered', async () => {
    const fetchImpl = api({ 'GET /admin-api/v1/seller-details': { status: 200, body: { can_manage: true, complete: false, details: null, updated_at: null } } });
    render(<SellerDetailsPage session={session} fetchImpl={fetchImpl} />);

    expect(await screen.findByText(/PDFs are off until the legal name, address and TIN are entered/)).toBeInTheDocument();
    expect(screen.getByText('Nothing entered yet.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Enter the details' })).toBeInTheDocument();
  });

  it('shows the stored details, and no change button without catalogue.manage', async () => {
    const fetchImpl = api({ 'GET /admin-api/v1/seller-details': { status: 200, body: { ...set, can_manage: false } } });
    render(<SellerDetailsPage session={session} fetchImpl={fetchImpl} />);

    expect(await screen.findByText(/PDFs are available/)).toBeInTheDocument();
    expect(screen.getByText('Paxofi Technologies Ltd')).toBeInTheDocument();
    expect(screen.getByText('Ikeja, Lagos')).toBeInTheDocument();
    expect(screen.getByText('12345678-0001')).toBeInTheDocument();
    expect(screen.getByText('Not set')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /details/ })).not.toBeInTheDocument();
  });

  it('saves the whole set with a code and reloads', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({
      'GET /admin-api/v1/seller-details': { status: 200, body: set },
      'POST /admin-api/v1/seller-details': { status: 200, body: { status: 'saved' } },
    });
    render(<SellerDetailsPage session={session} fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'Change the details' }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByLabelText('Address line 2')).toHaveValue('Ikeja, Lagos');
    await user.type(within(dialog).getByLabelText('VAT number'), 'VAT-1');
    await user.type(within(dialog).getByLabelText('Address line 3'), 'Nigeria');
    await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
    await user.click(within(dialog).getByRole('button', { name: 'Save' }));

    const post = fetchImpl.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST');
    expect(JSON.parse(String((post?.[1] as RequestInit).body))).toEqual({
      name: 'Paxofi Technologies Ltd',
      address_lines: ['12 Example Street', 'Ikeja, Lagos', 'Nigeria'],
      rc: '1234567',
      tin: '12345678-0001',
      vat: 'VAT-1',
      email: 'billing@example.test',
      code: '123456',
    });
    expect((post?.[1] as RequestInit).headers).toMatchObject({ 'X-CSRF-Token': session.csrfToken });
    expect(await screen.findByText('The seller details were saved.')).toBeInTheDocument();
    await vi.waitFor(() => expect(fetchImpl.mock.calls.filter(([, init]) => (init as RequestInit | undefined)?.method !== 'POST').length).toBe(2));
  });

  it('checks the required values before sending and explains a wrong code', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({
      'GET /admin-api/v1/seller-details': { status: 200, body: set },
      'POST /admin-api/v1/seller-details': { status: 403, body: { type: 'about:blank', title: 'step_up_failed', code: 'step_up_failed' } },
    });
    render(<SellerDetailsPage session={session} fetchImpl={fetchImpl} />);
    await user.click(await screen.findByRole('button', { name: 'Change the details' }));
    const dialog = await screen.findByRole('dialog');

    await user.clear(within(dialog).getByLabelText('TIN'));
    await user.type(within(dialog).getByLabelText('Authenticator code'), '123456');
    await user.click(within(dialog).getByRole('button', { name: 'Save' }));
    expect(within(dialog).getByText(/Enter the legal name, at least one address line and the TIN/)).toBeInTheDocument();
    expect(fetchImpl.mock.calls.some(([, init]) => (init as RequestInit | undefined)?.method === 'POST')).toBe(false);

    await user.type(within(dialog).getByLabelText('TIN'), '1');
    await user.click(within(dialog).getByRole('button', { name: 'Save' }));
    expect(await within(dialog).findByText(/code is not right/)).toBeInTheDocument();
  });

  it('says so when the page cannot be loaded', async () => {
    render(<SellerDetailsPage session={session} fetchImpl={api({ 'GET /admin-api/v1/seller-details': { status: 500, body: {} } })} />);
    expect(await screen.findByText(/could not be loaded/)).toBeInTheDocument();
  });
});
