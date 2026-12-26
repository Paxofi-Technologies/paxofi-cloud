import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { size, used } from '../lib/hostingSite';
import { MyHostingScreen } from './MyHostingScreen';

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
const ID = 'd'.repeat(32);
const usage = { disk_mb: 1536, disk_limit_mb: 10_240, bandwidth_mb: 700, bandwidth_limit_mb: null, mailboxes: 3, databases: 1, websites: 2, read_at: '2026-12-26T09:00:00+00:00', old: false };
const site = { address: '203.0.113.10', dns: 'elsewhere', checked_at: '2026-12-26T09:00:00+00:00', certificate: null, certificate_issuer: null, certificate_expires_at: null };
const service = (over: Record<string, unknown> = {}) => ({ id: 's'.repeat(32), domain: 'shop-test.com', plan: 'Starter', cycle: 'annual', state: 'active', paid_until: '2027-12-26T12:00:00+00:00', simulated: false, usage, site, dns_domain_id: null, ...over });
const a = (name: string, value: string) => ({ name, type: 'A', ttl: 3600, value });
const plan = (over: Record<string, unknown> = {}) => ({ hosting: { added: [a('@', '203.0.113.10')], removed: [], changed: null, up_to_date: false, plan: 'a'.repeat(64), mail: true, mail_elsewhere: false, ...over } });

function setup(s: unknown, answers: Response[] = [], canPoint = true) {
  const calls: { path: string; body: unknown }[] = [];
  const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
    if (path === '/api/v1/hosting/services') return Promise.resolve(json(200, { services: [s] }));
    calls.push({ path, body: JSON.parse(String(init?.body)) });
    return Promise.resolve(answers.shift() ?? json(500, {}));
  }) as unknown as typeof fetch;
  render(<MyHostingScreen csrfToken="csrf-1" fetchImpl={fetchImpl} canManage canPoint={canPoint} />);
  return calls;
}

describe('What an active hosting uses and where its domain points (THREAT-MODEL-HOSTING.md HO-19 to HO-21, HO-38)', () => {
  it('writes sizes in words people use', () => {
    expect([size(0), size(1023), size(1536), size(2_097_152), used(1536, 10_240), used(700, null)]).toEqual(['0 MB', '1,023 MB', '1.5 GB', '2 TB', '1.5 GB of 10 GB', '700 MB, no limit']);
  });

  it('shows usage, and the records to set when the DNS is somewhere else', async () => {
    setup(service());
    expect(await screen.findByText('1.5 GB of 10 GB')).toBeInTheDocument();
    expect(screen.getByText('700 MB, no limit')).toBeInTheDocument();
    expect(screen.getByText(/^Last read 26 Dec 2026, 10:00/)).toBeInTheDocument();
    expect(screen.getByText('Points somewhere else')).toBeInTheDocument();
    const rows = within(screen.getByRole('list', { name: 'Records to set for shop-test.com' })).getAllByRole('listitem');
    expect(rows.map((r) => r.textContent)).toEqual(['A shop-test.com203.0.113.10', 'A www.shop-test.com203.0.113.10']);
    expect(screen.queryByRole('button', { name: /Point/ })).toBeNull();
  });

  it('says when numbers are old, and when a domain is ready', async () => {
    setup(service({ usage: { ...usage, old: true }, site: { ...site, dns: 'here', certificate: 'valid', certificate_expires_at: '2027-03-01T00:00:00+00:00' } }));
    expect(await screen.findByText(/may be out of date/)).toBeInTheDocument();
    expect(screen.getByText('Points here')).toBeInTheDocument();
    expect(screen.getByText(/Valid until 1 March 2027/)).toBeInTheDocument();
    expect(screen.queryByRole('list')).toBeNull();
  });

  it.each([
    ['not_valid', 'Being set up'],
    ['unreachable', 'Could not be checked'],
  ])('explains a certificate that is %s', async (certificate, label) => {
    setup(service({ site: { ...site, dns: 'here', certificate } }));
    expect(await screen.findByText(label)).toBeInTheDocument();
  });

  it('waits for the first reading, and shows nothing for hosting that is not active', async () => {
    setup(service({ usage: null, site: null }));
    expect(await screen.findByText(/appear here within a few minutes/)).toBeInTheDocument();
  });

  it('points a domain that uses our DNS after showing the changes', async () => {
    const calls = setup(service({ dns_domain_id: ID }), [json(200, plan()), json(202, { zone: {} })]);
    await userEvent.click(await screen.findByRole('button', { name: 'Point shop-test.com here' }));
    expect(await screen.findByRole('list', { name: 'Will be added' })).toHaveTextContent('203.0.113.10');
    await userEvent.click(screen.getByRole('button', { name: 'Apply changes' }));
    expect(await screen.findByText(/The records are saved/)).toBeInTheDocument();
    expect(calls).toEqual([
      { path: '/api/v1/domains/dns/hosting/preview', body: { domain_id: ID } },
      { path: '/api/v1/domains/dns/hosting', body: { domain_id: ID, mail: true, plan: 'a'.repeat(64), replace: false } },
    ]);
  });

  it('needs a tick before records are removed, and warns before email moves', async () => {
    const removed = [a('@', '192.0.2.1')];
    const mx = { name: '@', type: 'MX', ttl: 3600, value: 'smtp.google.com', priority: 1 };
    const calls = setup(service({ dns_domain_id: ID }), [
      json(200, plan({ removed, mail: false, mail_elsewhere: true })),
      json(200, plan({ removed: [...removed, mx], mail_elsewhere: true, plan: 'b'.repeat(64) })),
      json(409, { code: 'dns_email_plan_changed' }),
      json(200, plan({ removed, mail_elsewhere: true, plan: 'c'.repeat(64) })),
    ]);
    await userEvent.click(await screen.findByRole('button', { name: 'Point shop-test.com here' }));
    expect(await screen.findByText(/stays there. Only the website moves/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Apply changes' })).toBeDisabled();
    await userEvent.click(screen.getByRole('checkbox', { name: /Use the mailboxes/ }));
    expect(await screen.findByText(/New email will stop arriving/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('checkbox', { name: /I understand/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Apply changes' }));
    expect(await screen.findByText(/changed while you were looking/)).toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: /I understand/ })).not.toBeChecked();
    expect(calls.map((c) => c.body)).toEqual([
      { domain_id: ID },
      { domain_id: ID, mail: true },
      { domain_id: ID, mail: true, plan: 'b'.repeat(64), replace: true },
      { domain_id: ID, mail: true },
    ]);
  });

  it('says why the changes could not be loaded', async () => {
    setup(service({ dns_domain_id: ID }), [json(409, { code: 'hosting_not_ready' })]);
    await userEvent.click(await screen.findByRole('button', { name: 'Point shop-test.com here' }));
    expect(await screen.findByText(/not ready yet/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(screen.getByRole('button', { name: 'Point shop-test.com here' })).toBeInTheDocument();
  });

  it('shows the records instead of the button to roles that may not change DNS', async () => {
    setup(service({ dns_domain_id: ID }), [], false);
    expect(await screen.findByRole('list', { name: 'Records to set for shop-test.com' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Point/ })).toBeNull();
  });

  const mail = { spf: 'v=spf1 ip4:203.0.113.10 ~all', dkim: 'v=DKIM1; k=rsa; p=abc' };

  it('counts websites, and says nothing before they are counted', async () => {
    setup(service());
    expect((await screen.findByText('Websites')).nextSibling).toHaveTextContent('2');
  });

  it('gives the email records to copy when the DNS is somewhere else', async () => {
    setup(service({ site: { ...site, dns: 'here', mail } }));
    const rows = within(await screen.findByRole('list', { name: 'Email records for shop-test.com', hidden: true })).getAllByRole('listitem', { hidden: true });
    expect(rows.map((r) => r.textContent)).toEqual(['MX shop-test.comshop-test.com (priority 0)', `TXT shop-test.com${mail.spf}`, `TXT default._domainkey.shop-test.com${mail.dkim}`]);
    expect(screen.getByText(/add ip4:203.0.113.10 to it/)).toBeInTheDocument();
  });

  it('shows no signing key the server has not made', async () => {
    setup(service({ site: { ...site, mail: { ...mail, dkim: null } } }));
    expect(within(await screen.findByRole('list', { name: 'Email records for shop-test.com', hidden: true })).getAllByRole('listitem', { hidden: true })).toHaveLength(2);
  });

  it('checks the records of a domain that already points here, and shows the sender rule before and after', async () => {
    const txt = (value: string) => ({ name: '@', type: 'TXT', ttl: 3600, value });
    const changed = { before: txt('v=spf1 include:zoho.com ~all'), after: txt('v=spf1 include:zoho.com ip4:203.0.113.10 ~all') };
    const removed = [{ name: 'default._domainkey', type: 'TXT', ttl: 3600, value: 'v=DKIM1; p=old' }];
    setup(service({ dns_domain_id: ID, site: { ...site, dns: 'here', mail } }), [json(200, plan({ added: [], removed, changed }))]);
    expect(screen.queryByText(/Email records for/)).toBeNull();
    await userEvent.click(await screen.findByRole('button', { name: 'Check the records of shop-test.com' }));
    expect(await screen.findByRole('list', { name: 'SPF record now' })).toHaveTextContent('v=spf1 include:zoho.com ~all');
    expect(screen.getByRole('list', { name: 'SPF record after' })).toHaveTextContent('ip4:203.0.113.10');
    expect(screen.getByText(/no other service still needs it/)).toBeInTheDocument();
    expect(screen.queryByText(/Visitors will see/)).toBeNull();
  });
});
