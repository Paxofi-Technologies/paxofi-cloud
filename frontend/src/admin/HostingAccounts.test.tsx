import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { expectLabelledCells } from '../test/stackedTable';
import type { StaffSession } from './adminApi';
import { HostingAccountsPage } from './HostingAccounts';

const row = (over: Record<string, unknown> = {}) => ({
  id: 's'.repeat(32), order_id: 'o'.repeat(32), order_number: 'PXO-2026-000001', domain: 'shop-test.com', plan: 'Starter', state: 'active', server: 'Web 1', user_name: 'k3abcdef', simulated: true,
  created_at: '2026-12-26T12:00:00+00:00', paid_until: '2027-12-26T12:00:00+00:00', ...over,
});
const session = (permissions: string[] = ['customer.view']) => ({ csrfToken: 'csrf-1', permissions }) as unknown as StaffSession;
const reply = (status: number, services: unknown[]) => Promise.resolve(new Response(JSON.stringify({ services, limit: 100 }), { status, headers: { 'content-type': 'application/json' } }));

describe('HostingAccountsPage (THREAT-MODEL-HOSTING.md HO-34)', () => {
  it('lists accounts and searches by domain', async () => {
    const fetchImpl = vi.fn((path: string) => reply(200, path.endsWith('domain=') ? [row(), row({ id: 't'.repeat(32), domain: 'two-test.com', state: 'creating', paid_until: null })] : []));
    render(<HostingAccountsPage session={session()} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    const table = await screen.findByRole('table');
    expectLabelledCells(table);
    expect(table).toHaveTextContent('k3abcdef');
    expect(table).toHaveTextContent('Being set up');
    expect(screen.queryByRole('button', { name: /cPanel/ })).toBeNull();

    await userEvent.type(screen.getByLabelText('Domain starts with'), 'Nothing');
    await userEvent.click(screen.getByRole('button', { name: 'Search' }));
    expect(await screen.findByText(/No hosting account for a domain that starts with nothing/)).toBeInTheDocument();
    expect(fetchImpl).toHaveBeenLastCalledWith('/admin-api/v1/hosting-services?domain=nothing', expect.anything());
  });

  it('shows a change of plan that waits, and a credit that could not be booked (HO-43)', async () => {
    const services = [row({ change: { plan: 'Business', state: 'applying', code: 'hosting_writes_off' }, credit_stuck: true })];
    render(<HostingAccountsPage session={session()} fetchImpl={vi.fn(() => reply(200, services)) as unknown as typeof fetch} />);
    expect(await screen.findByText(/Changing to Business: being applied\. Hosting changes are switched off/)).toBeInTheDocument();
    expect(screen.getByText(/not booked: refund it by hand/)).toBeInTheDocument();
  });

  it('shows an unpaid renewal and a refunded one (HO-44, HO-57)', async () => {
    const services = [row({ renewal_invoice: 'PXC-2027-000042' }), row({ id: 't'.repeat(32), renewal_refunded: 'before_start' }), row({ id: 'u'.repeat(32), renewal_refunded: 'after_start' })];
    render(<HostingAccountsPage session={session()} fetchImpl={vi.fn(() => reply(200, services)) as unknown as typeof fetch} />);
    expect(await screen.findByText('Renewal invoice PXC-2027-000042 is not paid')).toBeInTheDocument();
    expect(screen.getByText(/taken back/)).toBeInTheDocument();
    expect(screen.getByText(/decide whether to keep it/)).toBeInTheDocument();
  });

  it('shows why hosting is off, what the server waits for and what was not renewed (HO-53, HO-56, HO-64)', async () => {
    const services = [
      row({ state: 'suspended', stop_reasons: ['abuse', 'billing'] }),
      row({ id: 't'.repeat(32), stop_reasons: ['billing'], server_waits: true, server_code: 'hosting_writes_off', late_and_running: true }),
      row({ id: 'u'.repeat(32), state: 'suspended', server_waits: true, renews: false }),
    ];
    render(<HostingAccountsPage session={session()} fetchImpl={vi.fn(() => reply(200, services)) as unknown as typeof fetch} />);
    expect(await screen.findByText('Reason: abuse, not paid or not renewed')).toBeInTheDocument();
    expect(screen.getByText('Waiting to be suspended on the server: Hosting changes are switched off on Operating switches')).toBeInTheDocument();
    expect(screen.getByText('Waiting to be brought back on the server')).toBeInTheDocument();
    expect(screen.getByText('Period over, still running')).toBeInTheDocument();
    expect(screen.getByText('The customer turned renewal off')).toBeInTheDocument();
  });

  it('lets billing staff release a held list with a fresh code, and nobody else (HO-51)', async () => {
    const hold = { day: '2027-12-04', wanted: 11, running: 20, services: [{ domain: 'late-test.com', paid_until: '2027-12-01T12:00:00+00:00' }] };
    let released = false;
    const fetchImpl = vi.fn((_path: string, init?: RequestInit) => {
      if (init?.method === 'POST') released = true;
      return Promise.resolve(new Response(JSON.stringify({ services: [], limit: 100, hold: released ? null : hold }), { status: 200, headers: { 'content-type': 'application/json' } }));
    });
    const { unmount } = render(<HostingAccountsPage session={session()} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    expect(await screen.findByText(/11 of 20 running services were due/)).toBeInTheDocument();
    expect(screen.getByText(/late-test\.com, paid until/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Release the list' })).toBeNull();
    unmount();

    render(<HostingAccountsPage session={session(['customer.view', 'service.suspend.billing'])} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    await userEvent.click(await screen.findByRole('button', { name: 'Release the list' }));
    const dialog = within(screen.getByRole('dialog'));
    await userEvent.type(dialog.getByRole('textbox'), '123456');
    await userEvent.click(dialog.getByRole('button', { name: 'Release the list' }));
    await waitFor(() => expect(screen.queryByText(/11 of 20 running services/)).toBeNull());
    const post = fetchImpl.mock.calls.find(([, init]) => init?.method === 'POST');
    expect(post?.[0]).toBe('/admin-api/v1/hosting-suspensions/release');
    expect(JSON.parse(String(post?.[1]?.body))).toEqual({ day: '2027-12-04', code: '123456' });
  });

  it('lets staff stop an account and lift that, with a reason, a note and a code (HO-54)', async () => {
    let stop: unknown = null;
    const posts: { path: string; body: unknown }[] = [];
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (init?.method === 'POST') {
        posts.push({ path, body: JSON.parse(String(init.body)) });
        stop = path.endsWith('/stop') ? { cause: 'spam', note: 'Report 12', by: 'Bola Ade', at: '2026-12-26T12:00:00+00:00' } : null;
        return Promise.resolve(new Response('{"status":"saved"}', { status: 200, headers: { 'content-type': 'application/json' } }));
      }
      return reply(200, [row({ stop, stop_reasons: stop === null ? [] : ['abuse', 'billing'], can_give_days: true })]);
    });
    const { unmount } = render(<HostingAccountsPage session={session()} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    await screen.findByText('shop-test.com');
    expect(screen.queryByRole('columnheader', { name: 'Actions' })).toBeNull();
    unmount();

    render(<HostingAccountsPage session={session(['customer.view', 'hosting.suspend'])} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    await userEvent.click(await screen.findByRole('button', { name: 'Stop the hosting of shop-test.com' }));
    expect(screen.queryByRole('button', { name: /more time/ })).toBeNull();
    expectLabelledCells(screen.getByRole('table', { hidden: true }));
    const dialog = within(screen.getByRole('dialog'));
    const send = dialog.getByRole('button', { name: 'Stop hosting' });
    await userEvent.type(dialog.getByRole('textbox', { name: /code/i }), '123456');
    await userEvent.click(send);
    expect(dialog.getByText('Choose a reason.')).toBeInTheDocument();
    await userEvent.selectOptions(dialog.getByLabelText('Reason the customer is told'), 'spam');
    await userEvent.click(send);
    expect(dialog.getByText(/Write a note/)).toBeInTheDocument();
    await userEvent.type(dialog.getByLabelText('Note for staff'), 'Report 12');
    await userEvent.click(send);
    expect(await screen.findByText(/Sending spam: Report 12 \(Bola Ade/)).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Lift the stop of shop-test.com' }));
    const lift = within(screen.getByRole('dialog'));
    expect(lift.getByText(/stays suspended until it is/)).toBeInTheDocument();
    await userEvent.type(lift.getByLabelText('Note for staff'), 'Cleaned');
    await userEvent.type(lift.getByRole('textbox', { name: /code/i }), '123456');
    await userEvent.click(lift.getByRole('button', { name: 'Lift the stop' }));
    await waitFor(() => expect(posts).toHaveLength(2));
    expect(posts).toEqual([
      { path: '/admin-api/v1/hosting-services/stop', body: { service_id: 's'.repeat(32), cause: 'spam', note: 'Report 12', code: '123456' } },
      { path: '/admin-api/v1/hosting-services/lift', body: { service_id: 's'.repeat(32), note: 'Cleaned', code: '123456' } },
    ]);
  });

  it('lets billing staff give a late customer more time (HO-72)', async () => {
    const posts: unknown[] = [];
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (init?.method === 'POST') {
        posts.push([path, JSON.parse(String(init.body))]);
        return Promise.resolve(new Response('{"title":"x","code":"nothing_due"}', { status: 409, headers: { 'content-type': 'application/problem+json' } }));
      }
      return reply(200, [row({ can_give_days: true, renewal_invoice: 'PXC-2027-000042', paid_until: '2027-12-01T12:00:00+00:00' }), row({ id: 't'.repeat(32), domain: 'given-test.com', extra_days: 5 })]);
    });
    render(<HostingAccountsPage session={session(['customer.view', 'service.suspend.billing'])} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    expect(await screen.findByText('5 more days given to pay')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Stop the hosting/ })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Give given-test.com more time to pay' })).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Give shop-test.com more time to pay' }));
    const dialog = within(screen.getByRole('dialog'));
    await userEvent.selectOptions(dialog.getByLabelText('More days'), '10');
    expect(dialog.getByText(/Suspended if unpaid from .*14 Dec 2027.*Ends .*10 Jan 2028/)).toBeInTheDocument();
    await userEvent.type(dialog.getByLabelText('Note for staff'), 'Pays on the 10th');
    await userEvent.type(dialog.getByRole('textbox', { name: /code/i }), '123456');
    await userEvent.click(dialog.getByRole('button', { name: 'Give 10 more days' }));
    await waitFor(() => expect(posts).toEqual([['/admin-api/v1/hosting-services/extra-days', { service_id: 's'.repeat(32), days: 10, note: 'Pays on the 10th', code: '123456' }]]));
  });

  it('says when the list cannot be loaded', async () => {
    render(<HostingAccountsPage session={session()} fetchImpl={vi.fn(() => reply(500, [])) as unknown as typeof fetch} />);
    expect(await screen.findByText(/could not be loaded/)).toBeInTheDocument();
  });

  it('shows how long the files of ended hosting are kept, and lets staff keep them longer (HO-82, HO-84)', async () => {
    const closure = { kept_until: '2027-12-15T12:00:00+00:00', noticed_at: null, hold: null, comeback: null };
    const posts: unknown[] = [];
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (init?.method === 'POST') {
        posts.push([path, JSON.parse(String(init.body))]);
        return Promise.resolve(new Response('{}', { status: 200, headers: { 'content-type': 'application/json' } }));
      }
      return reply(200, [
        row({ state: 'terminated', closure }),
        row({ id: 't'.repeat(32), domain: 'held-test.com', state: 'terminated', closure: { ...closure, noticed_at: '2027-12-12T12:00:00+00:00', hold: { at: '2027-12-13T12:00:00+00:00', note: 'Police request 7', by: 'Bola' }, comeback: 'lapsed' } }),
        row({ id: 'u'.repeat(32), domain: 'old-test.com' }),
      ]);
    });
    const { unmount } = render(<HostingAccountsPage session={session()} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    expect(await screen.findByText(/Last warning not sent yet/)).toBeInTheDocument();
    expect(screen.getByText(/Kept longer: Police request 7 \(Bola/)).toBeInTheDocument();
    expect(screen.getByText('The customer asked for it back and did not pay in time')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /the files of/ })).toBeNull();
    unmount();

    render(<HostingAccountsPage session={session(['customer.view', 'hosting.suspend'])} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    await userEvent.click(await screen.findByRole('button', { name: 'Keep the files of shop-test.com' }));
    const keep = within(screen.getByRole('dialog'));
    await userEvent.type(keep.getByLabelText('Note for staff'), 'Dispute 4');
    await userEvent.type(keep.getByLabelText(/code/i), '123456');
    await userEvent.click(keep.getByRole('button', { name: 'Keep the files' }));
    await waitFor(() => expect(posts).toHaveLength(1));
    await userEvent.click(await screen.findByRole('button', { name: 'Stop keeping the files of held-test.com' }));
    const release = within(screen.getByRole('dialog'));
    expect(release.getByText(/The customer has had the last warning/)).toBeInTheDocument();
    await userEvent.type(release.getByLabelText('Note for staff'), 'Settled');
    await userEvent.type(release.getByLabelText(/code/i), '123456');
    await userEvent.click(release.getByRole('button', { name: 'Stop keeping' }));
    await waitFor(() => expect(posts).toHaveLength(2));
    expect(posts).toEqual([
      ['/admin-api/v1/hosting-services/keep', { service_id: 's'.repeat(32), note: 'Dispute 4', code: '123456' }],
      ['/admin-api/v1/hosting-services/stop-keeping', { service_id: 't'.repeat(32), note: 'Settled', code: '123456' }],
    ]);
    expect(screen.queryByRole('button', { name: /files of old-test/ })).toBeNull();
  });

  it('lets staff approve ended hosting for deletion, never what they stopped themselves (HO-83)', async () => {
    const ready = (over: Record<string, unknown>) => ({ service_id: 'a'.repeat(32), domain: 'old-test.com', plan: 'Starter', server: 'Web 1', ended_at: '2027-01-30T08:00:00+00:00', kept_until: '2027-02-13T08:00:00+00:00', noticed_at: '2027-02-10T08:00:00+00:00', backup_on: '2027-02-14', last_code: null, own_stop: false, ...over });
    let approved = false;
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      if (init?.method === 'POST') {
        approved = true;
        return Promise.resolve(new Response('{"status":"saved"}', { status: 200, headers: { 'content-type': 'application/json' } }));
      }
      if (!path.endsWith('/hosting-deletions')) return reply(200, [row({ state: 'terminated', removed_at: '2027-02-15T09:00:00+00:00' })]);
      const list = [ready({ service_id: 'b'.repeat(32), domain: 'mine-test.com', own_stop: true, backup_on: null, last_code: 'still_there' }), ...(approved ? [] : [ready({})])];
      const recent = approved ? [{ domain: 'old-test.com', state: 'approved', approved_at: '2027-02-15T09:00:00+00:00', approved_by: 'Bola Ade', changed_at: '2027-02-15T09:00:00+00:00' }] : [];
      return Promise.resolve(new Response(JSON.stringify({ ready: list, recent, switched_on: false, per_day: 20, left_today: 20 }), { status: 200, headers: { 'content-type': 'application/json' } }));
    });
    const { unmount } = render(<HostingAccountsPage session={session()} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    expect(await screen.findByText(/^Files deleted/)).toBeInTheDocument();
    expect(screen.queryByText('Ready to delete')).toBeNull();
    unmount();

    render(<HostingAccountsPage session={session(['customer.view', 'hosting.delete'])} fetchImpl={fetchImpl as unknown as typeof fetch} />);
    expectLabelledCells(await screen.findByRole('table', { name: 'Ready to delete' }));
    expect(screen.getByText(/switched off on Operating switches/)).toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: 'mine-test.com' })).toBeDisabled();
    expect(screen.getByText(/the server was asked, but still has the account/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Approve deleting' })).toBeDisabled();
    await userEvent.click(screen.getByRole('checkbox', { name: 'old-test.com' }));
    await userEvent.click(screen.getByRole('button', { name: 'Approve deleting 1' }));
    const dialog = within(screen.getByRole('dialog'));
    expect(dialog.getByText('old-test.com')).toBeInTheDocument();
    await userEvent.type(dialog.getByRole('textbox'), '123456');
    await userEvent.click(dialog.getByRole('button', { name: 'Approve deleting 1' }));
    expect(await screen.findByText('Approved, waiting')).toBeInTheDocument();
    const post = fetchImpl.mock.calls.find(([, init]) => init?.method === 'POST');
    expect(post?.[0]).toBe('/admin-api/v1/hosting-deletions/approve');
    expect(JSON.parse(String(post?.[1]?.body))).toEqual({ service_ids: ['a'.repeat(32)], code: '123456' });
  });
});
