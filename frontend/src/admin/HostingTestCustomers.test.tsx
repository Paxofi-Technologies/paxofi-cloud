import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { SwitchesPage } from './Switches';
import type { StaffSession } from './adminApi';

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });

const ADMIN: StaffSession = {
  id: 'a'.repeat(32),
  fullName: 'Ada Admin',
  email: 'ada@paxofi.test',
  roles: ['security_admin'],
  permissions: ['operations.switches.view', 'operations.switches.manage'],
  signIn: { password: true, passkeys: 1 },
  csrfToken: 'csrf-token',
};
const HOSTING = {
  switch: 'hosting_sales',
  scope: '',
  label: 'Hosting sales',
  help: 'Who can buy new web hosting.',
  per_registrar: false,
  on: false,
  level: 'off',
  levels: ['on', 'test', 'off'],
  changed_at: null,
  changed_by: null,
  request: null,
};
const LISTED = { account_id: 'c'.repeat(32), email: 'tester@example.test', added_at: '2026-12-30T09:00:00+00:00' };

function server(customers: unknown[], post: () => Response = () => json(200, { status: 'ok' })) {
  return vi.fn((url: string, init?: RequestInit) =>
    Promise.resolve(init?.method === 'POST' ? post() : String(url).endsWith('/test-customers') ? json(200, { customers, limit: 20 }) : json(200, { switches: [HOSTING], history: [] })),
  ) as unknown as typeof fetch;
}

const sent = (fetchImpl: typeof fetch) => vi.mocked(fetchImpl).mock.calls.filter(([, init]) => init?.method === 'POST').map(([url, init]) => [String(url), JSON.parse(String(init?.body)) as unknown]);

describe('Hosting sales (OS-25, HO-93, HO-94)', () => {
  it('offers its own settings, and Test customers only needs a second person', async () => {
    const fetchImpl = server([], () => json(200, { status: 'requested', id: 'e'.repeat(32), expires_at: null }));
    render(<SwitchesPage session={ADMIN} fetchImpl={fetchImpl} />);

    fireEvent.click(await screen.findByRole('button', { name: 'Change Hosting sales' }));
    const dialog = within(screen.getByRole('dialog', { name: 'Change hosting sales' }));
    expect(dialog.getAllByRole('radio')).toHaveLength(2);
    expect(dialog.queryByText(/registrar/i)).not.toBeInTheDocument();
    fireEvent.click(dialog.getByRole('radio', { name: /^Test customers only/ }));
    expect(dialog.getByText(/needs a second person/)).toBeInTheDocument();
    fireEvent.change(dialog.getByLabelText(/Reason/), { target: { value: 'Server tests' } });
    fireEvent.change(dialog.getByLabelText(/code/i), { target: { value: '123456' } });
    fireEvent.click(dialog.getByRole('button', { name: 'Save setting' }));

    expect(await screen.findByText(/Asked to set Hosting sales to Test customers only/)).toBeInTheDocument();
    expect(sent(fetchImpl)).toEqual([['/admin-api/v1/operating-switches/set-level', { switch: 'hosting_sales', scope: '', level: 'test', reason: 'Server tests', code: '123456' }]]);
  });

  it('adds a test customer by email', async () => {
    const fetchImpl = server([]);
    render(<SwitchesPage session={ADMIN} fetchImpl={fetchImpl} />);

    expect(await screen.findByText('Nobody is on the list.')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Add a test customer' }));
    const dialog = within(screen.getByRole('dialog'));
    fireEvent.change(dialog.getByLabelText(/code/i), { target: { value: '123456' } });
    fireEvent.click(dialog.getByRole('button', { name: 'Add' }));
    expect(await dialog.findByText('Type the email they sign in with.')).toBeInTheDocument();
    expect(sent(fetchImpl)).toHaveLength(0);

    fireEvent.change(dialog.getByLabelText(/email/i), { target: { value: ' Tester@Example.test ' } });
    fireEvent.click(dialog.getByRole('button', { name: 'Add' }));
    expect(await screen.findByText('tester@example.test is a hosting test customer.')).toBeInTheDocument();
    expect(sent(fetchImpl)).toEqual([['/admin-api/v1/operating-switches/test-customers', { email: 'tester@example.test', code: '123456' }]]);
  });

  it('removes one, and explains a refusal', async () => {
    const fetchImpl = server([LISTED], () => json(404, { code: 'customer_not_found' }));
    render(<SwitchesPage session={ADMIN} fetchImpl={fetchImpl} />);

    fireEvent.click(await screen.findByRole('button', { name: 'Remove tester@example.test' }));
    const dialog = within(screen.getByRole('dialog'));
    fireEvent.change(dialog.getByLabelText(/code/i), { target: { value: '123456' } });
    fireEvent.click(dialog.getByRole('button', { name: 'Remove' }));
    expect(await dialog.findByText(/No customer found/)).toBeInTheDocument();
    expect(sent(fetchImpl)).toEqual([['/admin-api/v1/operating-switches/test-customers/remove', { account_id: LISTED.account_id, code: '123456' }]]);
  });

  it('is not shown or asked for by staff who cannot change switches', async () => {
    const fetchImpl = server([LISTED]);
    render(<SwitchesPage session={{ ...ADMIN, permissions: ['operations.switches.view'] }} fetchImpl={fetchImpl} />);

    expect(await screen.findByRole('heading', { name: 'Hosting sales' })).toBeInTheDocument();
    expect(screen.queryByText('Hosting test customers')).not.toBeInTheDocument();
    expect(vi.mocked(fetchImpl)).toHaveBeenCalledTimes(1);
  });
});
