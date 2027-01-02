import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { readPlans } from '../lib/hosting';
import { HostingScreen } from './HostingScreen';

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
const cyc = (cycle: string, first: number) => ({ cycle, months: 12, ngn: { first, renewal: 2_500_000 }, usd: { first: 2000, renewal: 2500 } });
const PLANS = {
  available: true,
  plans: [
    { slug: 'starter', name: 'Starter', description: 'One website', label: 'popular', cycles: [cyc('monthly', 200_000), cyc('annual', 2_000_000)] },
    { slug: 'pro', name: 'Pro', description: '', cycles: [cyc('annual', 4_000_000)] },
  ],
  domains: ['mine-test.com'],
};
const line = (domain: string) => ({ id: '0123456789abcdef', domain, available: true, register: { usd: 1100, ngn: 1_650_000 } });
const cart = (...domains: string[]) => ({ lines: domains.map(line), hosting: [], total: { usd: 0, ngn: 0 } });
const proof = (state: string) => ({ proof: { domain: 'other-test.com', record: { type: 'TXT', name: '_paxoficloud.other-test.com', value: 'paxoficloud-verify=abc' }, state, checked_at: null } });

interface Call {
  path: string;
  body: unknown;
}

function setup(answers: (path: string, method: string) => Response | undefined) {
  const calls: Call[] = [];
  const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
    if (init?.method === 'POST') calls.push({ path, body: JSON.parse(String(init.body)) });
    return Promise.resolve(answers(path, init?.method ?? 'GET') ?? json(404, {}));
  }) as unknown as typeof fetch;
  const props = { onFindDomains: vi.fn(), onCheckout: vi.fn(), onCartChange: vi.fn() };
  render(<HostingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} pollMs={5} {...props} />);
  return { calls, ...props };
}

describe('HostingScreen (THREAT-MODEL-HOSTING.md HO-7, HO-8)', () => {
  it('adds a plan for a domain in the cart and sends no price', async () => {
    const user = userEvent.setup();
    const t = setup((path, method) => (path === '/api/v1/hosting/plans' ? json(200, PLANS) : path === '/api/v1/cart' || method === 'POST' ? json(200, cart('new-test.com', 'two-test.com')) : undefined));

    expect(await screen.findByLabelText('1 year')).toBeChecked();
    expect(screen.getByRole('heading', { name: 'Starter POPULAR' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Pro' })).toBeInTheDocument();
    expect(screen.getAllByText(/then ₦25,000.00 for 1 year/)).toHaveLength(2);
    expect(screen.getByRole('button', { name: 'Add to cart' })).toBeDisabled();
    await user.click(screen.getByRole('button', { name: 'Choose Starter' }));
    await user.selectOptions(screen.getByLabelText('Domain'), 'two-test.com');
    await user.click(screen.getByRole('button', { name: 'Add Starter for two-test.com' }));

    expect(await screen.findByText('Starter hosting for two-test.com is in your cart.')).toBeInTheDocument();
    expect(t.calls).toEqual([{ path: '/api/v1/cart/hosting', body: { plan: 'starter', cycle: 'annual', domain: 'two-test.com', source: 'cart' } }]);
    expect(t.onCartChange).toHaveBeenCalledOnce();
    await user.click(screen.getByRole('button', { name: 'Check out' }));
    expect(t.onCheckout).toHaveBeenCalledOnce();
  });

  it('shows only the plans sold for the chosen period', async () => {
    const user = userEvent.setup();
    setup((path) => (path === '/api/v1/hosting/plans' ? json(200, PLANS) : json(200, cart())));
    await user.click(await screen.findByRole('button', { name: 'Choose Pro' }));
    await user.click(screen.getByLabelText('1 month'));
    expect(screen.queryByRole('heading', { name: 'Pro' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Add to cart' })).toBeDisabled();
    expect(screen.getByText('₦2,000.00')).toBeInTheDocument();
  });

  it('asks for a TXT record for a domain held elsewhere and waits for the answer', async () => {
    const user = userEvent.setup();
    let reads = 0;
    const t = setup((path, method) => {
      if (path === '/api/v1/hosting/plans') return json(200, PLANS);
      if (path === '/api/v1/hosting/domain-proof' && method === 'POST') return json(200, proof(t.calls.length > 1 ? 'checking' : 'waiting'));
      if (path === '/api/v1/hosting/domain-proof?domain=other-test.com') return json(200, proof(++reads < 3 ? 'checking' : 'verified'));
      return json(200, cart());
    });
    await user.click(await screen.findByRole('button', { name: 'Choose Starter' }));
    await user.click(screen.getByLabelText('A domain registered with another company'));
    await user.type(screen.getByLabelText('Your domain'), 'other-test.com');
    await user.click(screen.getByRole('button', { name: 'Continue' }));

    expect(await screen.findByText('_paxoficloud.other-test.com')).toBeInTheDocument();
    expect(screen.getByText('paxoficloud-verify=abc')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Add to cart' })).toBeDisabled();
    await user.click(screen.getByRole('button', { name: 'Check now' }));
    expect(await screen.findByText('Confirmed')).toBeInTheDocument();
    expect(reads).toBe(3);
    expect(screen.queryByRole('button', { name: 'Check now' })).toBeNull();
    await user.click(screen.getByRole('button', { name: 'Add Starter for other-test.com' }));
    await waitFor(() => expect(t.calls.at(-1)?.body).toEqual({ plan: 'starter', cycle: 'annual', domain: 'other-test.com', source: 'outside' }));

    // Another name needs its own proof.
    await user.type(screen.getByLabelText('Your domain'), 'x');
    expect(screen.queryByText('Confirmed')).toBeNull();
  });

  it('says why a name is refused', async () => {
    const user = userEvent.setup();
    setup((path, method) => (path === '/api/v1/hosting/plans' ? json(200, PLANS) : method === 'POST' ? json(422, { code: 'domain_not_allowed' }) : json(200, cart())));
    await user.click(await screen.findByLabelText('A domain registered with another company'));
    await user.type(screen.getByLabelText('Your domain'), 'com.ng');
    await user.click(screen.getByRole('button', { name: 'Continue' }));
    expect(await screen.findByText('Hosting cannot be ordered for this name.')).toBeInTheDocument();
  });

  it('says hosting opens soon where it is not sold', async () => {
    const user = userEvent.setup();
    const t = setup((path) => (path === '/api/v1/hosting/plans' ? json(200, { available: false, plans: [], domains: [] }) : json(200, cart())));
    expect(await screen.findByText('Web hosting opens soon')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Find a domain' }));
    expect(t.onFindDomains).toHaveBeenCalledOnce();
  });

  it('drops plans and prices that are not well formed', () => {
    expect(readPlans({ available: true, plans: [{ slug: 'a', name: 'A', cycles: [{ cycle: 'weekly' }, { cycle: 'annual', ngn: { first: 0, renewal: 1 }, usd: { first: 1, renewal: 1 } }] }, 7], domains: [1, 'a.com'] })).toEqual({
      available: true,
      plans: [],
      domains: ['a.com'],
    });
  });
});
