import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { CustomerDnsPage } from './CustomerDns';
import type { StaffSession } from './adminApi';

const member = (permissions: string[]): StaffSession => ({
  id: 'b'.repeat(32),
  fullName: 'Olu Operator',
  email: 'olu@paxofi.test',
  roles: [],
  permissions,
  signIn: { password: true, passkeys: 0 },
  csrfToken: 'csrf-token',
});
const OPERATOR = member(['customer.view', 'provisioning.job.manage']);
const SUPPORT = member(['customer.view']);

const STUCK = { id: 'c'.repeat(32), name: '@', type: 'MX', state: 'needs_staff', code: 'writes_disabled', requested_at: '2026-12-24T08:31:00+00:00', superseded: false, resendable: true };
const page = (over: Record<string, unknown> = {}, domain: Record<string, unknown> = {}) => ({
  domain: {
    id: 'f'.repeat(32),
    name: 'adastores.example',
    simulated: false,
    expires_at: '2027-12-01T10:00:00+00:00',
    order_id: 'd'.repeat(32),
    order_number: 'PXO-2026-000042',
    owner_name: 'Ada Okafor',
    owner_email: 'ada@example.ng',
    nameservers: ['ns1.paxofi.cloud', 'ns2.paxofi.cloud'],
    uses_our_nameservers: 'all',
    abuse_hold: false,
    unavailable_reason: null,
    ...domain,
  },
  records: [
    { id: '1'.repeat(32), name: '@', type: 'MX', ttl: 3600, value: 'mail.adastores.example', priority: 10, flagged: false, updated_at: '2026-12-24T08:31:00+00:00' },
    { id: '2'.repeat(32), name: 'x', type: 'TXT', ttl: 300, value: '<a href="https://evil.example">https://evil.example</a>', flagged: true, updated_at: '2026-12-20T08:31:00+00:00' },
  ],
  changes: [
    STUCK,
    { ...STUCK, id: 'e'.repeat(32), superseded: true, resendable: false },
    { ...STUCK, id: '9'.repeat(32), name: 'x', type: 'TXT', state: 'succeeded', code: null, resendable: false },
  ],
  ...over,
});

function api(get: { status: number; body: unknown }, post: { status: number; body: unknown } = { status: 200, body: { status: 'queued' } }) {
  return vi.fn((_url: string, init?: RequestInit) => {
    const r = init?.method === 'POST' ? post : get;
    return Promise.resolve(new Response(JSON.stringify(r.body), { status: r.status, headers: { 'content-type': 'application/json' } }));
  });
}
const asFetch = (f: ReturnType<typeof api>) => f as unknown as typeof fetch;

describe('CustomerDnsPage (PV-359 to PV-365)', () => {
  it('shows a domain staff assigned, which has no order', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({ status: 200, body: page({}, { order_id: null, order_number: null, unavailable_reason: 'dns_elsewhere' }) });
    render(<CustomerDnsPage session={SUPPORT} fetchImpl={asFetch(fetchImpl)} onOpenOrder={vi.fn()} />);
    await user.type(screen.getByLabelText('Domain name'), 'adastores.example');
    await user.click(screen.getByRole('button', { name: 'Find' }));
    expect(await screen.findByText('None, assigned by staff')).toBeInTheDocument();
    expect(screen.getByText(/its DNS is kept elsewhere/)).toBeInTheDocument();
  });

  it('finds one domain by name and shows its customer, records and changes, with no way to edit them', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({ status: 200, body: page() });
    const openOrder = vi.fn();
    render(<CustomerDnsPage session={SUPPORT} fetchImpl={asFetch(fetchImpl)} onOpenOrder={openOrder} />);
    expect(fetchImpl).not.toHaveBeenCalled();

    await user.type(screen.getByLabelText('Domain name'), ' adastores.example ');
    await user.click(screen.getByRole('button', { name: 'Find' }));

    expect(await screen.findByText('Ada Okafor')).toBeInTheDocument();
    expect(fetchImpl.mock.calls[0]?.[0]).toBe('/admin-api/v1/customer-dns?name=adastores.example');
    const records = within(screen.getByRole('table', { name: "The customer's DNS records" }));
    expect(records.getByText('10 mail.adastores.example')).toBeInTheDocument();
    expect(records.getByText('x.adastores.example')).toBeInTheDocument();
    expect(records.getByText('Check this')).toBeInTheDocument();
    expect(records.queryByRole('button')).toBeNull();
    // PV-361, PV-T-DNS4: a value is text, never markup or a link.
    expect(records.getByText('<a href="https://evil.example">https://evil.example</a>')).toBeInTheDocument();
    expect(screen.queryByRole('link')).toBeNull();

    expect(screen.getByText('1 change has not reached our DNS servers.')).toBeInTheDocument();
    expect(screen.getByText('Replaced by a newer change')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Send again/ })).toBeNull();
    await user.click(screen.getByRole('button', { name: 'PXO-2026-000042' }));
    expect(openOrder).toHaveBeenCalledWith('d'.repeat(32));
  });

  it('sends only a stuck change again, with a fresh code, then reloads', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({ status: 200, body: page() });
    render(<CustomerDnsPage session={OPERATOR} fetchImpl={asFetch(fetchImpl)} initialName="adastores.example" />);

    const buttons = await screen.findAllByRole('button', { name: /Send again/ });
    expect(buttons).toHaveLength(1);
    await user.click(buttons[0] as HTMLElement);
    const dialog = within(await screen.findByRole('dialog'));
    await user.click(dialog.getByRole('button', { name: 'Send again' }));
    expect(fetchImpl.mock.calls.filter(([, init]) => init?.method === 'POST')).toHaveLength(0);
    await user.type(dialog.getByLabelText('Authenticator code'), '123456');
    await user.click(dialog.getByRole('button', { name: 'Send again' }));

    expect(await screen.findByText(/waiting to be sent again/)).toBeInTheDocument();
    const posts = fetchImpl.mock.calls.filter(([, init]) => init?.method === 'POST');
    expect(posts).toHaveLength(1);
    expect(posts[0]?.[0]).toBe('/admin-api/v1/customer-dns/resend');
    expect(JSON.parse(String(posts[0]?.[1]?.body))).toEqual({ change_id: STUCK.id, code: '123456' });
    expect(new Headers(posts[0]?.[1]?.headers).get('X-CSRF-Token')).toBe('csrf-token');
    await waitFor(() => expect(fetchImpl.mock.calls.filter(([, init]) => init?.method !== 'POST')).toHaveLength(2));
  });

  it('explains why a change was not sent again', async () => {
    const user = userEvent.setup();
    const fetchImpl = api({ status: 200, body: page() }, { status: 409, body: { code: 'dns_change_superseded' } });
    render(<CustomerDnsPage session={OPERATOR} fetchImpl={asFetch(fetchImpl)} initialName="adastores.example" />);
    await user.click(await screen.findByRole('button', { name: /Send again/ }));
    const dialog = within(await screen.findByRole('dialog'));
    await user.type(dialog.getByLabelText('Authenticator code'), '123456');
    await user.click(dialog.getByRole('button', { name: 'Send again' }));
    expect(await dialog.findByText(/made a newer change to the same record/)).toBeInTheDocument();
  });

  it.each([
    [404, 'That domain is not held with us. Check the spelling.'],
    [422, 'Enter a full domain name, for example example.com.'],
    [403, 'Your roles do not include customer DNS.'],
    [429, 'Too many searches. Wait a minute and try again.'],
    [500, 'The DNS could not be loaded. Try again shortly.'],
  ])('explains a %i answer', async (status, text) => {
    render(<CustomerDnsPage session={SUPPORT} fetchImpl={asFetch(api({ status, body: {} }))} initialName="nope.example" />);
    expect(await screen.findByText(text)).toBeInTheDocument();
  });

  it('says when a domain is on hold or uses other name servers', async () => {
    const body = page({ records: [], changes: [] }, { abuse_hold: true, unavailable_reason: 'dns_elsewhere', uses_our_nameservers: 'none', nameservers: ['ns1.other.example'] });
    render(<CustomerDnsPage session={OPERATOR} fetchImpl={asFetch(api({ status: 200, body }))} initialName="adastores.example" />);
    expect(await screen.findByText(/on abuse hold/)).toBeInTheDocument();
    expect(screen.getByText(/does not use our name servers, so its DNS is kept elsewhere/)).toBeInTheDocument();
    expect(screen.getByText('These records are not in use.')).toBeInTheDocument();
    expect(screen.getByText('This customer has not added any DNS records.')).toBeInTheDocument();
    expect(screen.getByText('No changes yet.')).toBeInTheDocument();
  });

  it('switches the DNS of a domain registered elsewhere off with a reason and a code (PV-411)', async () => {
    const user = userEvent.setup();
    const outside = page({}, { outside: true, expires_at: null, order_id: null, order_number: null, nameservers: null });
    const fetchImpl = api({ status: 200, body: outside }, { status: 200, body: { status: 'done' } });
    render(<CustomerDnsPage session={member(['customer.view', 'service.suspend.abuse'])} fetchImpl={asFetch(fetchImpl)} onOpenOrder={vi.fn()} />);
    await user.type(screen.getByLabelText('Domain name'), 'adastores.example');
    await user.click(screen.getByRole('button', { name: 'Find' }));
    expect(await screen.findByText('None, registered elsewhere')).toBeInTheDocument();
    expect(screen.getByText('Not known')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: 'Switch DNS off' }));
    const dialog = screen.getByRole('dialog');
    await user.type(within(dialog).getByLabelText(/^Reason/), 'Phishing report');
    await user.type(within(dialog).getByLabelText(/code/i), '123456');
    await user.click(within(dialog).getByRole('button', { name: 'Switch DNS off' }));
    expect(await screen.findByText('Its DNS is being switched off.')).toBeInTheDocument();
    const post = fetchImpl.mock.calls.find(([, init]) => init?.method === 'POST');
    expect(post?.[0]).toBe('/admin-api/v1/customer-dns/outside');
    expect(JSON.parse(String(post?.[1]?.body))).toEqual({ domain_id: 'f'.repeat(32), suspend: true, reason: 'Phishing report', code: '123456' });
  });

  it('offers that only for outside domains and only to staff who may', async () => {
    const user = userEvent.setup();
    const find = async (permissions: string[], domain: Record<string, unknown>) => {
      const { unmount } = render(<CustomerDnsPage session={member(permissions)} fetchImpl={asFetch(api({ status: 200, body: page({}, domain) }))} onOpenOrder={vi.fn()} />);
      await user.type(screen.getByLabelText('Domain name'), 'adastores.example');
      await user.click(screen.getByRole('button', { name: 'Find' }));
      await screen.findAllByText('adastores.example', { exact: false });
      const offered = screen.queryByRole('button', { name: /Switch DNS/ })?.textContent ?? null;
      unmount();
      return offered;
    };
    expect(await find(['customer.view', 'service.suspend.abuse'], {})).toBeNull();
    expect(await find(['customer.view'], { outside: true, expires_at: null })).toBeNull();
    expect(await find(['customer.view', 'service.suspend.abuse'], { outside: true, expires_at: null, abuse_hold: true, unavailable_reason: 'outside_suspended' })).toBe('Switch DNS on');
  });
});
