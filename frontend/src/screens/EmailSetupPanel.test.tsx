import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { parseEmailPlan } from '../lib/emailSetup';
import { DnsDialog } from './DnsDialog';

const ID = 'f1000000000000000000000000000001';
const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
const zone = (records: unknown[], editable = true) => ({
  zone: { domain_id: ID, domain: 'example.com', records, pending: false, problem: null, editable, unavailable_reason: editable ? null : 'dns_elsewhere', max_records: 500 },
});
const MX = { name: '@', type: 'MX', ttl: 3600, value: 'smtp.google.com', priority: 1 };
const OLD = { name: '@', type: 'MX', ttl: 3600, value: 'mail.old.example', priority: 10 };
const spf = (value: string) => ({ name: '@', type: 'TXT', ttl: 3600, value });
const plan = (over: Record<string, unknown> = {}) => ({ email: { added: [MX], removed: [], changed: null, up_to_date: false, plan: 'a'.repeat(64), ...over } });

function setup(replies: { preview?: (() => Response)[]; apply?: (() => Response)[] }, props: { canManage?: boolean; editable?: boolean } = {}) {
  const sent: { path: string; body: unknown; csrf: string | undefined }[] = [];
  const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
    if (init?.method !== 'POST') return Promise.resolve(json(200, zone([{ id: 'r1', ...OLD }], props.editable)));
    sent.push({ path, body: JSON.parse(String(init.body)), csrf: (init.headers as Record<string, string>)['X-CSRF-Token'] });
    const reply = (path.endsWith('/preview') ? replies.preview : replies.apply)?.shift();
    return Promise.resolve(reply ? reply() : json(500, {}));
  }) as unknown as typeof fetch;
  render(<DnsDialog domain={{ id: ID, name: 'example.com' }} csrfToken="csrf-1" canManage={props.canManage ?? true} fetchImpl={fetchImpl} onClose={() => undefined} />);
  return { user: userEvent.setup(), sent };
}

describe('Email set-up in the DNS window (PV-366 to PV-373)', () => {
  it('shows every change, needs a tick to remove records, then applies the plan shown', async () => {
    const shown = plan({ removed: [OLD], changed: { before: spf('v=spf1 a -all'), after: spf('v=spf1 a include:_spf.google.com -all') } });
    const { user, sent } = setup({ preview: [() => json(200, shown)], apply: [() => json(202, zone([{ id: 'r2', ...MX }]))] });
    await user.click(await screen.findByRole('button', { name: 'Set up email' }));
    expect(screen.queryByRole('button', { name: 'Add record' })).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'See the changes' }));

    expect(within(await screen.findByRole('list', { name: 'Will be added' })).getByText('1 smtp.google.com')).toBeInTheDocument();
    expect(within(screen.getByRole('list', { name: 'Will be removed' })).getByText('10 mail.old.example')).toBeInTheDocument();
    expect(within(screen.getByRole('list', { name: 'SPF record after' })).getByText('v=spf1 a include:_spf.google.com -all')).toBeInTheDocument();
    const apply = screen.getByRole('button', { name: 'Apply changes' });
    expect(apply).toBeDisabled();
    await user.click(screen.getByRole('checkbox', { name: /Remove these records/ }));
    await user.click(apply);

    expect(await screen.findByText(/Google Workspace is set up on example.com/)).toBeInTheDocument();
    expect(screen.getByText('1 smtp.google.com')).toBeInTheDocument();
    expect(sent).toEqual([
      { path: '/api/v1/domains/dns/email/preview', body: { domain_id: ID, provider: 'google' }, csrf: 'csrf-1' },
      { path: '/api/v1/domains/dns/email', body: { domain_id: ID, provider: 'google', plan: 'a'.repeat(64), replace: true }, csrf: 'csrf-1' },
    ]);
  });

  it('shows the new plan, with the tick cleared, when the records changed in between', async () => {
    const { user, sent } = setup({
      preview: [() => json(200, plan({ removed: [OLD] })), () => json(200, plan({ removed: [OLD, { ...OLD, value: 'mail.new.example' }], plan: 'b'.repeat(64) }))],
      apply: [() => json(409, { code: 'dns_email_plan_changed' })],
    });
    await user.click(await screen.findByRole('button', { name: 'Set up email' }));
    await user.click(screen.getByRole('button', { name: 'See the changes' }));
    await user.click(await screen.findByRole('checkbox', { name: /Remove these records/ }));
    await user.click(screen.getByRole('button', { name: 'Apply changes' }));

    expect(await screen.findByText(/records changed while you were looking/)).toBeInTheDocument();
    expect(screen.getByText('10 mail.new.example')).toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: /Remove these records/ })).not.toBeChecked();
    expect(screen.getByRole('button', { name: 'Apply changes' })).toBeDisabled();
    expect(sent).toHaveLength(3);
  });

  it('asks for what only the provider can give and marks a wrong value', async () => {
    const { user, sent } = setup({ preview: [() => json(422, { code: 'validation_failed', errors: { mail_host: 'invalid' } }), () => json(409, { code: 'dns_spf_multiple' })] });
    await user.click(await screen.findByRole('button', { name: 'Set up email' }));
    await user.selectOptions(screen.getByLabelText('Email service'), 'microsoft');
    await user.type(screen.getByLabelText(/Mail server \(MX\)/), ' mail.evil.example ');
    await user.click(screen.getByRole('button', { name: 'See the changes' }));
    expect(await screen.findByText(/does not look like a value from Microsoft 365/)).toBeInTheDocument();
    expect(sent[0]?.body).toEqual({ domain_id: ID, provider: 'microsoft', mail_host: 'mail.evil.example' });

    await user.selectOptions(screen.getByLabelText('Email service'), 'zoho');
    await user.selectOptions(screen.getByLabelText('Where is your Zoho account?'), 'eu');
    await user.type(screen.getByLabelText(/SPF record/), 'v=spf1 include:zohomail.eu ~all');
    await user.click(screen.getByRole('button', { name: 'See the changes' }));
    expect(await screen.findByText(/more than one SPF record/)).toBeInTheDocument();
    expect(sent[1]?.body).toEqual({ domain_id: ID, provider: 'zoho', region: 'eu', spf: 'v=spf1 include:zohomail.eu ~all' });
  });

  it('says so when nothing needs changing', async () => {
    const { user } = setup({ preview: [() => json(200, plan({ added: [], up_to_date: true }))] });
    await user.click(await screen.findByRole('button', { name: 'Set up email' }));
    await user.click(screen.getByRole('button', { name: 'See the changes' }));
    expect(await screen.findByText(/already set up on this domain/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Apply changes' })).not.toBeInTheDocument();
  });

  it.each([{ canManage: false }, { editable: false }])('is not offered when records cannot be changed (%o)', async (props) => {
    setup({}, props);
    await screen.findByText('10 mail.old.example');
    expect(screen.queryByRole('button', { name: 'Set up email' })).not.toBeInTheDocument();
  });

  it('never shows a plan it cannot read in full', () => {
    expect(parseEmailPlan(plan())).not.toBeNull();
    expect(parseEmailPlan(plan({ removed: [{ name: '@', type: 'NEW', ttl: 1, value: 'x' }] }))).toBeNull();
    expect(parseEmailPlan(plan({ changed: { before: spf('x') } }))).toBeNull();
    expect(parseEmailPlan(null)).toBeNull();
  });
});
