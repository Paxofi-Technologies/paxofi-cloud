import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { expectLabelledCells } from '../test/stackedTable';
import { ExistingDomainsPage } from './ExistingDomains';
import type { StaffSession } from './adminApi';

const own = (over: Record<string, unknown> = {}) => ({ on: 0, off: 0, unknown: 0, by_hand: false, checked_at: null, check_due: false, ...over });
const registrar = (name: string, renewals: unknown) => ({ registrar: name, supported: true, waiting: false, completed_at: null, last_code: null, found: 0, unreadable: 0, renewals });
const renewing = (id: string, name: string, over: Record<string, unknown> = {}) => ({ id: id.repeat(32), registrar: 'domainnameapi', name, expires_at: '2027-05-01T00:00:00+00:00', with_customer: false, turning_off: false, code: null, ...over });
const overview = (over: Record<string, unknown> = {}) => ({
  simulated: false,
  can_manage: true,
  can_link: true,
  proposals: [],
  checks: [],
  registrars: [
    registrar('domainnameapi', own({ on: 3, off: 30, unknown: 2 })),
    registrar('spaceship', own({ off: 4 })),
    registrar('namecheap', own({ by_hand: true, check_due: true })),
    registrar('go54', own({ by_hand: true, checked_at: '2026-12-20T10:00:00+00:00' })),
  ],
  renewing: [renewing('a', 'nobody.com'), renewing('b', 'asked.com', { turning_off: true }), renewing('c', 'ada.com', { with_customer: true, turning_off: true, code: 'still_on' })],
  unpaid: [{ id: 'd'.repeat(32), registrar: 'namecheap', name: 'jumped.com', expires_before: '2027-01-02T00:00:00+00:00', expires_at: '2028-01-02T00:00:00+00:00', with_customer: true }],
  counts: { waiting: 1, hidden: 0, gone: 0, with_email: 0, already_here: 0, assigned: 0 },
  domains: [{ id: 'a'.repeat(32), registrar: 'domainnameapi', name: 'nobody.com', active: true, expires_at: null, owner_hint: null, owner_read: true, renews_itself: true }],
  limit: 200,
  ...over,
});

function show(body: unknown, status = 200) {
  const fetchImpl = vi.fn((_path: string, init?: RequestInit) =>
    Promise.resolve(new Response(JSON.stringify(init?.method === 'POST' ? { status: 'saved', code: 'step_up_failed' } : body), { status: init?.method === 'POST' ? status : 200, headers: { 'content-type': 'application/json' } })),
  );
  render(<ExistingDomainsPage session={{ csrfToken: 'csrf' } as StaffSession} fetchImpl={fetchImpl as unknown as typeof fetch} />);
  return () => fetchImpl.mock.calls.filter(([, init]) => init?.method === 'POST').map(([path, init]) => [path, JSON.parse(String(init?.body))]);
}

describe('Automatic renewal at the registrars (THREAT-MODEL-EXISTING-DOMAINS.md ED-24 to ED-28)', () => {
  it('shows each registrar, what renews by itself and what nobody paid for', async () => {
    show(overview());
    const registrars = await screen.findByRole('table', { name: 'Automatic renewal by registrar' });
    const list = screen.getByRole('table', { name: 'Renews at the registrar' });
    const unpaid = screen.getByRole('table', { name: 'Renewed without payment' });
    [registrars, list, unpaid].forEach(expectLabelledCells);
    expect(registrars).toHaveTextContent('3 on');
    expect(registrars).toHaveTextContent('Not known for 2.');
    expect(registrars).toHaveTextContent('All off');
    expect(registrars).toHaveTextContent('Check it now');
    expect(registrars).toHaveTextContent('Last checked 20 Dec 2026.');
    expect(list).toHaveTextContent('Waits for you');
    expect(list).toHaveTextContent('Being turned off');
    expect(list).toHaveTextContent('Did not work, we try again');
    expect(within(list).getAllByRole('button').map((b) => b.getAttribute('aria-label'))).toEqual(['Turn off nobody.com at the registrar']);
    expect(unpaid).toHaveTextContent('2 Jan 2028');
    expect(screen.getByRole('table', { name: 'Domains' })).toHaveTextContent('Renews at the registrar');
  });

  it('turns one off with a fresh code', async () => {
    const posts = show(overview());
    await userEvent.click(await screen.findByRole('button', { name: 'Turn off nobody.com at the registrar' }));
    const dialog = screen.getByRole('dialog');
    expect(dialog).toHaveTextContent('nobody will be reminded before it expires');
    await userEvent.type(within(dialog).getByRole('textbox'), '123456');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Turn off' }));
    expect(await screen.findByText('Automatic renewal for nobody.com is being turned off at DomainNameAPI.')).toBeInTheDocument();
    expect(posts()).toEqual([['/admin-api/v1/existing-domains/renewal-off', { id: 'a'.repeat(32), code: '123456' }]]);
  });

  it('keeps the dialog open when the code is wrong', async () => {
    show(overview(), 403);
    await userEvent.click(await screen.findByRole('button', { name: 'Turn off nobody.com at the registrar' }));
    const dialog = screen.getByRole('dialog');
    await userEvent.type(within(dialog).getByRole('textbox'), '123456');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Turn off' }));
    expect(await within(dialog).findByRole('alert')).toBeInTheDocument();
  });

  it('records a check by hand and a settled renewal', async () => {
    const posts = show(overview());
    await userEvent.click(await screen.findByRole('button', { name: 'I checked Namecheap, it is off' }));
    expect(await screen.findByText('Recorded for Namecheap. We ask again in 90 days.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'jumped.com is settled' }));
    expect(await screen.findByText('jumped.com is off this list.')).toBeInTheDocument();
    await waitFor(() =>
      expect(posts()).toEqual([
        ['/admin-api/v1/existing-domains/renewal-checked', { registrar: 'namecheap' }],
        ['/admin-api/v1/existing-domains/renewal-closed', { id: 'd'.repeat(32) }],
      ]),
    );
  });

  it('offers nothing to staff who may only look, and hides empty lists', async () => {
    show(overview({ can_manage: false, can_link: false, unpaid: [] }));
    const list = await screen.findByRole('table', { name: 'Renews at the registrar' });
    expect(within(list).queryByRole('button')).toBeNull();
    expect(screen.queryByRole('button', { name: /I checked/ })).toBeNull();
    expect(screen.queryByRole('table', { name: 'Renewed without payment' })).toBeNull();
  });
});
