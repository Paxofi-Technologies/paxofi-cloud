import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { expect, it, vi } from 'vitest';
import { AdminApp } from './AdminApp';

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
const STAFF = { id: 's-1', full_name: 'Ada Lovelace', email: 'ada@example.ng', roles: ['security_admin'], permissions: ['staff.manage'], sign_in: { password: true, passkeys: 0 } };
const row = (n: number, area: string, title: string) => ({ id: String(n).padStart(32, '0'), area, title, created_at: '2027-01-02T09:00:00Z', read: false });

it('shows the staff member their alerts, opens only pages they may open, and keeps the page out of the menu (NB-9)', async () => {
  let rows = [row(1, 'staff', 'Bola set up their sign-in'), row(2, 'orders', 'Order PX-1 needs a person')];
  const posts: string[] = [];
  const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
    if (path === '/admin-api/v1/auth/session') return Promise.resolve(json(200, { staff: STAFF, csrf_token: 'c'.repeat(43) }));
    if (path === '/admin-api/v1/notifications/read') {
      const { id } = JSON.parse(String(init?.body)) as { id: string };
      posts.push(id);
      rows = rows.map((r) => (r.id === id ? { ...r, read: true } : r));
    }
    if (path.startsWith('/admin-api/v1/notifications')) return Promise.resolve(json(200, { notifications: rows, unread: rows.filter((r) => !r.read).length }));
    return Promise.resolve(json(404, { code: 'x' }));
  });
  window.history.replaceState(null, '', '/');
  render(<AdminApp path="/" fetchImpl={fetchImpl as unknown as typeof fetch} credentials={null} />);

  await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 2 unread' }));
  expect(screen.getByText('You have 2 new alerts.')).toBeInTheDocument();
  expect(within(screen.getByRole('navigation', { name: 'Main' })).queryByText('Notifications')).toBeNull();
  // Orders needs customer.view: the alert is marked as read, but the page stays.
  await userEvent.click(screen.getByRole('button', { name: /needs a person/ }));
  expect(window.location.pathname).toBe('/');
  await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 1 unread' }));
  expect(screen.getByText('You have 1 new alert.')).toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: 'See all' }));
  expect(window.location.pathname).toBe('/notifications');
  expect(screen.getByText(/^Alerts for your role from the last 90 days/)).toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: /set up their sign-in/ }));
  expect(window.location.pathname).toBe('/staff');
  expect(posts).toEqual([row(2, '', '').id, row(1, '', '').id]);
});

it('says on the overview when the alerts could not be read, instead of "none"', async () => {
  const fetchImpl = vi.fn((path: string) => Promise.resolve(path === '/admin-api/v1/auth/session' ? json(200, { staff: STAFF, csrf_token: 'c'.repeat(43) }) : json(503, { code: 'x' })));
  render(<AdminApp path="/" fetchImpl={fetchImpl as unknown as typeof fetch} credentials={null} />);

  expect(await screen.findByText('Your alerts could not be checked. Try again in a moment.')).toBeInTheDocument();
  expect(screen.queryByText('You have no new alerts.')).toBeNull();
});
