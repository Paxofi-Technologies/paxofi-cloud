import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { ReconciliationPage } from './Reconciliation';
import type { StaffSession } from './adminApi';

const SESSION: StaffSession = { id: 'b'.repeat(32), fullName: 'Bola', email: 'bola@paxofi.test', roles: ['billing'], permissions: ['reports.view'], signIn: { password: true, passkeys: 0 }, csrfToken: 'csrf-1' };
const R = '/admin-api/v1/reconciliation';
const source = (over: Record<string, unknown> = {}) => ({ source: 'paystack', area: 'payments', label: 'Paystack', waiting: false, completed_at: '2027-01-14T01:00:00Z', late: false, code: null, compared: 12, cut_off: false, ...over });
const row = (over: Record<string, unknown> = {}) => ({
  id: 'a'.repeat(32),
  area: 'payments',
  label: 'Paystack',
  kind: 'payment_twice',
  subject: 'PXC-1, <img src=x>',
  ours: 'transaction 1',
  theirs: '5000.00 NGN',
  critical: true,
  state: 'open',
  first_seen_at: '2027-01-14T01:00:00Z',
  last_seen_at: '2027-01-14T01:00:00Z',
  state_changed_at: '2027-01-14T01:00:00Z',
  changed_by: null,
  may_change: true,
  notes: [],
  ...over,
});
const page = (over: Record<string, unknown> = {}) => ({ sources: [source()], counts: { open: 1, critical: 1 }, differences: [row()], more: false, may_check: true, ...over });

function api(body: unknown, posts: { status: number; body?: unknown } = { status: 200 }) {
  return vi.fn((_url: string, init?: RequestInit) => {
    const post = init?.method === 'POST';
    return Promise.resolve(new Response(JSON.stringify(post ? (posts.body ?? {}) : body), { status: post ? posts.status : body === null ? 500 : 200, headers: { 'content-type': 'application/json' } }));
  });
}
const show = (fetchImpl: ReturnType<typeof api>) => render(<ReconciliationPage session={SESSION} fetchImpl={fetchImpl as unknown as typeof fetch} />);
const sent = (fetchImpl: ReturnType<typeof api>) => fetchImpl.mock.calls.filter(([, init]) => init?.method === 'POST').map(([url, init]) => [url, JSON.parse(String(init?.body))] as unknown);

describe('ReconciliationPage (THREAT-MODEL-RECONCILIATION.md)', () => {
  it('says what was not checked, and never reads silence as good news', async () => {
    show(
      api(
        page({
          sources: [
            source(),
            source({ source: 'flutterwave', label: 'Flutterwave', late: true, code: 'permission_missing', completed_at: null }),
            source({ source: 'registrar:go54', label: 'go54', code: 'no_list' }),
            source({ source: 'hosting:1', label: 'Web 1', waiting: true }),
          ],
          differences: [],
        }),
      ),
    );
    const items = within((await screen.findByText('Flutterwave')).closest('ul') as HTMLElement).getAllByRole('listitem');
    expect(items[0]).toHaveTextContent(/12 looked at\.Checked$/);
    expect(items[1]).toHaveTextContent('Never compared yet. The last try failed: its key may not read the list of payments.');
    expect(items[1]).toHaveTextContent(/Not checked$/);
    expect(items[2]).toHaveTextContent('This registrar has no list');
    expect(items[2]).toHaveTextContent(/Partly checked$/);
    expect(items[3]).toHaveTextContent(/Waiting$/);
    expect(screen.getByText('None listed, but not everything above was checked.')).toBeInTheDocument();
  });

  it('solves a row only with a note, and shows the other side as plain text', async () => {
    const user = userEvent.setup();
    const fetchImpl = api(page());
    show(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'Paid twice' }));
    const dialog = screen.getByRole('dialog');
    expect(dialog).toHaveTextContent('Refund the one we did not book, at the gateway.');
    expect(document.querySelector('img')).toBeNull();
    await user.click(within(dialog).getByRole('button', { name: 'Mark as solved' }));
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Write a short note first');
    expect(sent(fetchImpl)).toEqual([]);
    await user.type(within(dialog).getByLabelText('Note'), ' Refunded there. ');
    await user.click(within(dialog).getByRole('button', { name: 'Mark as solved' }));
    expect(await screen.findByText('Saved.')).toBeInTheDocument();
    expect(sent(fetchImpl)).toEqual([[`${R}/change`, { id: 'a'.repeat(32), from: 'open', state: 'solved', note: 'Refunded there.' }]]);
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('keeps the window open when somebody else was first', async () => {
    const user = userEvent.setup();
    show(api(page(), { status: 409, body: { code: 'difference_changed' } }));
    await user.click(await screen.findByRole('button', { name: 'Paid twice' }));
    await user.click(screen.getByRole('button', { name: 'Mark as seen' }));
    expect(await screen.findByText(/Somebody else changed this row/)).toBeInTheDocument();
    expect(screen.getByRole('dialog')).toBeInTheDocument();
  });

  it('offers no change to a role that may only look, and shows who solved it', async () => {
    const user = userEvent.setup();
    show(api(page({ may_check: false, differences: [row({ may_change: false, state: 'solved', changed_by: 'Chika', notes: [{ name: 'Chika', body: 'Reversed.', created_at: '2027-01-14T09:00:00Z' }] })] })));
    expect(screen.queryByRole('button', { name: 'Compare now' })).toBeNull();
    await user.click(await screen.findByRole('button', { name: 'Paid twice' }));
    const dialog = screen.getByRole('dialog');
    expect(dialog).toHaveTextContent(/Solved .* by Chika\./);
    expect(dialog).toHaveTextContent('Reversed.');
    expect(dialog).toHaveTextContent('Your roles can see this row but not change it.');
    expect(within(dialog).queryByLabelText('Note')).toBeNull();
  });

  it('asks for a comparison, filters, and says when it cannot load', async () => {
    const user = userEvent.setup();
    const fetchImpl = api(page(), { status: 429, body: { code: 'compared_too_soon' } });
    const view = show(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'Compare now' }));
    expect(await screen.findByText(/less than an hour ago/)).toBeInTheDocument();
    expect(sent(fetchImpl)).toEqual([[`${R}/check`, {}]]);
    await user.selectOptions(screen.getByLabelText('About'), 'domains');
    await user.selectOptions(screen.getByLabelText('State'), 'solved');
    expect(fetchImpl.mock.lastCall?.[0]).toBe(`${R}?state=solved&area=domains&page=1`);
    view.unmount();
    show(api(null));
    expect(await screen.findByText('The page could not be loaded. Try again shortly.')).toBeInTheDocument();
  });
});
