import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { MfaResetsPage } from './MfaResets';
import type { StaffSession } from './adminApi';

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

const SESSION: StaffSession = {
  id: 'b'.repeat(32),
  fullName: 'Sam Support',
  email: 'sam@paxofi.test',
  roles: ['support'],
  permissions: ['customer.mfa_reset'],
  signIn: { password: true, passkeys: 0 },
  csrfToken: 'csrf-token',
};

const PENDING = {
  id: 'c'.repeat(32),
  email: 'a***@e***.ng',
  staff_id: 'e'.repeat(32),
  approved_by: 'b'.repeat(32),
  checks: ['sign_in_inbox', 'phone_call'],
  reference: 'TKT-1042',
  created_at: '2026-12-20T09:00:00+00:00',
  effective_at: '2026-12-21T09:00:00+00:00',
  state: 'pending',
  mine: false,
};

/** T-81: asked by another member, not yet approved. */
const AWAITING = { ...PENDING, id: 'f'.repeat(32), approved_by: null, effective_at: null, state: 'awaiting_approval' };

type Handler = (url: string, init?: RequestInit) => Response;

function server(handler: Handler) {
  return vi.fn((url: string, init?: RequestInit) => Promise.resolve(handler(url, init))) as unknown as typeof fetch;
}

function posts(fetchImpl: typeof fetch): Array<[string, Record<string, unknown>, Headers]> {
  return vi
    .mocked(fetchImpl)
    .mock.calls.filter(([, init]) => init?.method === 'POST')
    .map(([url, init]) => [String(url), JSON.parse(String(init?.body)) as Record<string, unknown>, new Headers(init?.headers)]);
}

describe('MfaResetsPage (IAM-013, §6.35, T-81)', () => {
  it('lists recent resets with masked addresses and their state', async () => {
    render(<MfaResetsPage session={SESSION} fetchImpl={server(() => json(200, { resets: [PENDING, { ...PENDING, id: 'd'.repeat(32), state: 'done' }] }))} />);

    const table = within(await screen.findByRole('table'));
    expect(table.getAllByText('a***@e***.ng')).toHaveLength(2);
    expect(table.getByText('Waiting 24 hours')).toBeInTheDocument();
    expect(table.getByText('Done')).toBeInTheDocument();
    expect(table.getAllByText(/Phone call to the number on the account/)).toHaveLength(2);
    expect(table.getAllByRole('button', { name: 'Cancel' })).toHaveLength(1);
  });

  it('needs two checks and a code before anything is sent', async () => {
    const fetchImpl = server(() => json(200, { resets: [] }));
    render(<MfaResetsPage session={SESSION} fetchImpl={fetchImpl} />);
    await screen.findByText('No resets in the last 30 days.');

    fireEvent.change(screen.getByLabelText('Customer sign-in email'), { target: { value: 'ada@example.ng' } });
    fireEvent.click(screen.getByLabelText('Wrote from the sign-in email address'));
    fireEvent.click(screen.getByRole('button', { name: 'Ask for reset' }));

    expect(await screen.findByText('Record at least two checks.')).toBeInTheDocument();
    expect(posts(fetchImpl)).toHaveLength(0);
  });

  it('asks with the checks, reference and fresh code, then reloads the list', async () => {
    const fetchImpl = server((_url, init) => (init?.method === 'POST' ? json(200, { status: 'awaiting_approval', id: AWAITING.id }) : json(200, { resets: [] })));
    render(<MfaResetsPage session={SESSION} fetchImpl={fetchImpl} />);
    await screen.findByText('No resets in the last 30 days.');

    fireEvent.change(screen.getByLabelText('Customer sign-in email'), { target: { value: ' ada@example.ng ' } });
    fireEvent.click(screen.getByLabelText('Wrote from the sign-in email address'));
    fireEvent.click(screen.getByLabelText('Phone call to the number on the account'));
    fireEvent.change(screen.getByLabelText('Ticket reference'), { target: { value: 'TKT-1042' } });
    fireEvent.change(screen.getByLabelText('Authenticator code'), { target: { value: '123456' } });
    fireEvent.click(screen.getByRole('button', { name: 'Ask for reset' }));

    expect(await screen.findByText(/A different member of staff must approve it within a day; until then nothing is sent to the customer./)).toBeInTheDocument();
    expect(posts(fetchImpl)).toHaveLength(1);
    const [url, body, headers] = posts(fetchImpl)[0] ?? ['', {}, new Headers()];
    expect(url).toBe('/admin-api/v1/customer-mfa-resets');
    expect(body).toEqual({ email: 'ada@example.ng', checks: ['sign_in_inbox', 'phone_call'], reference: 'TKT-1042', code: '123456' });
    expect(headers.get('X-CSRF-Token')).toBe('csrf-token');
    // The reload starts just after the message appears, so wait for it.
    await waitFor(() => expect(vi.mocked(fetchImpl).mock.calls.filter(([, init]) => init?.method === 'GET')).toHaveLength(2));
  });

  it('explains a refused schedule', async () => {
    const fetchImpl = server((_url, init) => (init?.method === 'POST' ? json(409, { code: 'mfa_reset_pending' }) : json(200, { resets: [] })));
    render(<MfaResetsPage session={SESSION} fetchImpl={fetchImpl} />);
    await screen.findByText('No resets in the last 30 days.');

    fireEvent.change(screen.getByLabelText('Customer sign-in email'), { target: { value: 'ada@example.ng' } });
    fireEvent.click(screen.getByLabelText('Checked an ID document'));
    fireEvent.click(screen.getByLabelText('Confirmed a recent payment'));
    fireEvent.change(screen.getByLabelText('Ticket reference'), { target: { value: 'T-1' } });
    fireEvent.change(screen.getByLabelText('Authenticator code'), { target: { value: '123456' } });
    fireEvent.click(screen.getByRole('button', { name: 'Ask for reset' }));

    expect(await screen.findByText(/already has a reset waiting/)).toBeInTheDocument();
  });

  it('cancels a waiting reset with a fresh code', async () => {
    const fetchImpl = server((_url, init) => (init?.method === 'POST' ? json(200, { status: 'cancelled' }) : json(200, { resets: [PENDING] })));
    render(<MfaResetsPage session={SESSION} fetchImpl={fetchImpl} />);

    fireEvent.click(await screen.findByRole('button', { name: 'Cancel' }));
    const dialog = within(await screen.findByRole('dialog'));
    fireEvent.change(dialog.getByLabelText('Authenticator code'), { target: { value: '654321' } });
    fireEvent.click(dialog.getByRole('button', { name: 'Cancel reset' }));

    await vi.waitFor(() => expect(posts(fetchImpl)).toHaveLength(1));
    const [url, body] = posts(fetchImpl)[0] ?? ['', {}];
    expect(url).toBe('/admin-api/v1/customer-mfa-resets/cancel');
    expect(body).toEqual({ id: PENDING.id, code: '654321' });
  });

  it('lets a different member approve a request with a fresh code', async () => {
    const fetchImpl = server((_url, init) =>
      init?.method === 'POST' ? json(200, { status: 'scheduled', id: AWAITING.id, effective_at: PENDING.effective_at }) : json(200, { resets: [AWAITING] }),
    );
    render(<MfaResetsPage session={SESSION} fetchImpl={fetchImpl} />);

    const table = within(await screen.findByRole('table'));
    expect(table.getByText('Needs a second person')).toBeInTheDocument();
    expect(table.getByText('After approval')).toBeInTheDocument();
    fireEvent.click(table.getByRole('button', { name: 'Approve' }));
    const dialog = within(await screen.findByRole('dialog'));
    expect(dialog.getByText(/Phone call to the number on the account/)).toBeInTheDocument();
    fireEvent.change(dialog.getByLabelText('Authenticator code'), { target: { value: '222333' } });
    fireEvent.click(dialog.getByRole('button', { name: 'Approve reset' }));

    await vi.waitFor(() => expect(posts(fetchImpl)).toHaveLength(1));
    const [url, body, headers] = posts(fetchImpl)[0] ?? ['', {}, new Headers()];
    expect(url).toBe('/admin-api/v1/customer-mfa-resets/approve');
    expect(body).toEqual({ id: AWAITING.id, code: '222333' });
    expect(headers.get('X-CSRF-Token')).toBe('csrf-token');
  });

  it('offers no Approve on the member’s own request, and explains the refusal if one is tried', async () => {
    render(<MfaResetsPage session={SESSION} fetchImpl={server(() => json(200, { resets: [{ ...AWAITING, mine: true }, { ...AWAITING, id: '1'.repeat(32), state: 'lapsed' }] }))} />);

    const table = within(await screen.findByRole('table'));
    expect(table.getByText('You asked: another member must approve.')).toBeInTheDocument();
    expect(table.getByText('Not approved in time')).toBeInTheDocument();
    expect(table.queryByRole('button', { name: 'Approve' })).toBeNull();
    expect(table.getAllByRole('button', { name: 'Cancel' })).toHaveLength(1);
  });

  it('says when the member may not do resets', async () => {
    render(<MfaResetsPage session={SESSION} fetchImpl={server(() => json(403, { code: 'permission_denied' }))} />);
    expect((await screen.findAllByText('Your roles do not include two-step resets.')).length).toBeGreaterThan(0);
  });
});
