import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { MyDomainsScreen } from './MyDomainsScreen';

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

function server(routes: Record<string, (init?: RequestInit) => Response>) {
  return vi.fn((path: string, init?: RequestInit) => {
    const route = routes[`${init?.method ?? 'GET'} ${path}`];
    return Promise.resolve(route ? route(init) : json(404, { code: 'route_not_found' }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

const quote = (over: Record<string, unknown> = {}) => ({
  transfer: {
    domain: 'moving.com',
    transferable: true,
    reason: null,
    years: 1,
    currency: 'NGN',
    terms_version: '2026-10-01',
    price: 1_500_000,
    tax: { name: 'VAT', rate_bp: 750, amount: 112_500 },
    total: 1_612_500,
    renewal_price: 1_815_000,
    privacy: { offered: true, by_registry: false },
    ...over,
  },
});

describe('MyDomainsScreen transfer in (THREAT-MODEL-PROVISIONING.md PV-258 to PV-270)', () => {
  it('prices the transfer, needs the code and the terms, and places one order whose code is not kept', async () => {
    const user = userEvent.setup();
    const posts: { body: Record<string, unknown>; key: string }[] = [];
    let listed = 0;
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [] }),
      'GET /api/v1/domains/transfers': () =>
        json(200, {
          transfers:
            listed++ === 0
              ? []
              : [{ domain: 'moving.com', order_id: 'c'.repeat(32), order_number: 'PXO-2026-000020', state: 'awaiting_payment', placed_at: '2026-12-19T09:00:00+00:00', sent_at: null, completed_at: null }],
        }),
      'GET /api/v1/domains/transfer-in?domain=moving.com': () => json(200, quote()),
      'POST /api/v1/domains/transfer-in': (init) => {
        posts.push({ body: JSON.parse(String(init?.body)), key: (init?.headers as Record<string, string>)['Idempotency-Key'] ?? '' });
        return json(201, { order_id: 'c'.repeat(32), order_number: 'PXO-2026-000020', invoice_number: 'PXC-2026-000020', status: 'pending_payment' });
      },
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew onBilling={vi.fn()} />);

    await user.click(await screen.findByRole('button', { name: 'Transfer a domain to us' }));
    const dialog = await screen.findByRole('dialog');
    await user.type(within(dialog).getByLabelText('Domain name'), 'Moving.com');
    await user.click(within(dialog).getByRole('button', { name: 'Check price' }));
    expect(await within(dialog).findByText(/1,612,500\.00|16,125\.00/)).toBeInTheDocument();

    const place = within(dialog).getByRole('button', { name: 'Place transfer order' });
    expect(place).toBeDisabled();
    await user.click(within(dialog).getByLabelText(/Terms of Service \(version 2026-10-01\)/));
    expect(within(dialog).getByRole('button', { name: 'Place transfer order' })).toBeDisabled();
    await user.click(within(dialog).getByLabelText(/contact details are shared with the registrar/));
    await user.click(place);
    expect(posts).toHaveLength(0);
    expect(within(dialog).getByText(/Enter the transfer code/)).toBeInTheDocument();

    await user.type(within(dialog).getByLabelText(/Transfer code/), 'Ab1!x9yz');
    await user.click(place);
    expect(posts).toHaveLength(1);
    expect(posts[0]?.body).toEqual({ domain: 'moving.com', auth_code: 'Ab1!x9yz', privacy: 'private', public_consent: false, accept_terms: true, contact_consent: true });
    expect(posts[0]?.key).toMatch(/^[0-9a-f]{32}$/);

    expect(await screen.findByText(/We created invoice PXC-2026-000020 for the transfer of moving\.com/)).toBeInTheDocument();
    const list = await screen.findByRole('list', { name: 'Transfers' });
    expect(within(list).getByText('Waiting for payment')).toBeInTheDocument();
  });

  it('says why a domain cannot be transferred and offers no order', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [] }),
      'GET /api/v1/domains/transfers': () => json(200, { transfers: [] }),
      'GET /api/v1/domains/transfer-in?domain=moving.com': () => json(200, quote({ transferable: false, reason: 'already_with_us' })),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew onBilling={vi.fn()} />);

    await user.click(await screen.findByRole('button', { name: 'Transfer a domain to us' }));
    const dialog = await screen.findByRole('dialog');
    await user.type(within(dialog).getByLabelText('Domain name'), 'moving.com');
    await user.click(within(dialog).getByRole('button', { name: 'Check price' }));
    expect(await within(dialog).findByText('This domain is already in your account.')).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Place transfer order' })).not.toBeInTheDocument();
  });

  it('hides the transfer button from a member who cannot place orders', async () => {
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [] }),
      'GET /api/v1/domains/transfers': () => json(200, { transfers: [] }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew={false} onBilling={vi.fn()} />);
    expect(await screen.findByText(/My domains/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Transfer a domain to us' })).not.toBeInTheDocument();
  });
});
