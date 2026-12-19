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

const ID = 'f1000000000000000000000000000001';
const domain = {
  id: ID,
  name: 'shop.com',
  expires_at: '2027-12-01T10:00:00+00:00',
  grace_ends_at: '2027-12-31T10:00:00+00:00',
  renewal_order: null,
  privacy: 'private',
  change: null,
  changeable: false,
  unchangeable_reason: 'registry',
};
const view = (over: Record<string, unknown> = {}) => ({
  transfer_out: {
    domain_id: ID,
    domain: 'shop.com',
    available: true,
    lock: 'locked',
    lock_changed_at: '2026-12-18T10:00:00+00:00',
    pending_lock: null,
    code_pending: false,
    code_emails_left: 3,
    relock_at: null,
    transfer_out: 'none',
    transfer_started_at: null,
    ...over,
  },
});

describe('MyDomainsScreen transfer out (THREAT-MODEL-PROVISIONING.md PV-273 to PV-285)', () => {
  it('unlocks only after the password, and never shows a transfer code', async () => {
    const user = userEvent.setup();
    const posts: { path: string; body: Record<string, unknown> }[] = [];
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain] }),
      'GET /api/v1/domains/transfers': () => json(200, { transfers: [] }),
      [`GET /api/v1/domains/transfer-out?domain_id=${ID}`]: () => json(200, view()),
      'POST /api/v1/domains/lock': (init) => {
        posts.push({ path: 'lock', body: JSON.parse(String(init?.body)) });
        return json(202, view({ pending_lock: 'unlock' }));
      },
      'POST /api/v1/domains/transfer-code': (init) => {
        posts.push({ path: 'code', body: JSON.parse(String(init?.body)) });
        return json(202, view({ code_pending: true, code_emails_left: 2 }));
      },
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canManage onBilling={vi.fn()} />);

    await user.click(await screen.findByRole('button', { name: 'Transfer out shop.com' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('Locked')).toBeInTheDocument();

    await user.click(within(dialog).getByRole('button', { name: 'Unlock' }));
    await user.click(within(dialog).getByRole('button', { name: 'Unlock domain' }));
    expect(posts).toHaveLength(0);
    expect(within(dialog).getByText('Enter your password.')).toBeInTheDocument();

    await user.type(within(dialog).getByLabelText(/Password/), 'secret pass');
    await user.click(within(dialog).getByRole('button', { name: 'Unlock domain' }));
    expect(posts[0]).toEqual({ path: 'lock', body: { domain_id: ID, locked: false, password: 'secret pass' } });
    expect(await within(dialog).findByText('Unlocking…')).toBeInTheDocument();

    await user.click(within(dialog).getByRole('button', { name: 'Email the transfer code to the account owner' }));
    await user.type(within(dialog).getByLabelText(/Password/), 'secret pass');
    await user.click(within(dialog).getByRole('button', { name: 'Email the code' }));
    expect(posts[1]).toEqual({ path: 'code', body: { domain_id: ID, password: 'secret pass' } });
    expect(await within(dialog).findByText(/email the transfer code for shop\.com to the account owner/)).toBeInTheDocument();
    expect(within(dialog).getByText(/2 transfer code emails left today/)).toBeInTheDocument();
  });

  it('locks without a password and says when support handles the transfer', async () => {
    const user = userEvent.setup();
    const posts: Record<string, unknown>[] = [];
    let available = true;
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain] }),
      'GET /api/v1/domains/transfers': () => json(200, { transfers: [] }),
      [`GET /api/v1/domains/transfer-out?domain_id=${ID}`]: () => json(200, view({ available, lock: 'unlocked', relock_at: '2026-12-26T10:00:00+00:00' })),
      'POST /api/v1/domains/lock': (init) => {
        posts.push(JSON.parse(String(init?.body)));
        return json(202, view({ lock: 'unlocked', pending_lock: 'lock' }));
      },
    });
    const { unmount } = render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canManage onBilling={vi.fn()} />);
    await user.click(await screen.findByRole('button', { name: 'Transfer out shop.com' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText(/locked again on/)).toBeInTheDocument();
    await user.click(within(dialog).getByRole('button', { name: 'Lock' }));
    expect(posts).toEqual([{ domain_id: ID, locked: true }]);
    unmount();

    available = false;
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canManage onBilling={vi.fn()} />);
    await user.click(await screen.findByRole('button', { name: 'Transfer out shop.com' }));
    expect(await within(await screen.findByRole('dialog')).findByText(/handled by our support team/)).toBeInTheDocument();
  });
});
