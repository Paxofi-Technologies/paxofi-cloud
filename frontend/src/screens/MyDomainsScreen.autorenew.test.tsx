import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { AUTO_RENEW_TEXT } from '../lib/autoRenew';
import { MyDomainsScreen } from './MyDomainsScreen';

function json(status: number, body: unknown, headers: Record<string, string> = {}) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'content-type': 'application/json', ...headers },
  });
}

function server(routes: Record<string, (init?: RequestInit) => Response>) {
  return vi.fn((path: string, init?: RequestInit) => {
    const route = routes[`${init?.method ?? 'GET'} ${path}`];
    return Promise.resolve(route ? route(init) : json(404, { code: 'route_not_found' }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

const DAY = 86_400_000;
const iso = (offsetDays: number) => new Date(Date.now() + offsetDays * DAY).toISOString();
const ID = 'f1000000000000000000000000000001';
const domain = {
  id: ID,
  name: 'shop.com.ng',
  expires_at: iso(200),
  grace_ends_at: iso(230),
  renewal_order: null,
  privacy: 'private',
  change: null,
  changeable: false,
  unchangeable_reason: 'registry',
};
const autoRenew = (row: Record<string, unknown>) => ({
  auto_renew: {
    credit: { amount: 2_000_000, currency: 'NGN' },
    terms_version: '2026-10-01',
    domains: [
      {
        domain_id: ID,
        enabled: false,
        offered: true,
        last_outcome: null,
        last_order_number: null,
        last_run_at: null,
        ...row,
      },
    ],
  },
});

describe('MyDomainsScreen auto-renew (THREAT-MODEL-PROVISIONING.md PV-235 to PV-246)', () => {
  it('turns it on only with the terms ticked, after showing what it does and the credit', async () => {
    const user = userEvent.setup();
    const posts: unknown[] = [];
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain] }),
      'GET /api/v1/domains/auto-renew?page=1': () => json(200, autoRenew({})),
      'POST /api/v1/domains/auto-renew': (init) => {
        posts.push(JSON.parse(String(init?.body)));
        return json(200, { domain_id: ID, enabled: true, changed: true });
      },
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canAutoRenew />);

    expect(await screen.findByRole('region', { name: 'Account credit' })).toHaveTextContent(/20,000\.00/);
    const row = (await screen.findByText('shop.com.ng')).closest('article') as HTMLElement;
    expect(within(row).getByRole('switch', { name: 'Auto-renew for shop.com.ng' })).not.toBeChecked();
    await user.click(
      within(row).getByRole('switch', { name: 'Auto-renew for shop.com.ng' }),
    );

    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText(AUTO_RENEW_TEXT)).toBeInTheDocument();
    const turnOn = within(dialog).getByRole('button', {
      name: 'Turn on auto-renew',
    });
    expect(turnOn).toBeDisabled();
    await user.click(within(dialog).getByLabelText(/Terms of Service \(version 2026-10-01\)/));
    await user.click(turnOn);

    expect(posts).toEqual([{ domain_id: ID, enabled: true, accept_terms: true }]);
    expect(await screen.findByText(/Auto-renew is on for shop.com.ng/)).toBeInTheDocument();
    expect(within(row).getByRole('switch', { name: 'Auto-renew for shop.com.ng' })).toBeChecked();
  });

  it('says when the credit is on hold, on the card and before turning it on (Payments TF-11)', async () => {
    const user = userEvent.setup();
    const held = autoRenew({});
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain] }),
      'GET /api/v1/domains/auto-renew?page=1': () => json(200, { auto_renew: { ...held.auto_renew, credit: { ...held.auto_renew.credit, on_hold: true } } }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canAutoRenew />);

    expect(await screen.findByRole('region', { name: 'Account credit' })).toHaveTextContent(/On hold.*contact our support team/);
    await user.click(await screen.findByRole('switch', { name: 'Auto-renew for shop.com.ng' }));
    expect(await within(await screen.findByRole('dialog')).findByText(/nothing renews from it for now/)).toBeInTheDocument();
  });

  it('turns it off in one click and shows the latest run', async () => {
    const user = userEvent.setup();
    const posts: unknown[] = [];
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain] }),
      'GET /api/v1/domains/auto-renew?page=1': () => json(200, autoRenew({ enabled: true, last_outcome: 'insufficient_credit' })),
      'POST /api/v1/domains/auto-renew': (init) => {
        posts.push(JSON.parse(String(init?.body)));
        return json(200, { domain_id: ID, enabled: false, changed: true });
      },
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canAutoRenew />);

    const row = (await screen.findByText('shop.com.ng')).closest('article') as HTMLElement;
    expect(await within(row).findByText(/credit was too low/)).toBeInTheDocument();
    await user.click(
      within(row).getByRole('switch', { name: 'Auto-renew for shop.com.ng' }),
    );

    expect(posts).toEqual([{ domain_id: ID, enabled: false }]);
    expect(await screen.findByText(/Auto-renew is off for shop.com.ng/)).toBeInTheDocument();
  });

  it('shows the state but no switch to a role that cannot spend credit, and nothing when the server does not answer', async () => {
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain] }),
      'GET /api/v1/domains/auto-renew?page=1': () => json(200, autoRenew({ enabled: true })),
    });
    const { unmount } = render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);
    const row = (await screen.findByText('shop.com.ng')).closest('article') as HTMLElement;
    expect(await within(row).findByText('On')).toBeInTheDocument();
    expect(within(row).queryByRole('switch')).not.toBeInTheDocument();
    unmount();

    const offline = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain] }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={offline} canAutoRenew />);
    await screen.findByText('shop.com.ng');
    expect(screen.queryByText(/Auto-renew/)).not.toBeInTheDocument();
  });

  it('shows the refusal when the server will not turn it on', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain] }),
      'GET /api/v1/domains/auto-renew?page=1': () => json(200, autoRenew({})),
      'POST /api/v1/domains/auto-renew': () => json(409, { code: 'auto_renew_unavailable' }),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canAutoRenew />);
    const row = (await screen.findByText('shop.com.ng')).closest('article') as HTMLElement;
    await user.click(
      await within(row).findByRole('switch', { name: 'Auto-renew for shop.com.ng' }),
    );
    const dialog = await screen.findByRole('dialog');
    await user.click(within(dialog).getByLabelText(/Terms of Service/));
    await user.click(within(dialog).getByRole('button', { name: 'Turn on auto-renew' }));
    expect(await within(dialog).findByText(/Auto-renew is not available for this domain/)).toBeInTheDocument();
  });
});
