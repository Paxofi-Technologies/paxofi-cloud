import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { MyDomainsScreen } from './MyDomainsScreen';

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

const DAY = 86_400_000;
const iso = (offsetDays: number) => new Date(Date.now() + offsetDays * DAY).toISOString();
const ID = 'f1000000000000000000000000000001';
const domain = (over: Record<string, unknown> = {}) => ({
  id: ID,
  name: 'lapsed.com',
  expires_at: iso(-40),
  grace_ends_at: iso(-10),
  redemption_ends_at: iso(20),
  restore: { renews_after_expiry: true, requested_at: null },
  renewal_order: null,
  privacy: 'private',
  change: null,
  changeable: true,
  unchangeable_reason: null,
  nameservers: { current: null, change: null, changeable: true, unchangeable_reason: null },
  ...over,
});

describe('MyDomainsScreen grace, redemption and restore (THREAT-MODEL-PROVISIONING.md PV-227 to PV-230)', () => {
  it('in redemption: no Renew or changes, and one click asks staff to restore', async () => {
    const user = userEvent.setup();
    const posts: unknown[] = [];
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (path === '/api/v1/domains?page=1') return Promise.resolve(json(200, { domains: [domain()] }));
      if (path === '/api/v1/domains/restore' && init?.method === 'POST') {
        posts.push(JSON.parse(String(init.body)));
        return Promise.resolve(json(201, { domain: domain({ restore: { renews_after_expiry: true, requested_at: new Date().toISOString() } }), replayed: false }));
      }
      return Promise.resolve(json(404, { code: 'route_not_found' }));
    }) as unknown as typeof fetch;
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew />);

    const row = (await screen.findByText('lapsed.com')).closest('tr') as HTMLElement;
    expect(within(row).getByText('Expired: can be restored')).toBeInTheDocument();
    expect(within(row).getByText(/A restore fee applies; we confirm it before you pay/)).toBeInTheDocument();
    expect(within(row).queryByRole('button', { name: /Renew/ })).not.toBeInTheDocument();
    expect(within(row).queryByRole('button', { name: /Change name servers/ })).not.toBeInTheDocument();
    expect(within(row).queryByRole('button', { name: /Make public/ })).not.toBeInTheDocument();

    await user.click(within(row).getByRole('button', { name: 'Ask us to restore lapsed.com' }));

    expect(posts).toEqual([{ domain_id: ID }]);
    expect(await screen.findByText(/We will email you the restore price before anything is charged/)).toBeInTheDocument();
    expect(within(row).getByText(/Restore requested on/)).toBeInTheDocument();
    expect(within(row).queryByRole('button', { name: /Ask us to restore/ })).not.toBeInTheDocument();
  });

  it('in grace at a registrar that renews only before expiry: restore instead of Renew', async () => {
    const fetchImpl = vi.fn(() =>
      Promise.resolve(json(200, { domains: [domain({ expires_at: iso(-5), grace_ends_at: iso(25), redemption_ends_at: iso(55), restore: { renews_after_expiry: false, requested_at: null } })] })),
    ) as unknown as typeof fetch;
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew />);

    const row = (await screen.findByText('lapsed.com')).closest('tr') as HTMLElement;
    expect(within(row).getByText('Expired: in grace period')).toBeInTheDocument();
    expect(within(row).getByText(/can no longer be renewed online/)).toBeInTheDocument();
    expect(within(row).queryByRole('button', { name: 'Renew' })).not.toBeInTheDocument();
    expect(within(row).getByRole('button', { name: 'Ask us to restore lapsed.com' })).toBeInTheDocument();
  });

  it('past redemption: no longer registered, nothing to do', async () => {
    const fetchImpl = vi.fn(() => Promise.resolve(json(200, { domains: [domain({ expires_at: iso(-80), grace_ends_at: iso(-50), redemption_ends_at: iso(-20) })] }))) as unknown as typeof fetch;
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canRenew />);

    const row = (await screen.findByText('lapsed.com')).closest('tr') as HTMLElement;
    expect(within(row).getByText('This domain is no longer registered to you.')).toBeInTheDocument();
    expect(within(row).queryAllByRole('button')).toHaveLength(0);
  });

  it('a member who cannot manage domains sees the state but no restore button', async () => {
    const fetchImpl = vi.fn(() => Promise.resolve(json(200, { domains: [domain()] }))) as unknown as typeof fetch;
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canManage={false} />);

    const row = (await screen.findByText('lapsed.com')).closest('tr') as HTMLElement;
    expect(within(row).getByText('Expired: can be restored')).toBeInTheDocument();
    expect(within(row).queryByRole('button', { name: /Ask us to restore/ })).not.toBeInTheDocument();
  });
});
