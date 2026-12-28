import { fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { checkContact, emptyContact, parseContactPage } from '../lib/domainContacts';
import { MyDomainsScreen } from './MyDomainsScreen';

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

function server(routes: Record<string, (init?: RequestInit) => Response>) {
  return vi.fn((path: string, init?: RequestInit) => {
    const route = routes[`${init?.method ?? 'GET'} ${path}`];
    return Promise.resolve(route ? route(init) : json(404, { code: 'route_not_found' }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

const COM = 'f1000000000000000000000000000001';
const CONTACT = {
  full_name: 'Ada Obi',
  company: null,
  email: 'ada@example.ng',
  phone: '+2348012345678',
  address_line1: '12 Marina Road',
  address_line2: null,
  city: 'Lagos',
  region: 'Lagos',
  postcode: '101001',
  country: 'NG',
};
const COUNTRIES = [
  { code: 'GH', name: 'Ghana' },
  { code: 'NG', name: 'Nigeria' },
];
const domain = (over: Record<string, unknown> = {}) => ({
  id: COM,
  name: 'example.com',
  expires_at: '2027-12-01T10:00:00+00:00',
  privacy: 'private',
  change: null,
  changeable: true,
  unchangeable_reason: null,
  nameservers: { current: null, change: null, changeable: true, unchangeable_reason: null },
  contact_change: null,
  ...over,
});
const page = (over: Record<string, unknown> = {}) => ({
  contact: {
    domain_id: COM,
    name: 'example.com',
    contact: CONTACT,
    from_invoice: true,
    change: null,
    changeable: true,
    unchangeable_reason: null,
    may_change: true,
    ...over,
  },
  countries: COUNTRIES,
});
const QUEUED = { state: 'queued', code: null, requested_at: '2026-12-21T09:00:00+00:00' };

const rowOf = async () => (await screen.findByText('example.com')).closest('article') as HTMLElement;

describe('MyDomainsScreen owner contact (THREAT-MODEL-PROVISIONING.md §4.38, PV-322 to PV-330)', () => {
  it('shows the contact, warns about the transfer lock, and changes it with the password and code', async () => {
    const user = userEvent.setup();
    const posted: unknown[] = [];
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain()] }),
      [`GET /api/v1/domains/contact?domain_id=${COM}`]: () => json(200, page()),
      'POST /api/v1/domains/contact': (init) => {
        posted.push({ body: JSON.parse(String(init?.body)), csrf: (init?.headers as Record<string, string>)['X-CSRF-Token'] });
        return json(202, { contact: page({ change: QUEUED, changeable: false }).contact });
      },
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} mfaEnabled />);

    const row = await rowOf();
    await user.click(within(row).getByRole('button', { name: 'Owner contact for example.com' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('ada@example.ng')).toBeInTheDocument();
    expect(within(dialog).getByText('Nigeria')).toBeInTheDocument();
    expect(within(dialog).getByText(/details from your invoice/)).toBeInTheDocument();

    await user.click(within(dialog).getByRole('button', { name: 'Change contact' }));
    expect(within(dialog).getByText(/count as a change of owner/)).toBeInTheDocument();
    expect(within(dialog).getByText(/within 15 days/)).toBeInTheDocument();
    expect(within(dialog).getByLabelText(/^Email address/)).toHaveValue('ada@example.ng');
    await user.clear(within(dialog).getByLabelText(/^Email address/));
    await user.type(within(dialog).getByLabelText(/^Email address/), 'new@example.org');
    await user.type(within(dialog).getByLabelText(/^Password/), 'secret pass');
    await user.type(within(dialog).getByLabelText(/^Verification code/), '123456');
    expect(within(dialog).getByRole('button', { name: 'Change contact' })).toBeDisabled();
    await user.click(within(dialog).getByLabelText(/contact details are shared with the registrar/));
    await user.click(within(dialog).getByRole('button', { name: 'Change contact' }));

    expect(posted).toEqual([
      {
        body: {
          contact_consent: true,
          domain_id: COM,
          contact: {
            full_name: 'Ada Obi',
            email: 'new@example.org',
            phone: '+2348012345678',
            address_line1: '12 Marina Road',
            city: 'Lagos',
            region: 'Lagos',
            postcode: '101001',
            country: 'NG',
          },
          password: 'secret pass',
          code: '123456',
        },
        csrf: 'csrf-1',
      },
    ]);
    expect(await screen.findByText(/We are changing the owner contact for example\.com/)).toBeInTheDocument();
    expect(within(row).getByText('Owner contact change waiting…')).toBeInTheDocument();
  });

  it('shows a field the server refused, and a refusal by code', async () => {
    const user = userEvent.setup();
    let reply = json(422, { code: 'validation_failed', errors: { email: 'Enter an email address like name@example.com.' } });
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain()] }),
      [`GET /api/v1/domains/contact?domain_id=${COM}`]: () => json(200, page()),
      'POST /api/v1/domains/contact': () => reply,
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);

    await user.click(within(await rowOf()).getByRole('button', { name: 'Owner contact for example.com' }));
    const dialog = await screen.findByRole('dialog');
    await user.click(await within(dialog).findByRole('button', { name: 'Change contact' }));
    await user.clear(within(dialog).getByLabelText(/^City/));
    await user.type(within(dialog).getByLabelText(/^City/), 'Ikeja');
    await user.type(within(dialog).getByLabelText(/^Password/), 'pw');
    await user.click(within(dialog).getByLabelText(/contact details are shared with the registrar/));
    await user.click(within(dialog).getByRole('button', { name: 'Change contact' }));
    expect(await within(dialog).findByText('Enter an email address like name@example.com.')).toBeInTheDocument();

    reply = json(409, { code: 'recent_email_change' });
    await user.type(within(dialog).getByLabelText(/^Password/), 'pw');
    await user.click(within(dialog).getByRole('button', { name: 'Change contact' }));
    expect(await within(dialog).findByText(/changed in the last 48 hours/)).toBeInTheDocument();
  });

  it('only shows the change to the owner or an admin, and sends .ng and unconfirmed registrars to support', async () => {
    const user = userEvent.setup();
    let reply = page({ may_change: false });
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain()] }),
      [`GET /api/v1/domains/contact?domain_id=${COM}`]: () => json(200, reply),
    });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);

    const row = await rowOf();
    await user.click(within(row).getByRole('button', { name: 'Owner contact for example.com' }));
    let dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText(/Only the account owner or an admin/)).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Change contact' })).toBeNull();
    await user.click(within(dialog).getByRole('button', { name: 'Close' }));

    reply = page({ changeable: false, unchangeable_reason: 'contact_support' });
    await user.click(within(row).getByRole('button', { name: 'Owner contact for example.com' }));
    dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('Contact support to change this.')).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Change contact' })).toBeNull();
    await user.click(within(dialog).getByRole('button', { name: 'Close' }));

    reply = page({ changeable: false, unchangeable_reason: 'recently_linked' });
    await user.click(within(row).getByRole('button', { name: 'Owner contact for example.com' }));
    dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText(/added to your account in the last 7 days/)).toBeInTheDocument();
  });

  it('never shows registrar text or a hostile value as markup', async () => {
    const user = userEvent.setup();
    const fetchImpl = server({
      'GET /api/v1/domains?page=1': () => json(200, { domains: [domain()] }),
      [`GET /api/v1/domains/contact?domain_id=${COM}`]: () => json(200, page({ contact: { ...CONTACT, full_name: '<img src=x onerror=alert(1)>' } })),
    });
    const { container } = render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);

    await user.click(within(await rowOf()).getByRole('button', { name: 'Owner contact for example.com' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('<img src=x onerror=alert(1)>')).toBeInTheDocument();
    expect(container.ownerDocument.querySelector('img[src="x"]')).toBeNull();
  });

  it('is not offered to a member who cannot manage domains (PV-389)', async () => {
    const fetchImpl = server({ 'GET /api/v1/domains?page=1': () => json(200, { domains: [domain()] }) });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} canManage={false} />);
    expect(within(await rowOf()).queryByRole('button', { name: 'Owner contact for example.com' })).toBeNull();
  });
});

describe('domainContacts helpers', () => {
  it('checks what saves a round trip', () => {
    expect(checkContact(emptyContact())).toMatchObject({ full_name: 'Required.', email: 'Required.', postcode: 'Required.' });
    const errors = checkContact({ ...emptyContact(), ...CONTACT, company: '', address_line2: '', email: 'nope', phone: '0801' } as never);
    expect(Object.keys(errors).sort()).toEqual(['email', 'phone']);
  });

  it('parses only what it understands', () => {
    expect(parseContactPage({ contact: { name: 'x' } })).toBeNull();
    const parsed = parseContactPage({ ...page({ unchangeable_reason: 'something_new', changeable: true }) });
    expect(parsed?.changeable).toBe(false);
    expect(parsed?.unchangeableReason).toBe('contact_support');
    expect(parsed?.contact?.company).toBe('');
  });

  it('says whether the owner confirmed the registrar email, and nothing it cannot be sure of (PV-331)', async () => {
    const domains = [
      domain({ id: 'f1000000000000000000000000000001', name: 'one.com', verification: { state: 'confirmed', confirm_by: null } }),
      domain({ id: 'f1000000000000000000000000000002', name: 'two.com', verification: { state: 'waiting', confirm_by: '2027-01-05T10:00:00+00:00' } }),
      domain({ id: 'f1000000000000000000000000000003', name: 'three.com', verification: { state: 'not_confirmed', confirm_by: '2026-12-10T10:00:00+00:00' } }),
      domain({ id: 'f1000000000000000000000000000004', name: 'four.com', verification: { state: 'suspended' } }),
      domain({ id: 'f1000000000000000000000000000005', name: 'five.com', verification: { state: 'waiting' } }),
    ];
    const fetchImpl = server({ 'GET /api/v1/domains?page=1': () => json(200, { domains }) });
    render(<MyDomainsScreen csrfToken="csrf-1" fetchImpl={fetchImpl} onFindDomains={() => {}} />);
    const row = async (name: string) => (await screen.findByText(name)).closest('article') as HTMLElement;

    // Five domains are short lines: what needs the customer shows at once, the rest once opened.
    fireEvent.click(await screen.findByRole('button', { name: 'Manage one.com' }));
    expect(await row('one.com')).toHaveTextContent('Owner email confirmed');
    expect(await row('two.com')).toHaveTextContent('Confirm owner email');
    expect(await row('two.com')).toHaveTextContent(/Click it by .*5.*Jan.*2027/);
    expect(await row('three.com')).toHaveTextContent('Owner email not confirmed');
    expect(await row('three.com')).toHaveTextContent('Contact support');
    for (const name of ['four.com', 'five.com']) {
      expect(await row(name)).not.toHaveTextContent(/owner email/i);
    }
  });
});
