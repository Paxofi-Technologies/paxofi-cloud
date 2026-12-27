import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { App } from '../App';

const SESSION = { identity: { full_name: 'Ada Okafor', email: 'ada@example.ng' }, csrf_token: 'csrf-1', role: 'owner', permissions: ['orders.view', 'domains.view'] };
const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
const notice = (n: number, over: Record<string, unknown> = {}) => ({ id: String(n).padStart(32, '0'), area: 'domains', title: `shop${n}.ng expires tomorrow`, created_at: '2027-01-02T09:00:00Z', read: false, ...over });

/** A server with these notices; marking works as on the real one. */
function setup(items: ReturnType<typeof notice>[], fail = false) {
  let rows = items;
  const posts: { headers: Record<string, string>; body: { id: string; older: boolean } }[] = [];
  const answer = () => (fail ? json(500, {}) : json(200, { notifications: rows, unread: rows.filter((r) => !r.read).length }));
  const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
    if (path === '/api/v1/auth/session') return Promise.resolve(json(200, SESSION));
    if (path === '/api/v1/notifications/read') {
      const body = JSON.parse(String(init?.body)) as { id: string; older: boolean };
      posts.push({ headers: init?.headers as Record<string, string>, body });
      rows = rows.map((r) => (body.older || r.id === body.id ? { ...r, read: true } : r));
      return Promise.resolve(answer());
    }
    if (path === '/api/v1/notifications') return Promise.resolve(answer());
    return Promise.resolve(json(404, { code: 'x' }));
  });
  window.history.replaceState(null, '', '/');
  render(<App path="/" fetchImpl={fetchImpl as unknown as typeof fetch} navigate={vi.fn()} />);
  return { posts, asked: () => fetchImpl.mock.calls.filter(([p]) => p === '/api/v1/notifications').length };
}

describe('Notification bell (THREAT-MODEL-NOTIFICATIONS.md)', () => {
  it('counts what is unread, shows the newest five, and marks all as read up to the newest shown', async () => {
    const { posts } = setup([1, 2, 3, 4, 5, 6].map((n) => notice(n)));
    await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 6 unread' }));
    const panel = within(screen.getByRole('dialog', { name: 'Notifications' }));
    expect(panel.getAllByRole('listitem')).toHaveLength(5);

    await userEvent.click(panel.getByRole('button', { name: 'Mark all as read' }));
    expect(await screen.findByRole('button', { name: 'Notifications' })).toBeInTheDocument();
    expect(posts).toEqual([{ headers: expect.objectContaining({ 'X-CSRF-Token': 'csrf-1' }) as unknown, body: { id: notice(1).id, older: true } }]);
    expect(panel.queryByRole('button', { name: 'Mark all as read' })).toBeNull();

    await userEvent.click(panel.getByRole('button', { name: 'See all' }));
    expect(window.location.pathname).toBe('/notifications');
    expect(await screen.findByRole('heading', { name: 'All read' })).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: /expires tomorrow/ })).toHaveLength(6);
  });

  it('opens the part of the portal a notice is about and marks only that one', async () => {
    const { posts } = setup([notice(1), notice(2)]);
    await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 2 unread' }));
    await userEvent.click(screen.getByRole('button', { name: /shop2\.ng/ }));
    expect(window.location.pathname).toBe('/my-domains');
    expect(await screen.findByRole('button', { name: 'Notifications, 1 unread' })).toBeInTheDocument();
    expect(posts.map((p) => p.body)).toEqual([{ id: notice(2).id, older: false }]);
  });

  it('stays on the page when the role cannot open that part, and an unknown area leads nowhere (NB-7)', async () => {
    setup([notice(1, { area: 'billing', title: 'We need to check a payment' }), notice(2, { area: 'https://evil.example', title: 'Click here' })]);
    await userEvent.click(await screen.findByRole('button', { name: /^Notifications, / }));
    await userEvent.click(screen.getByRole('button', { name: /check a payment/ }));
    expect(window.location.pathname).toBe('/');
    await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 1 unread' }));
    await userEvent.click(screen.getByRole('button', { name: /Click here/ }));
    expect(window.location.href).toBe(`${window.location.origin}/`);
  });

  it('shows markup in a title as text (N-3)', async () => {
    setup([notice(1, { title: '<img src=x onerror=alert(1)>' })]);
    await userEvent.click(await screen.findByRole('button', { name: /^Notifications, / }));
    expect(screen.getByText('<img src=x onerror=alert(1)>')).toBeInTheDocument();
    expect(document.querySelector('img[src="x"]')).toBeNull();
  });

  it('asks on opening a page and the bell, never on a timer (NB-6)', async () => {
    const interval = vi.spyOn(window, 'setInterval');
    const { asked } = setup([]);
    await waitFor(() => expect(asked()).toBe(1));
    await userEvent.click(await screen.findByRole('button', { name: 'Notifications' }));
    expect(await screen.findByText(/^Nothing yet/)).toBeInTheDocument();
    await waitFor(() => expect(asked()).toBe(2));
    expect(interval.mock.calls.filter(([, ms]) => (ms ?? 0) >= 1000)).toEqual([]);
    interval.mockRestore();
  });

  it('says so when notices cannot be read, without a made-up count', async () => {
    setup([notice(1)], true);
    await userEvent.click(await screen.findByRole('button', { name: 'Notifications' }));
    expect(await screen.findByText(/could not be updated/)).toBeInTheDocument();
  });
});
