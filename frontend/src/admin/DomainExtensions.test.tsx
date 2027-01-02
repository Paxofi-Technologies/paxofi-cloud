import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { amountToMinor, DomainExtensionsPage, percentToBp, pricingExample, profitCapMinor } from './DomainExtensions';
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

const row = (overrides: Record<string, unknown> = {}) => ({
  tld: 'com',
  featured_order: 3,
  label: 'sale',
  pinned_registrar: null,
  pin_unavailable: false,
  chosen_registrar: 'namecheap',
  only_registrar: null,
  offers: [
    { registrar: 'namecheap', register: 1000, renew: 1100, currency: 'USD' },
    { registrar: 'domainnameapi', register: 1081, renew: 1181, currency: 'USD' },
  ],
  usd: { register: 1250, renew: 1375, transfer: null, restore: 10000 },
  ngn: { register: 1875000, renew: 2065000, transfer: null, restore: 15000000 },
  grace_days: 30,
  grace_fee: 0,
  redemption_days: 30,
  redemption_fee: null,
  lifecycle_set: false,
  ...overrides,
});

const page = (overrides: Record<string, unknown> = {}) => ({
  can_manage: true,
  registrars: ['domainnameapi', 'namecheap', 'dynadot'],
  labels: ['none', 'hot', 'new', 'sale'],
  categories: ['business', 'technology', 'geographic', 'other'],
  pricing: { markup_bp: 2500, min_margin_bp: 1000, usd_step: 1, ngn_step: 5000, max_profit_usd: null },
  fx: { fetched_at: '2026-10-25T01:00:00+00:00', source: 'exchangerate-api' },
  total: 1,
  page: 1,
  page_size: 25,
  rows: [row()],
  ...overrides,
});

describe('percentToBp and amountToMinor', () => {
  it('parse without floating point and refuse anything else', () => {
    expect(percentToBp('25')).toBe(2500);
    expect(percentToBp('12.5')).toBe(1250);
    expect(percentToBp('0.05')).toBe(5);
    expect(percentToBp('1e3')).toBeNull();
    expect(percentToBp('-5')).toBeNull();
    expect(amountToMinor('80')).toBe(8000);
    expect(amountToMinor('0.01')).toBe(1);
    expect(amountToMinor('80.505')).toBeNull();
  });
});

describe('DomainExtensionsPage', () => {
  it('lists the chosen registrar and USD/NGN prices as text', async () => {
    const fetchImpl = api({ 'GET /admin-api/v1/domain-extensions': { status: 200, body: page({ rows: [row({ tld: '<img src=x>', pin_unavailable: true, pinned_registrar: 'dynadot' })] }) } });
    render(<DomainExtensionsPage session={session} fetchImpl={fetchImpl} />);

    const table = await screen.findByRole('table', { name: 'Domain extensions' });
    const [, first] = within(table).getAllByRole('row');
    if (!first) throw new Error('no row');
    const cells = within(first).getAllByRole('cell').map((c) => c.textContent);
    expect(cells[0]).toContain('.<img src=x>');
    expect(cells[0]).toContain('Featured 3');
    expect(cells[0]).toContain('SALE');
    expect(cells[1]).toContain('Namecheap');
    expect(cells[1]).toContain('Pin unavailable');
    expect(cells[2]).toBe('USD 12.50NGN 18,750.00');
    expect(cells[4]).toBe('—');
    expect(document.querySelector('img')).toBeNull();
    expect(screen.getByText(/Markup 25% on the registrar cost; no price below cost \+ 10%/)).toBeInTheDocument();
  });

  it('saves an extension with the CSRF token and exact values', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({
      'GET /admin-api/v1/domain-extensions': { status: 200, body: page() },
      'POST /admin-api/v1/domain-extensions/settings': { status: 200, body: { status: 'saved' } },
    });
    render(<DomainExtensionsPage session={session} fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'Edit' }));
    await user.selectOptions(screen.getByLabelText('Registrar for new registrations'), 'dynadot');
    await user.selectOptions(screen.getByLabelText('Label'), 'hot');
    await user.clear(screen.getByLabelText('Redemption fee (USD)'));
    await user.type(screen.getByLabelText('Redemption fee (USD)'), '80.50');
    // PV-108 (1): on by default; staff switch it off.
    const privacy = screen.getByLabelText('Offer free WHOIS privacy at checkout');
    expect(privacy).toBeChecked();
    await user.click(privacy);
    await user.click(screen.getByRole('button', { name: 'Save .com' }));

    expect(await screen.findByText('.com saved.')).toBeInTheDocument();
    const call = fetchImpl.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST') as [string, RequestInit];
    expect((call[1].headers as Record<string, string>)['X-CSRF-Token']).toBe(session.csrfToken);
    expect(JSON.parse(String(call[1].body))).toEqual({
      tld: 'com',
      pinned_registrar: 'dynadot',
      featured_order: 3,
      label: 'hot',
      grace_days: 30,
      grace_fee: 0,
      redemption_days: 30,
      redemption_fee: 8050,
      category: null,
      privacy_offered: false,
      prices: { usd: { register: null, renew: null, transfer: null }, ngn: { register: null, renew: null, transfer: null } },
    });
  });

  it('offers only go54 for a Nigerian extension and hides an old pin to another registrar', async () => {
    const user = userEvent.setup();
    const ng = row({
      tld: 'com.ng',
      only_registrar: 'go54',
      pinned_registrar: 'domainnameapi',
      pin_unavailable: true,
      chosen_registrar: null,
      offers: [],
      usd: null,
      ngn: null,
      privacy_offered: true,
      privacy_available: true,
      privacy_by_registry: true,
    });
    const fetchImpl = api({
      'GET /admin-api/v1/domain-extensions': { status: 200, body: page({ registrars: ['domainnameapi', 'namecheap', 'dynadot', 'go54'], rows: [ng] }) },
      'POST /admin-api/v1/domain-extensions/settings': { status: 422, body: { code: 'registrar_not_allowed' } },
    });
    render(<DomainExtensionsPage session={session} fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'Edit' }));
    const dialog = await screen.findByRole('dialog', { name: 'Edit .com.ng' });
    const select = within(dialog).getByLabelText('Registrar for new registrations');
    expect(within(select).getAllByRole('option').map((o) => o.textContent)).toEqual(['Cheapest automatically', 'Always go54']);
    expect(select).toHaveValue('');
    expect(within(dialog).getByText(/sold through go54 only/)).toBeInTheDocument();
    expect(within(dialog).getByText('go54 has no fresh price for this extension, so it is not on sale.')).toBeInTheDocument();
    // PV-112: private by the .ng registry; no switch to show.
    expect(within(dialog).getByText(/The .ng registry hides every registrant/)).toBeInTheDocument();
    expect(within(dialog).queryByLabelText('Offer free WHOIS privacy at checkout')).toBeNull();

    await user.click(within(dialog).getByRole('button', { name: 'Save .com.ng' }));
    expect(await within(dialog).findByText(/Nigerian extensions are sold through go54 only/)).toBeInTheDocument();
  });

  it('sets a category and own prices, and explains a price below the floor', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({
      'GET /admin-api/v1/domain-extensions': { status: 200, body: page() },
      'POST /admin-api/v1/domain-extensions/settings': { status: 422, body: { code: 'below_floor' } },
    });
    render(<DomainExtensionsPage session={session} fetchImpl={fetchImpl} />);

    await user.click(await screen.findByRole('button', { name: 'Edit' }));
    const dialog = await screen.findByRole('dialog', { name: 'Edit .com' });
    expect(within(dialog).getByLabelText('Register price in USD')).toHaveAttribute('placeholder', 'Auto 12.50');
    await user.selectOptions(within(dialog).getByLabelText('Category on the price list'), 'technology');
    await user.type(within(dialog).getByLabelText('Register price in USD'), '11.99');
    await user.type(within(dialog).getByLabelText('Register price in NGN'), '15000');
    await user.click(within(dialog).getByRole('button', { name: 'Save .com' }));

    expect(await within(dialog).findByText(/One of your prices is below/)).toBeInTheDocument();
    const call = fetchImpl.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST') as [string, RequestInit];
    const body = JSON.parse(String(call[1].body)) as Record<string, unknown>;
    expect(body.category).toBe('technology');
    expect(body.prices).toEqual({ usd: { register: 1199, renew: null, transfer: null }, ngn: { register: 1500000, renew: null, transfer: null } });
  });

  it('flags a custom price that is paused because the cost rose', async () => {
    const fetchImpl = api({
      'GET /admin-api/v1/domain-extensions': {
        status: 200,
        body: page({ rows: [row({ overrides: { usd: { register: null, renew: 1100, transfer: null }, ngn: {} }, overrides_ignored: ['usd.renew'] })] }),
      },
    });
    render(<DomainExtensionsPage session={session} fetchImpl={fetchImpl} />);
    expect(await screen.findByText('Custom price paused')).toBeInTheDocument();
  });

  it('asks for an authenticator code before saving pricing settings and explains a wrong one', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({
      'GET /admin-api/v1/domain-extensions': { status: 200, body: page({ pricing: null, fx: null }) },
      'POST /admin-api/v1/domain-pricing-settings': { status: 403, body: { code: 'step_up_failed' } },
    });
    render(<DomainExtensionsPage session={session} fetchImpl={fetchImpl} />);

    expect(await screen.findByText(/No pricing settings yet, so nothing is priced/)).toBeInTheDocument();
    expect(screen.getByText(/Waiting for the first exchange rate/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Set pricing settings' }));
    await user.type(screen.getByLabelText('Markup (%)'), '25');
    await user.type(screen.getByLabelText('Minimum margin (%)'), '30');
    await user.click(screen.getByRole('button', { name: 'Save pricing settings' }));
    expect(screen.getByText('The minimum margin cannot be higher than the markup.')).toBeInTheDocument();

    await user.clear(screen.getByLabelText('Minimum margin (%)'));
    await user.type(screen.getByLabelText('Minimum margin (%)'), '10');
    await user.click(screen.getByRole('button', { name: 'Save pricing settings' }));
    expect(screen.getByText('Enter the 6-digit code from your authenticator app, or one of your recovery codes, or confirm with a passkey.')).toBeInTheDocument();

    await user.type(screen.getByLabelText('Authenticator code'), '123456');
    await user.click(screen.getByRole('button', { name: 'Save pricing settings' }));
    expect(await screen.findByText(/That code is not right/)).toBeInTheDocument();
    const call = fetchImpl.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST') as [string, RequestInit];
    expect(JSON.parse(String(call[1].body))).toEqual({ markup_bp: 2500, min_margin_bp: 1000, usd_step: 1, ngn_step: 5000, max_profit_usd: null, code: '123456' });
  });

  it('shows no edit controls to staff who may only read', async () => {
    const fetchImpl = api({ 'GET /admin-api/v1/domain-extensions': { status: 200, body: page({ can_manage: false }) } });
    render(<DomainExtensionsPage session={session} fetchImpl={fetchImpl} />);
    await screen.findByRole('table', { name: 'Domain extensions' });
    expect(screen.queryByRole('button', { name: 'Edit' })).toBeNull();
    expect(screen.queryByRole('button', { name: /pricing settings/ })).toBeNull();
  });

  it('shows the registrar cost in grey before pricing settings exist', async () => {
    const fetchImpl = api({
      'GET /admin-api/v1/domain-extensions': {
        status: 200,
        body: page({ pricing: null, rows: [row({ usd: null, ngn: null, cost: { register: 1000, renew: 1100, transfer: 1050, restore: null } })] }),
      },
    });
    render(<DomainExtensionsPage session={session} fetchImpl={fetchImpl} />);
    const table = await screen.findByRole('table', { name: 'Domain extensions' });
    expect(within(table).getByText(/Grey amounts are the registrar cost/)).toBeInTheDocument();
    expect(within(table).getAllByTitle('Registrar cost, before your markup')).toHaveLength(3);
    expect(within(table).getByText(/USD 10\.00/)).toBeInTheDocument();
  });

  it('edits an extension in a dialog that closes with Escape and returns focus', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({ 'GET /admin-api/v1/domain-extensions': { status: 200, body: page() } });
    render(<DomainExtensionsPage session={session} fetchImpl={fetchImpl} />);
    const edit = await screen.findByRole('button', { name: 'Edit' });
    await user.click(edit);
    const dialog = await screen.findByRole('dialog', { name: 'Edit .com' });
    expect(within(dialog).getByRole('table', { name: 'Registrar costs for .com' })).toBeInTheDocument();
    expect(within(dialog).getByText('Chosen')).toBeInTheDocument();
    await user.keyboard('{Escape}');
    await vi.waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(edit).toHaveFocus();
  });
});

describe('pricingExample', () => {
  it('applies the markup, rounding and floor to a USD 10.00 cost', () => {
    expect(pricingExample(1000, 1000, 1)).toEqual({ price: 1100, floor: 1100 });
    expect(pricingExample(2000, 1000, 100)).toEqual({ price: 1200, floor: 1100 });
    expect(pricingExample(1250, 1000, 100)).toEqual({ price: 1200, floor: 1100 });
  });

  it('applies the profit cap like the server (DX-17): cost + cap rounded down, never below the floor', () => {
    // 12% markup, 7% floor, USD 1.50 cap.
    expect(pricingExample(1200, 700, 1, 150)).toEqual({ price: 1120, floor: 1070 });
    expect(pricingExample(1200, 700, 1, 150, 1500)).toEqual({ price: 1650, floor: 1605 });
    expect(pricingExample(1200, 700, 50, 150, 1117)).toEqual({ price: 1250, floor: 1196 });
    expect(pricingExample(1200, 700, 1, 150, 3000)).toEqual({ price: 3210, floor: 3210 });
    expect(pricingExample(1200, 700, 1, null, 2000)).toEqual({ price: 2240, floor: 2140 });
  });
});

describe('profitCapMinor', () => {
  it('reads an empty box as no cap and refuses out-of-range amounts', () => {
    expect(profitCapMinor('')).toBeNull();
    expect(profitCapMinor('  ')).toBeNull();
    expect(profitCapMinor('1.50')).toBe(150);
    expect(profitCapMinor('1000')).toBe(100000);
    expect(profitCapMinor('0')).toBeUndefined();
    expect(profitCapMinor('1000.01')).toBeUndefined();
    expect(profitCapMinor('abc')).toBeUndefined();
  });
});
