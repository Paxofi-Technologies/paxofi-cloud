import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { App, searchedName, searchPath } from '../App';
import identityConfig from '../../../config/identity.php?raw';
import securityTxt from '../../public/.well-known/security.txt?raw';
import { REGISTRARS } from '../lib/registrars';
import { COOKIES, COOKIE_NOTICE_KEY, LEGAL_PAGES, LEGAL_TEXT_APPROVED, LEGAL_VERSION } from './legalInfo';

/** THREAT-MODEL-PUBLIC-WEBSITE.md PW-1 to PW-11; PW-T1 to PW-T9. */

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

function calls(fetchImpl: ReturnType<typeof vi.fn>): string[] {
  return (fetchImpl.mock.calls as [string][]).map(([path]) => path);
}

afterEach(() => window.localStorage.clear());

describe('web hosting in the legal texts (hosting HO-58)', () => {
  it('names the days on which unpaid hosting is suspended and ends, and the refund window', () => {
    const { container, unmount } = render(<App path="/legal/terms" navigate={vi.fn()} />);
    const terms = container.textContent ?? '';
    for (const text of ['3 days after the due date', '30 days after the due date', 'at least 14 more days', 'suspended on the due date']) expect(terms.replace(/\s+/g, ' ')).toContain(text);
    unmount();
    render(<App path="/legal/refunds" navigate={vi.fn()} />);
    expect(screen.getByText(/cancel within 7 days of your first purchase of a hosting plan/)).toBeInTheDocument();
  });
});

describe('public pages need no session (PW-4)', () => {
  it.each(LEGAL_PAGES.map((p) => [p.path, p.title] as const))('%s renders without any API call, with its version and no draft notice once approved', (path, title) => {
    const fetchImpl = vi.fn();
    render(<App path={path} fetchImpl={fetchImpl as unknown as typeof fetch} navigate={vi.fn()} />);

    expect(screen.getByRole('heading', { level: 1, name: title })).toBeInTheDocument();
    expect(screen.getByText(`Version ${LEGAL_VERSION}`)).toBeInTheDocument();
    // PW-8: version 2026-12-30 is approved (CEO, 30 Dec 2026), so no page says it is a draft.
    expect(LEGAL_TEXT_APPROVED).toBe(true);
    expect(screen.queryByText(/Draft: under legal review/)).toBeNull();
    expect(fetchImpl).not.toHaveBeenCalled();
    // Every page links to every legal page and the security contact.
    const legalNav = screen.getByRole('navigation', { name: 'Legal' });
    for (const page of LEGAL_PAGES) expect(within(legalNav).getByRole('link', { name: page.title })).toHaveAttribute('href', page.path);
    expect(within(legalNav).getByRole('link', { name: 'Report a security issue' })).toHaveAttribute('href', '/.well-known/security.txt');
    expect(within(legalNav).getByRole('link', { name: 'Report abuse' })).toHaveAttribute('href', 'mailto:abuse@paxofi.com');
  });

  it('search for visitors asks only the public search, never the cart or the session (PW-2)', async () => {
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(
        path.startsWith('/api/v1/domains/search')
          ? json(200, { results: [{ domain: 'adaskitchen.ng', tld: 'ng', status: 'taken', featured: false, label: 'none', register: { usd: 1000, ngn: 1500000 }, renew: null }], ideas: [] })
          : json(200, { tlds: [], total: 0 }),
      ),
    ) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
    render(<App path="/search" search="?name=adaskitchen.ng" fetchImpl={fetchImpl} navigate={vi.fn()} />);

    expect(await screen.findByText('adaskitchen.ng')).toBeInTheDocument();
    expect(calls(fetchImpl)).toContain('/api/v1/domains/search?name=adaskitchen.ng');
    expect(calls(fetchImpl).some((p) => p.startsWith('/api/v1/cart') || p.startsWith('/api/v1/auth'))).toBe(false);
  });

  it('offers account creation, not a cart, for an available name (PW-6)', async () => {
    const fetchImpl = vi.fn((path: string, init?: RequestInit) =>
      Promise.resolve(
        path.startsWith('/api/v1/domains/search')
          ? json(200, { results: [{ domain: 'adaskitchen.ng', tld: 'ng', status: 'available', featured: false, label: 'none', register: { usd: 1000, ngn: 1500000 }, renew: null }], ideas: [] })
          : path.startsWith('/api/v1/domains/check') && init?.method === 'POST'
            ? json(503, {})
            : json(200, { tlds: [], total: 0 }),
      ),
    ) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
    render(<App path="/search" search="?name=adaskitchen.ng" fetchImpl={fetchImpl} navigate={vi.fn()} />);

    const link = await screen.findByRole('link', { name: 'Create an account to buy adaskitchen.ng' });
    expect(link).toHaveAttribute('href', '/register');
    expect(screen.queryByRole('button', { name: /Choose/ })).not.toBeInTheDocument();
  });
});

describe('untrusted input stays text (PW-5, PW-6)', () => {
  it('puts a hostile name from the address bar into the box as text only', () => {
    const fetchImpl = vi.fn(() => Promise.resolve(json(422, { code: 'invalid_name' }))) as unknown as typeof fetch;
    const hostile = '<img src=x onerror=alert(1)>';
    const { container } = render(<App path="/search" search={`?${new URLSearchParams({ name: hostile }).toString()}`} fetchImpl={fetchImpl} navigate={vi.fn()} />);

    expect(screen.getByRole('textbox', { name: 'Domain name' })).toHaveValue(hostile);
    // The footer's provider logos are the only images; nothing came from the address bar.
    expect([...container.querySelectorAll('img')].map((img) => img.alt)).toEqual(['Paystack', 'Flutterwave']);
    expect(container.querySelector('img[src="x"], [onerror]')).toBeNull();
  });

  it('ignores an over-long name and builds only same-origin search paths', () => {
    expect(searchedName(`?name=${'a'.repeat(254)}`)).toBe('');
    expect(searchedName('?name=ada.ng')).toBe('ada.ng');
    expect(searchPath('')).toBe('/search');
    expect(searchPath('//evil.example/x?y')).toBe('/search?name=%2F%2Fevil.example%2Fx%3Fy');
  });

  it('sends a landing-page search to the search page', async () => {
    const navigate = vi.fn();
    const fetchImpl = vi.fn(() => Promise.resolve(json(401, {}))) as unknown as typeof fetch;
    render(<App path="/" fetchImpl={fetchImpl} navigate={navigate} />);

    await userEvent.type(await screen.findByRole('textbox', { name: 'Find your domain' }), 'AdasKitchen');
    await userEvent.click(screen.getByRole('button', { name: 'Search' }));
    expect(navigate).toHaveBeenCalledWith('/search?name=adaskitchen');
  });
});

describe('cookies (PW-3)', () => {
  it('shows a notice that is not a consent choice, and remembers its dismissal in this browser only', async () => {
    const fetchImpl = vi.fn();
    const { unmount } = render(<App path="/legal/terms" fetchImpl={fetchImpl as unknown as typeof fetch} navigate={vi.fn()} />);

    const notice = screen.getByRole('region', { name: 'Cookies' });
    expect(within(notice).getByText(/No advertising or tracking cookies/)).toBeInTheDocument();
    await userEvent.click(within(notice).getByRole('button', { name: 'OK' }));
    expect(screen.queryByRole('region', { name: 'Cookies' })).not.toBeInTheDocument();
    expect(window.localStorage.getItem(COOKIE_NOTICE_KEY)).toBe('1');
    expect(fetchImpl).not.toHaveBeenCalled();

    unmount();
    render(<App path="/legal/privacy" fetchImpl={fetchImpl as unknown as typeof fetch} navigate={vi.fn()} />);
    expect(screen.queryByRole('region', { name: 'Cookies' })).not.toBeInTheDocument();
  });

  it('lists exactly the cookies the server defines', () => {
    const sources = import.meta.glob<string>('../../../src/Http/*.php', { query: '?raw', import: 'default', eager: true });
    const defined = new Set<string>();
    for (const source of Object.values(sources)) {
      const match = /const string NAME = '([^']+)'/.exec(source);
      if (match?.[1] !== undefined) defined.add(match[1]);
    }
    expect(defined.size).toBeGreaterThan(0);
    expect(new Set(COOKIES.map((c) => c.name))).toEqual(defined);

    render(<App path="/legal/cookies" navigate={vi.fn()} />);
    for (const cookie of COOKIES) expect(screen.getByText(cookie.name)).toBeInTheDocument();
  });
});

describe('inner public pages', () => {
  it('lists every section of a legal page, each linking to it', () => {
    const { container } = render(<App path="/legal/terms" navigate={vi.fn()} />);
    const links = within(screen.getByRole('navigation', { name: 'On this page' })).getAllByRole('link');
    expect(links).toHaveLength(10);
    for (const link of links) {
      const section = container.querySelector(link.getAttribute('href') ?? '');
      expect(section?.querySelector('h2')?.textContent).toBe(link.textContent);
    }
  });

  it('says so when prices cannot be loaded', async () => {
    render(<App path="/prices" fetchImpl={vi.fn(() => Promise.resolve(json(503, {}))) as unknown as typeof fetch} navigate={vi.fn()} />);
    expect(await screen.findByText(/Prices are not available right now/)).toBeInTheDocument();
  });
});

describe('legal version and security.txt (PW-8, PW-9)', () => {
  it('shows the same version that sign-up records', () => {
    expect(identityConfig).toContain(`'TERMS_VERSION', '${LEGAL_VERSION}'`);
  });

  it('publishes a valid security.txt that is renewed before it expires', () => {
    const text = securityTxt;
    const fields = new Map<string, string[]>();
    for (const line of text.split('\n')) {
      if (line.startsWith('#') || line.trim() === '') continue;
      const at = line.indexOf(': ');
      expect(at).toBeGreaterThan(0);
      const key = line.slice(0, at);
      fields.set(key, [...(fields.get(key) ?? []), line.slice(at + 2)]);
    }
    expect(fields.get('Contact')).toEqual(['https://github.com/Paxofi-Technologies/paxofi-cloud/security/advisories/new']);
    expect(fields.get('Canonical')).toEqual(['https://cloud.paxofi.com/.well-known/security.txt']);
    expect(fields.get('Expires')).toHaveLength(1);
    const expires = Date.parse(fields.get('Expires')?.[0] ?? '');
    const day = 86_400_000;
    // RFC 9116 asks for at most a year; renew it when fewer than 30 days remain.
    expect(expires - Date.now()).toBeGreaterThan(30 * day);
    expect(expires - Date.now()).toBeLessThan(366 * day);
  });
});

describe('homepage (PW-1, PW-4, PW-6)', () => {
  const featured = [
    { tld: 'ng', featured: true, label: 'none', category: 'geographic', register: { usd: 1000, ngn: 1500000 }, renew: { usd: 1000, ngn: 1600000 }, transfer: null },
    { tld: 'com', featured: true, label: 'none', category: 'business', register: { usd: 1200, ngn: 2000000 }, renew: { usd: 1200, ngn: 2000000 }, transfer: null },
  ];
  const catalogue = {
    currencies: ['NGN', 'USD'],
    products: [
      {
        slug: 'cloud-vps', kind: 'vps', name: 'Cloud servers', description: '',
        plans: [
          { slug: 'vps-small', name: 'Starter', description: '1 vCPU, 2 GB RAM', cycles: [{ cycle: 'monthly', months: 1, prices: { NGN: { first_term: 900000, renewal: 900000 }, USD: { first_term: 600, renewal: 600 } } }], options: [] },
          { slug: 'vps-medium', name: 'Business', description: '<b>2 vCPU</b>', label: 'recommended', cycles: [{ cycle: 'monthly', months: 1, prices: { NGN: { first_term: 1800000, renewal: 2000000 } } }], options: [] },
          { slug: 'BAD SLUG', name: 'Hidden', description: '', cycles: [], options: [] },
        ],
      },
      { slug: 'reseller', kind: 'reseller', name: 'Not a homepage kind', description: '', plans: [{ slug: 'x', name: 'X', description: '', cycles: [] }] },
    ],
  };

  function api(path: string) {
    if (path === '/api/v1/auth/session') return Promise.resolve(json(401, { code: 'not_signed_in' }));
    if (path.startsWith('/api/v1/domains/prices')) return Promise.resolve(json(200, { featured, rows: featured, categories: {}, total: 2, page: 1, page_size: 25 }));
    if (path === '/api/v1/catalogue') return Promise.resolve(json(200, catalogue));
    return Promise.resolve(json(500, {}));
  }

  it('shows live extension prices and server plans from the public API, as text', async () => {
    const fetchImpl = vi.fn(api) as unknown as typeof fetch;
    render(<App path="/" fetchImpl={fetchImpl} navigate={vi.fn()} />);

    const cards = await screen.findByRole('list', { name: 'Featured extensions' });
    expect(within(cards).getByRole('link', { name: /^\.ng/ })).toHaveAttribute('href', '/search?name=yourname.ng');
    expect(within(cards).getByText(/15,000/)).toBeInTheDocument();
    expect(within(cards).getByText(/Renews .*16,000/)).toBeInTheDocument();

    const plans = screen.getByRole('list', { name: 'Cloud servers plans' });
    expect(within(plans).getByRole('heading', { name: 'Starter' })).toBeInTheDocument();
    expect(within(plans).getByText('<b>2 vCPU</b>')).toBeInTheDocument();
    expect(within(plans).getByText(/Renews at .*20,000/)).toBeInTheDocument();
    expect(within(plans).queryByText('Hidden')).not.toBeInTheDocument();
    expect(screen.queryByText('Not a homepage kind')).not.toBeInTheDocument();
  });

  it('shows no prices, never made-up ones, when the price API is down', async () => {
    const fetchImpl = vi.fn((path: string) => (path === '/api/v1/auth/session' ? api(path) : Promise.resolve(json(503, {})))) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
    render(<App path="/" fetchImpl={fetchImpl} navigate={vi.fn()} />);

    expect(await screen.findByText(/server plans and prices appear here/)).toBeInTheDocument();
    expect(screen.queryByRole('list', { name: 'Featured extensions' })).not.toBeInTheDocument();
    expect(screen.queryByText(/₦\s?\d|\d,\d{3}\.\d{2}|\[₦/)).not.toBeInTheDocument();
  });

  it('adds the chosen ending only to a name that has none', async () => {
    const navigate = vi.fn();
    render(<App path="/" fetchImpl={vi.fn(api) as unknown as typeof fetch} navigate={navigate} />);
    const input = await screen.findByLabelText('Find your domain');
    await userEvent.selectOptions(await screen.findByLabelText('Ending'), 'ng');
    await userEvent.type(input, 'Acme{Enter}');
    expect(navigate).toHaveBeenLastCalledWith('/search?name=acme.ng');
    await userEvent.clear(input);
    await userEvent.type(input, 'acme.com{Enter}');
    expect(navigate).toHaveBeenLastCalledWith('/search?name=acme.com');
  });

  it('sends a transfer to My domains through sign-in', async () => {
    render(<App path="/" fetchImpl={vi.fn(api) as unknown as typeof fetch} navigate={vi.fn()} />);
    await userEvent.click(await screen.findByRole('button', { name: 'Transfer' }));
    expect(screen.getByRole('link', { name: 'Sign in to transfer' })).toHaveAttribute('href', '/sign-in?next=%2Fmy-domains');
  });

  it('loads every photo from this site only (PW-1)', async () => {
    const { container } = render(<App path="/" fetchImpl={vi.fn(api) as unknown as typeof fetch} navigate={vi.fn()} />);
    await screen.findByRole('list', { name: 'Featured extensions' });

    const images = [...container.querySelectorAll('img')];
    expect(images.length).toBeGreaterThan(0);
    for (const img of images) expect(img.getAttribute('src') ?? '').not.toMatch(/^(https?:)?\/\//);
  });
});

describe('registrant details sent outside Nigeria (provisioning PV-356, PV-357)', () => {
  it('the Privacy Policy names every registrar and its country', () => {
    render(<App path="/legal/privacy" fetchImpl={vi.fn() as unknown as typeof fetch} navigate={vi.fn()} />);

    const section = screen.getByRole('heading', { name: '5. Registrant details sent outside Nigeria' }).closest('section') as HTMLElement;
    for (const r of REGISTRARS) expect(within(section).getByText(`${r.name}: ${r.country}`)).toBeInTheDocument();
    expect(within(section).getByText(/registrar and the registry still receive them/)).toBeInTheDocument();
  });
});
