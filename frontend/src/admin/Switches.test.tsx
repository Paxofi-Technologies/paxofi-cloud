import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { SwitchesPage, switchRefusal } from './Switches';
import type { StaffSession } from './adminApi';

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'content-type': 'application/json' },
  });
}

const ME = 'a'.repeat(32);
const OTHER = 'b'.repeat(32);

const ADMIN: StaffSession = {
  id: ME,
  fullName: 'Ada Admin',
  email: 'ada@paxofi.test',
  roles: ['security_admin'],
  permissions: ['operations.switches.view', 'operations.switches.manage'],
  signIn: { password: true, passkeys: 1 },
  csrfToken: 'csrf-token',
};

const SUPPORT: StaffSession = {
  ...ADMIN,
  id: 'c'.repeat(32),
  roles: ['support'],
  permissions: ['operations.switches.view'],
};

const base = { changed_at: null, changed_by: null, request: null };

const WRITES = {
  switch: 'registrar_writes',
  scope: '',
  label: 'Registrar writes',
  help: 'Every call that changes something at a registrar.',
  per_registrar: false,
  on: false,
  ...base,
};
const RENEW_NC = {
  switch: 'renewals',
  scope: 'namecheap',
  label: 'Renewals',
  help: 'Customers can renew domains at this registrar.',
  per_registrar: true,
  on: true,
  changed_at: '2026-12-20T09:00:00+00:00',
  changed_by: 'migration',
  request: null,
};
const RENEW_DNA = {
  ...RENEW_NC,
  scope: 'domainnameapi',
  on: false,
  changed_at: null,
  changed_by: null,
  request: {
    id: 'd'.repeat(32),
    requested_by: OTHER,
    requested_at: '2026-12-20T09:00:00+00:00',
    expires_at: '2026-12-21T09:00:00+00:00',
    reason: 'OTE passed',
  },
};

const BOARD = {
  switches: [WRITES, RENEW_NC, RENEW_DNA],
  history: [
    {
      id: 'd'.repeat(32),
      switch: 'renewals',
      scope: 'domainnameapi',
      action: 'turn_on',
      reason: 'OTE passed',
      requested_by: OTHER,
      requested_at: '2026-12-20T09:00:00+00:00',
      state: 'open',
      decided_by: null,
      decided_at: null,
    },
  ],
};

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

describe('SwitchesPage (THREAT-MODEL-OPERATING-SWITCHES)', () => {
  it('shows every switch from the server with its state, request and history', async () => {
    render(<SwitchesPage session={ADMIN} fetchImpl={server(() => json(200, BOARD))} />);

    await screen.findByRole('heading', { name: 'Registrar writes' });
    expect(screen.getByText(/launch setting that is changed only by a deploy/)).toBeInTheDocument();
    const renewals = within(screen.getByRole('table', { name: 'Renewals' }));
    expect(renewals.getByText('Namecheap')).toBeInTheDocument();
    expect(renewals.getByText('On')).toBeInTheDocument();
    expect(renewals.getByText(/Carried over at set-up/)).toBeInTheDocument();
    expect(renewals.getByText('Waiting for approval')).toBeInTheDocument();
    expect(renewals.getByText(/Another staff member asked: “OTE passed”/)).toBeInTheDocument();
    expect(renewals.getByRole('button', { name: 'Turn off' })).toBeInTheDocument();
    expect(renewals.getByRole('button', { name: 'Approve' })).toBeInTheDocument();
    expect(within(screen.getByRole('table', { name: 'Registrar writes' })).getByRole('button', { name: 'Ask to turn on' })).toBeInTheDocument();
    expect(within(screen.getByRole('table', { name: /Recent switch changes/ })).getByText('OTE passed')).toBeInTheDocument();
  });

  it('lets staff who can only view see the switches without any buttons', async () => {
    render(<SwitchesPage session={SUPPORT} fetchImpl={server(() => json(200, BOARD))} />);

    await screen.findByText(/You can see the switches but not change them/);
    expect(screen.queryByRole('button', { name: 'Turn off' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Approve' })).not.toBeInTheDocument();
  });

  it('offers to withdraw, not approve, your own request', async () => {
    const mine = {
      ...RENEW_DNA,
      request: { ...RENEW_DNA.request, requested_by: ME },
    };
    render(<SwitchesPage session={ADMIN} fetchImpl={server(() => json(200, { ...BOARD, switches: [mine] }))} />);

    await screen.findByText(/You asked: “OTE passed”/);
    expect(screen.queryByRole('button', { name: 'Approve' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Withdraw request' })).toBeInTheDocument();
  });

  it('asks to turn a switch on with a reason and a code', async () => {
    const fetchImpl = server((_url, init) =>
      init?.method === 'POST'
        ? json(200, {
            status: 'requested',
            id: 'e'.repeat(32),
            expires_at: '2026-12-21T09:00:00+00:00',
          })
        : json(200, BOARD),
    );
    render(<SwitchesPage session={ADMIN} fetchImpl={fetchImpl} />);

    fireEvent.click(await screen.findByRole('button', { name: 'Ask to turn on' }));
    const dialog = within(screen.getByRole('dialog'));
    fireEvent.click(dialog.getByRole('button', { name: 'Ask to turn on' }));
    expect(await dialog.findByText('Write why, so the other staff can see it.')).toBeInTheDocument();
    expect(posts(fetchImpl)).toHaveLength(0);

    fireEvent.change(dialog.getByLabelText(/Reason/), {
      target: { value: 'Launch week' },
    });
    fireEvent.change(dialog.getByLabelText(/code/i), {
      target: { value: '123456' },
    });
    fireEvent.click(dialog.getByRole('button', { name: 'Ask to turn on' }));

    expect(await screen.findByText(/A different staff member must approve it within 24 hours/)).toBeInTheDocument();
    const [[url, body, headers]] = posts(fetchImpl) as [[string, Record<string, unknown>, Headers]];
    expect(url).toBe('/admin-api/v1/operating-switches/request-on');
    expect(body).toEqual({
      switch: 'registrar_writes',
      scope: '',
      reason: 'Launch week',
      code: '123456',
    });
    expect(headers.get('X-CSRF-Token')).toBe('csrf-token');
  });

  it('approves another person’s request with a code only', async () => {
    const fetchImpl = server((_url, init) => (init?.method === 'POST' ? json(200, { status: 'on' }) : json(200, BOARD)));
    render(<SwitchesPage session={ADMIN} fetchImpl={fetchImpl} />);

    fireEvent.click(await screen.findByRole('button', { name: 'Approve' }));
    const dialog = within(screen.getByRole('dialog'));
    expect(dialog.getByText(/Reason given: “OTE passed”/)).toBeInTheDocument();
    fireEvent.change(dialog.getByLabelText(/code/i), {
      target: { value: '123456' },
    });
    fireEvent.click(dialog.getByRole('button', { name: 'Approve and turn on' }));

    expect(await screen.findByText('Renewals at DomainNameAPI is on.')).toBeInTheDocument();
    expect(posts(fetchImpl)[0]?.[0]).toBe('/admin-api/v1/operating-switches/approve');
    expect(posts(fetchImpl)[0]?.[1]).toEqual({
      id: 'd'.repeat(32),
      code: '123456',
    });
  });

  it('turns a switch off and explains a refusal', async () => {
    const fetchImpl = server((_url, init) => (init?.method === 'POST' ? json(403, { code: 'step_up_required' }) : json(200, BOARD)));
    render(<SwitchesPage session={ADMIN} fetchImpl={fetchImpl} />);

    fireEvent.click(await screen.findByRole('button', { name: 'Turn off' }));
    const dialog = within(screen.getByRole('dialog'));
    fireEvent.change(dialog.getByLabelText(/Reason/), {
      target: { value: 'Balance spike' },
    });
    fireEvent.change(dialog.getByLabelText(/code/i), {
      target: { value: '123456' },
    });
    fireEvent.click(dialog.getByRole('button', { name: 'Turn off now' }));

    expect(await dialog.findByRole('alert')).toBeInTheDocument();
    expect(posts(fetchImpl)[0]?.[0]).toBe('/admin-api/v1/operating-switches/turn-off');
    expect(posts(fetchImpl)[0]?.[1]).toEqual({
      switch: 'renewals',
      scope: 'namecheap',
      reason: 'Balance spike',
      code: '123456',
    });
  });

  it('says so when the page is not allowed or cannot load', async () => {
    const { unmount } = render(<SwitchesPage session={ADMIN} fetchImpl={server(() => json(403, { code: 'permission_denied' }))} />);
    expect(await screen.findByText('Your roles do not include the switches page.')).toBeInTheDocument();
    unmount();
    render(<SwitchesPage session={ADMIN} fetchImpl={server(() => json(500, {}))} />);
    expect(await screen.findByText('The switches could not be loaded. Try again shortly.')).toBeInTheDocument();
  });

  it('has plain words for every refusal', () => {
    for (const code of [
      'second_person_required',
      'not_requester',
      'already_on',
      'already_off',
      'request_pending',
      'request_expired',
      'request_not_found',
      'switch_unavailable',
      'permission_denied',
    ]) {
      expect(switchRefusal({ kind: 'rejected', code })).not.toBe('Something went wrong. Please try again.');
    }
    expect(switchRefusal({ kind: 'throttled', retryAfterSeconds: 900 })).toMatch(/Too many attempts/);
    expect(switchRefusal({ kind: 'invalid', errors: {} })).toMatch(/reason/);
    expect(switchRefusal({ kind: 'unavailable' })).toMatch(/could not reach/);
  });
});
