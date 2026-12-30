import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { OutsideDomains } from './OutsideDomains';

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}
const ID = 'f'.repeat(32);
const entry = (over: Record<string, unknown> = {}) => ({
  id: ID,
  domain: 'muse-shop.com',
  state: 'waiting',
  record: { type: 'TXT', name: '_paxoficloud.muse-shop.com', value: 'paxoficloud-dns=abc123' },
  uses_our_nameservers: null,
  removed_after: null,
  editable: false,
  ...over,
});
const list = (domains: unknown[], canAdd = true, canTransfer = true) => ({ can_add: canAdd, can_transfer: canTransfer, limit: 10, nameservers: ['ns1.paxofi.cloud', 'ns2.paxofi.cloud', 'ns3.paxofi.cloud'], domains });

/** Answers in turn; the last one stays. */
function server(...answers: [number, unknown][]) {
  const calls: [string, unknown][] = [];
  let next = 0;
  const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
    calls.push([`${init?.method ?? 'GET'} ${path}`, init?.body === undefined ? null : JSON.parse(String(init.body))]);
    const [status, body] = answers[Math.min(next++, answers.length - 1)] ?? [500, {}];
    return Promise.resolve(json(status, body));
  }) as unknown as typeof fetch;
  return { fetchImpl, calls };
}
const show = (fetchImpl: typeof fetch, over: Partial<Parameters<typeof OutsideDomains>[0]> = {}) =>
  render(<OutsideDomains csrfToken="csrf-1" fetchImpl={fetchImpl} canManage onRecords={vi.fn()} pollMs={1} {...over} />);

describe('OutsideDomains (THREAT-MODEL-PROVISIONING.md §4.51)', () => {
  it('shows nothing while it is switched off, except domains added before', async () => {
    const off = server([200, list([], false)]);
    const { container, unmount } = show(off.fetchImpl);
    await waitFor(() => expect(off.calls).toHaveLength(1));
    expect(container).toBeEmptyDOMElement();
    unmount();

    show(server([200, list([entry({ state: 'verified', uses_our_nameservers: true, editable: true })], false)]).fetchImpl);
    expect(await screen.findByText('Managed here')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Add a domain' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'DNS records for muse-shop.com' })).toBeInTheDocument();
  });

  it('adds a domain, tells who does not need this, and shows the record to add', async () => {
    const user = userEvent.setup();
    const { fetchImpl, calls } = server([200, list([])], [422, { code: 'outside_subdomain' }], [200, list([entry()])]);
    show(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'Add a domain' }));
    const dialog = screen.getByRole('dialog');
    expect(within(dialog).getByText(/Google Search Console code/)).toBeInTheDocument();
    await user.type(within(dialog).getByLabelText('Domain name'), 'www.muse-shop.com');
    await user.click(within(dialog).getByRole('button', { name: 'Add domain' }));
    expect(await within(dialog).findByText(/Enter the main domain/)).toBeInTheDocument();
    await user.click(within(dialog).getByRole('button', { name: 'Add domain' }));

    expect(await screen.findByText('_paxoficloud.muse-shop.com')).toBeInTheDocument();
    expect(screen.getByText('paxoficloud-dns=abc123')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /DNS records for/ })).not.toBeInTheDocument();
    expect(calls[1]).toEqual(['POST /api/v1/domains/outside', { domain: 'www.muse-shop.com' }]);
  });

  it('checks the record until there is an answer, then says what to do next', async () => {
    const user = userEvent.setup();
    const onRecords = vi.fn();
    const { fetchImpl, calls } = server(
      [200, list([entry({ state: 'record_missing' })])],
      [200, list([entry({ state: 'checking' })])],
      [200, list([entry({ state: 'checking' })])],
      [200, list([entry({ state: 'verified', uses_our_nameservers: false, removed_after: '2027-03-03T09:00:00+00:00', editable: true })])],
    );
    show(fetchImpl, { onRecords });
    expect(await screen.findByText('Record not found')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Check muse-shop.com now' }));

    expect(await screen.findByText('Change its name servers')).toBeInTheDocument();
    expect(calls[1]).toEqual(['POST /api/v1/domains/outside/check', { id: ID }]);
    expect(calls).toHaveLength(4);
    expect(screen.getByText(/ns1.paxofi.cloud, ns2.paxofi.cloud, ns3.paxofi.cloud/)).toBeInTheDocument();
    expect(screen.getByText(/we remove it and its records from here/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'DNS records for muse-shop.com' }));
    expect(onRecords).toHaveBeenCalledWith({ id: ID, name: 'muse-shop.com' });
  });

  it('removes a domain only after a warning', async () => {
    const user = userEvent.setup();
    const { fetchImpl, calls } = server([200, list([entry({ state: 'verified', uses_our_nameservers: true, editable: true })])], [200, list([])]);
    show(fetchImpl);
    await user.click(await screen.findByRole('button', { name: 'Remove muse-shop.com' }));
    expect(screen.getByText(/its website and email stop working/)).toBeInTheDocument();
    expect(calls).toHaveLength(1);
    await user.click(screen.getByRole('button', { name: 'Remove domain' }));
    await waitFor(() => expect(screen.queryByText('muse-shop.com')).not.toBeInTheDocument());
    expect(calls[1]).toEqual(['POST /api/v1/domains/outside/remove', { id: ID }]);
  });

  it('offers no changes for a suspended domain or to a role that may only look', async () => {
    const { unmount } = show(server([200, list([entry({ state: 'suspended' })])]).fetchImpl);
    expect(await screen.findByText('Suspended')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^(Remove|Check)/ })).not.toBeInTheDocument();
    unmount();
    show(server([200, list([entry()])]).fetchImpl, { canManage: false });
    await screen.findByText('Not confirmed yet');
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
  });

  it('offers to transfer the domain to us instead, with the name already typed', async () => {
    const user = userEvent.setup();
    show(server([200, list([])]).fetchImpl, { canOrder: true });
    await user.click(await screen.findByRole('button', { name: 'Add a domain' }));
    await user.type(screen.getByLabelText('Domain name'), 'muse-shop.com');
    await user.click(screen.getByRole('button', { name: 'Transfer now' }));
    const dialog = await screen.findByRole('dialog', { name: 'Transfer a domain to us' });
    expect(within(dialog).getByLabelText('Domain name')).toHaveValue('muse-shop.com');
    await waitFor(() => expect(screen.getAllByRole('dialog')).toHaveLength(1));
  });

  it('does not offer a transfer while transfers are closed or to a role that cannot order', async () => {
    const user = userEvent.setup();
    for (const [open, canOrder] of [[false, true], [true, false]] as const) {
      const { unmount } = show(server([200, list([], true, open)]).fetchImpl, { canOrder });
      await user.click(await screen.findByRole('button', { name: 'Add a domain' }));
      expect(screen.getByRole('dialog')).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Transfer now' })).not.toBeInTheDocument();
      unmount();
    }
  });
});
