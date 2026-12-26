import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { MyDomainsScreen } from './MyDomainsScreen';

function json(status: number, body: unknown, headers: Record<string, string> = {}) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json', ...headers } });
}

function server(routes: Record<string, (init?: RequestInit) => Response>) {
  return vi.fn((path: string, init?: RequestInit) => {
    const key = `${init?.method ?? 'GET'} ${path}`;
    const route = routes[key];
    return Promise.resolve(route ? route(init) : json(404, { code: 'route_not_found' }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

const DAY = 86_400_000;
const iso = (offsetDays: number) => new Date(Date.now() + offsetDays * DAY).toISOString();
const ID = 'f1000000000000000000000000000001';
const domain = (over: Record<string, unknown> = {}) => ({
  id: ID,
  name: 'shop.com.ng',
  expires_at: iso(10),
  grace_ends_at: iso(40),
  renewal_order: null,
  privacy: 'private',
  change: null,
  changeable: false,
  unchangeable_reason: 'registry',
  ...over,
});
const quote = (over: Record<string, unknown> = {}) => ({
  renewal: {
    domain_id: ID,
    domain: 'shop.com.ng',
    state: 'expiring',
    expires_at: '2027-01-01T10:00:00+00:00',
    grace_ends_at: '2027-01-31T10:00:00+00:00',
    renewable: true,
    reason: null,
    renewal_order: null,
    years: 1,
    new_expires_at: '2028-01-01T10:00:00+00:00',
    currency: 'NGN',
    terms_version: '2026-10-01',
    price: 1_815_000,
    grace_fee: 0,
    subtotal: 1_815_000,
    tax: { name: 'VAT', rate_bp: 750, amount: 136_125 },
    total: 1_951_125,
    ...over,
  },
});

describe('MyDomainsScreen renewal (THREAT-MODEL-PROVISIONING.md PV-140 to PV-151)', () => {
  it('shows the price and new expiry, needs the terms, and places one order with one key', async () => {
    const user = userEvent.setup();
    const posts: { body: unknown; key: string; csrf: string }[] = [];
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain()] }),
      [`GET /api/v1/domains/renewal?domain_id=${ID}`]: () => json(200, quote()),
      'POST /api/v1/domains/renewal': (init) => {
        const headers = init?.headers as Record<string, string>;
        posts.push({ body: JSON.parse(String(init?.body)), key: headers['Idempotency-Key'] ?? '', csrf: headers['X-CSRF-Token'] ?? '' });
        return json(201, { order_id: 'c'.repeat(32), order_number: 'PXO-2026-000010', invoice_number: 'PXC-2026-000010', status: 'pending_payment' });
      },
    });
    const onBilling = vi.fn();
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew onBilling={onBilling} />);

    const row = (await screen.findByText('shop.com.ng')).closest('article') as HTMLElement;
    expect(within(row).getByText('Expires soon')).toBeInTheDocument();
    await user.click(within(row).getByRole('button', { name: 'Renew' }));

    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText(/1,951,125\.00|19,511\.25/)).toBeInTheDocument();
    expect(within(dialog).queryByText(/Late renewal fee/)).not.toBeInTheDocument();
    expect(within(dialog).getByText(/New expiry/)).toHaveTextContent('2028');
    const place = within(dialog).getByRole('button', { name: 'Place renewal order' });
    expect(place).toBeDisabled();
    await user.click(within(dialog).getByLabelText(/Terms of Service \(version 2026-10-01\)/));
    await user.click(place);

    expect(posts).toHaveLength(1);
    expect(posts[0]?.body).toEqual({ domain_id: ID, accept_terms: true });
    expect(posts[0]?.key).toMatch(/^[0-9a-f]{32}$/);
    expect(posts[0]?.csrf).toBe('csrf-1');
    expect(await screen.findByText(/Renewal ordered for shop\.com\.ng \(invoice PXC-2026-000010\)/)).toBeInTheDocument();
    expect(within(row).getByText(/Renewal awaiting payment \(invoice PXC-2026-000010\)/)).toBeInTheDocument();
    expect(within(row).queryByRole('button', { name: 'Renew' })).not.toBeInTheDocument();
    await user.click(within(row).getByRole('button', { name: 'Open Billing' }));
    expect(onBilling).toHaveBeenCalledOnce();
  });

  it('shows the grace fee for a domain in grace', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain({ expires_at: iso(-5), grace_ends_at: iso(25) })] }),
      [`GET /api/v1/domains/renewal?domain_id=${ID}`]: () => json(200, quote({ state: 'grace', grace_fee: 750_000, subtotal: 2_565_000, tax: { name: 'VAT', rate_bp: 750, amount: 192_375 }, total: 2_757_375 })),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew />);

    const row = (await screen.findByText('shop.com.ng')).closest('article') as HTMLElement;
    expect(within(row).getByText('Expired: in grace period')).toBeInTheDocument();
    expect(within(row).getByText(/Renew by/)).toBeInTheDocument();
    await user.click(within(row).getByRole('button', { name: 'Renew' }));
    expect(await within(await screen.findByRole('dialog')).findByText('Late renewal fee (grace period)')).toBeInTheDocument();
  });

  it('says why a domain cannot be renewed and keeps the order button off', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain()] }),
      [`GET /api/v1/domains/renewal?domain_id=${ID}`]: () =>
        json(200, quote({ renewable: false, reason: 'renewal_unavailable', price: undefined, grace_fee: undefined, subtotal: undefined, tax: undefined, total: undefined })),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew />);

    await user.click(await screen.findByRole('button', { name: 'Renew' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText(/Online renewal is not available for this domain yet/)).toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'Place renewal order' })).toBeDisabled();
  });

  it('shows a server refusal on placing', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain()] }),
      [`GET /api/v1/domains/renewal?domain_id=${ID}`]: () => json(200, quote()),
      'POST /api/v1/domains/renewal': () => json(409, { code: 'renewal_pending' }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew />);

    await user.click(await screen.findByRole('button', { name: 'Renew' }));
    const dialog = await screen.findByRole('dialog');
    await user.click(await within(dialog).findByLabelText(/Terms of Service/));
    await user.click(within(dialog).getByRole('button', { name: 'Place renewal order' }));
    expect(await within(dialog).findByText(/A renewal for this domain is already waiting/)).toBeInTheDocument();
  });

  it('offers no Renew button without the right to order, for an expired domain, or while a renewal waits', async () => {
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () =>
        json(200, {
          domains: [
            domain(),
            domain({ id: 'f1000000000000000000000000000002', name: 'old.com.ng', expires_at: iso(-60), grace_ends_at: iso(-30) }),
            domain({ id: 'f1000000000000000000000000000003', name: 'waiting.com.ng', renewal_order: { order_id: 'c'.repeat(32), order_number: 'PXO-2026-000011', invoice_number: 'PXC-2026-000011' } }),
          ],
        }),
    });
    const { unmount } = render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    await screen.findByText('shop.com.ng');
    expect(screen.queryByRole('button', { name: 'Renew' })).not.toBeInTheDocument();
    unmount();

    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew />);
    const old = (await screen.findByText('old.com.ng')).closest('article') as HTMLElement;
    expect(within(old).getByText('No longer registered')).toBeInTheDocument();
    expect(within(old).queryByRole('button', { name: 'Renew' })).not.toBeInTheDocument();
    const waiting = screen.getByText('waiting.com.ng').closest('article') as HTMLElement;
    expect(within(waiting).getByText(/invoice PXC-2026-000011/)).toBeInTheDocument();
    expect(within(waiting).queryByRole('button', { name: 'Renew' })).not.toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: 'Renew' })).toHaveLength(1);
  });

  it('shows a domain gone at its registrar as being checked, with no Renew (PV-306)', async () => {
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () =>
        json(200, { domains: [domain(), domain({ id: 'f1000000000000000000000000000002', name: 'gone.com.ng', gone_at_registrar: true })] }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew />);
    const gone = (await screen.findByText('gone.com.ng')).closest('article') as HTMLElement;
    expect(within(gone).getByText('Being checked')).toBeInTheDocument();
    expect(within(gone).getByText(/renewal and transfer codes are paused/)).toBeInTheDocument();
    expect(within(gone).queryByRole('button', { name: 'Renew' })).not.toBeInTheDocument();
    const fine = screen.getByText('shop.com.ng').closest('article') as HTMLElement;
    expect(within(fine).queryByText('Being checked')).not.toBeInTheDocument();
    expect(within(fine).getByRole('button', { name: 'Renew' })).toBeInTheDocument();
  });

  it('shows a domain on abuse hold as suspended, keeps Renew and offers no privacy change (PV-336, PV-339)', async () => {
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () =>
        json(200, {
          domains: [
            domain({ id: 'f1000000000000000000000000000002', name: 'held.com', suspended: 'botnet', changeable: true, unchangeable_reason: null, privacy: 'public' }),
            domain({ changeable: true, unchangeable_reason: null, privacy: 'public' }),
          ],
        }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew canManage />);
    const held = (await screen.findByText('held.com')).closest('article') as HTMLElement;
    expect(within(held).getByText('Suspended: contact support')).toBeInTheDocument();
    expect(within(held).getByText(/used for a botnet/)).toBeInTheDocument();
    expect(within(held).getByRole('button', { name: 'Renew' })).toBeInTheDocument();
    expect(within(held).queryByRole('switch', { name: /WHOIS privacy/ })).not.toBeInTheDocument();
    const fine = screen.getByText('shop.com.ng').closest('article') as HTMLElement;
    expect(within(fine).queryByText('Suspended: contact support')).not.toBeInTheDocument();
    expect(within(fine).getByRole('switch', { name: /WHOIS privacy/ })).toBeInTheDocument();
  });

  it('pushes Renew only from 60 days before expiry; earlier, a quiet Renew early link opens the same dialog', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () =>
        json(200, {
          domains: [
            domain({ name: 'soon.com.ng', expires_at: iso(45), grace_ends_at: iso(75) }),
            domain({ id: 'f1000000000000000000000000000004', name: 'renewed.com.ng', expires_at: iso(400), grace_ends_at: iso(430) }),
          ],
        }),
      'GET /api/v1/domains/renewal?domain_id=f1000000000000000000000000000004': () => json(200, quote({ domain_id: 'f1000000000000000000000000000004', domain: 'renewed.com.ng', state: 'active' })),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew />);
    const soon = (await screen.findByText('soon.com.ng')).closest('article') as HTMLElement;
    expect(within(soon).getByRole('button', { name: 'Renew' })).toBeInTheDocument();
    expect(within(soon).queryByRole('button', { name: 'Renew early' })).not.toBeInTheDocument();
    const later = screen.getByText('renewed.com.ng').closest('article') as HTMLElement;
    expect(within(later).queryByRole('button', { name: 'Renew' })).not.toBeInTheDocument();
    await user.click(within(later).getByRole('button', { name: 'Renew early' }));
    expect(await screen.findByRole('dialog', { name: /Renew renewed\.com\.ng for 1 year/ })).toBeInTheDocument();
  });
});
