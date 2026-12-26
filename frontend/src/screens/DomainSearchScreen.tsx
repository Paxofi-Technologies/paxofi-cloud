import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { Alert, Badge, Button, Card, PromoLabel, TextField } from '../components';
import { CheckIcon, GlobeIcon, SearchIcon } from '../components/icons';
import { describeWait, postJson } from '../lib/api';
import { addDomainToCart, fetchCart, removeFromCart, type Cart, type CartResult } from '../lib/cart';
import { formatMoney } from '../lib/money';
import { PageHero } from '../site/PublicLayout';
import { DomainPriceListView } from './DomainPriceList';

/** One searched name with its selling price (THREAT-MODEL-DOMAIN-SEARCH.md DS-9). Minor units only. */
export interface SearchResult {
  domain: string;
  tld: string;
  status: 'available' | 'taken' | 'unknown' | 'unavailable';
  /** True once the registrar has confirmed the status (DS-13). */
  confirmed?: boolean;
  premium?: boolean;
  featured: boolean;
  label: string;
  register: { usd: number; ngn: number };
  renew: { usd: number; ngn: number | null } | null;
}

/** A priced name idea (DS-23); shown only once the worker confirms it is available. */
export interface NameIdea {
  domain: string;
  tld: string;
  label: string;
  register: { usd: number; ngn: number };
  renew: { usd: number; ngn: number | null } | null;
}

type SearchOutcome = { kind: 'ok'; results: SearchResult[]; ideas: NameIdea[]; ideasShown: number } | { kind: 'error'; message: string };

/** At most this many ideas are shown (DS-23); staff may set fewer. */
export const MAX_IDEAS_SHOWN = 30;

const isMinor = (v: unknown): v is number => typeof v === 'number' && Number.isSafeInteger(v) && v >= 0;

/** Calls the public search and keeps only well-formed results; values are rendered as text. */
export async function searchDomains(name: string, fetchImpl: typeof fetch = fetch): Promise<SearchOutcome> {
  let response: Response;
  try {
    response = await fetchImpl(`/api/v1/domains/search?name=${encodeURIComponent(name)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
  } catch {
    return {
      kind: 'error',
      message: 'We could not reach PaxofiCloud. Check your connection and try again.',
    };
  }
  if (response.status === 429) {
    const wait = Number(response.headers.get('retry-after') ?? '60');
    return {
      kind: 'error',
      message: `Too many searches. Try again ${describeWait(Number.isFinite(wait) ? wait : 60)}.`,
    };
  }
  if (response.status === 422 || response.status === 400) {
    let code = '';
    try {
      const body = (await response.json()) as { code?: unknown };
      code = typeof body.code === 'string' ? body.code : '';
    } catch {
      // keep the general message
    }
    return {
      kind: 'error',
      message:
        code === 'unknown_extension'
          ? "We don't sell that extension yet. Try .ng, .com.ng, .com or another one."
          : 'Use letters, numbers and hyphens only, like yourbusiness or yourbusiness.ng.',
    };
  }
  if (!response.ok)
    return {
      kind: 'error',
      message: 'Search is not available right now. Please try again in a moment.',
    };
  const body = (await response.json()) as {
    results?: unknown;
    ideas?: unknown;
  };
  const results: SearchResult[] = [];
  for (const raw of Array.isArray(body.results) ? body.results : []) {
    const r = raw as Record<string, unknown>;
    const register = r.register as Record<string, unknown> | undefined;
    const renew = r.renew as Record<string, unknown> | null | undefined;
    if (
      typeof r.domain !== 'string' ||
      typeof r.tld !== 'string' ||
      (r.status !== 'available' && r.status !== 'taken' && r.status !== 'unknown') ||
      !register ||
      !isMinor(register.usd) ||
      !isMinor(register.ngn)
    )
      continue;
    results.push({
      domain: r.domain,
      tld: r.tld,
      status: r.status,
      featured: r.featured === true,
      label: typeof r.label === 'string' ? r.label : 'none',
      register: { usd: register.usd, ngn: register.ngn },
      renew: renew && isMinor(renew.usd) ? { usd: renew.usd, ngn: isMinor(renew.ngn) ? renew.ngn : null } : null,
    });
  }
  const ideas: NameIdea[] = [];
  for (const raw of Array.isArray(body.ideas) ? body.ideas.slice(0, 30) : []) {
    const r = raw as Record<string, unknown>;
    const register = r.register as Record<string, unknown> | undefined;
    const renew = r.renew as Record<string, unknown> | null | undefined;
    if (typeof r.domain !== 'string' || typeof r.tld !== 'string' || !register || !isMinor(register.usd) || !isMinor(register.ngn)) continue;
    ideas.push({
      domain: r.domain,
      tld: r.tld,
      label: typeof r.label === 'string' ? r.label : 'none',
      register: { usd: register.usd, ngn: register.ngn },
      renew: renew && isMinor(renew.usd) ? { usd: renew.usd, ngn: isMinor(renew.ngn) ? renew.ngn : null } : null,
    });
  }
  const shown = (body as { ideas_shown?: unknown }).ideas_shown;
  const ideasShown = typeof shown === 'number' && Number.isInteger(shown) && shown >= 0 ? Math.min(shown, MAX_IDEAS_SHOWN) : 20;
  return { kind: 'ok', results, ideas, ideasShown };
}

type RegistrarAnswer = {
  domain: string;
  status: SearchResult['status'];
  premium: boolean;
  register: { usd: number; ngn: number } | null;
};

/**
 * Asks the provider worker (DS-13, DS-14) about the names the first check could
 * not rule out, plus the name ideas (DS-23), and waits up to ~20 s for the answer.
 */
export async function confirmWithRegistrar(
  domains: string[],
  fetchImpl: typeof fetch = fetch,
  wait: (ms: number) => Promise<void> = (ms) => new Promise((r) => window.setTimeout(r, ms)),
  ideas: string[] = [],
): Promise<RegistrarAnswer[]> {
  if (domains.length === 0) return [];
  const payload = ideas.length > 0 ? { domains: domains.slice(0, 13), ideas: ideas.slice(0, 30) } : { domains: domains.slice(0, 13) };
  const queued = await postJson('/api/v1/domains/check', payload, fetchImpl);
  const id = queued.kind === 'ok' ? (queued.data as { id?: unknown } | null)?.id : undefined;
  if (typeof id !== 'string' || !/^[a-f0-9]{32}$/.test(id)) return [];
  for (let attempt = 0; attempt < 20; attempt++) {
    await wait(1000);
    let body: { status?: unknown; results?: unknown };
    try {
      const response = await fetchImpl(`/api/v1/domains/check?id=${id}`, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      if (!response.ok) return [];
      body = (await response.json()) as typeof body;
    } catch {
      return [];
    }
    if (body.status === 'pending') continue;
    if (body.status !== 'done' || !Array.isArray(body.results)) return [];
    const out: RegistrarAnswer[] = [];
    for (const raw of body.results) {
      const r = raw as Record<string, unknown>;
      const register = r.register as Record<string, unknown> | null | undefined;
      if (typeof r.domain !== 'string' || !['available', 'taken', 'unknown', 'unavailable'].includes(String(r.status))) continue;
      out.push({
        domain: r.domain,
        status: r.status as SearchResult['status'],
        premium: r.premium === true,
        register: register && isMinor(register.usd) && isMinor(register.ngn) ? { usd: register.usd, ngn: register.ngn } : null,
      });
    }
    return out;
  }
  return [];
}

/** Ideas confirmed available (and not premium without a price), at most `limit`, in the server's order. */
export function availableIdeas(ideas: readonly NameIdea[], answers: readonly RegistrarAnswer[], limit = 20): SearchResult[] {
  const byDomain = new Map(answers.map((a) => [a.domain, a]));
  const out: SearchResult[] = [];
  for (const idea of ideas) {
    const a = byDomain.get(idea.domain);
    if (!a || a.status !== 'available' || (a.premium && !a.register)) continue;
    out.push({
      ...idea,
      status: 'available',
      confirmed: true,
      premium: a.premium,
      featured: false,
      register: a.premium && a.register ? a.register : idea.register,
      renew: a.premium ? null : idea.renew,
    });
    if (out.length >= Math.min(limit, MAX_IDEAS_SHOWN)) break;
  }
  return out;
}

/** The registrar's answer wins over RDAP; "unknown" from the registrar keeps the RDAP result. */
export function mergeAnswers(results: readonly SearchResult[], answers: readonly RegistrarAnswer[]): SearchResult[] {
  const byDomain = new Map(answers.map((a) => [a.domain, a]));
  return results.map((r) => {
    const a = byDomain.get(r.domain);
    if (!a || a.status === 'unknown') return r;
    const next: SearchResult = {
      ...r,
      status: a.status,
      confirmed: true,
      premium: a.premium,
    };
    if (a.premium && a.register) next.register = a.register;
    if (a.premium && !a.register && a.status === 'available') next.status = 'unavailable';
    if (a.premium) next.renew = null;
    return next;
  });
}

function SearchIntro({ visitor, children }: { visitor: boolean; children: ReactNode }) {
  const lead = 'Search .ng, .com.ng, .com and more. Prices are for the first year.';
  if (visitor) {
    return (
      <PageHero title="Find your domain">
        <p>{lead}</p>
        {children}
      </PageHero>
    );
  }
  return (
    <>
      <div>
        <h1>Find your domain</h1>
        <p className="pc-muted">{lead}</p>
      </div>
      <Card>{children}</Card>
    </>
  );
}

/**
 * Find a domain (DOM-001, DOM-003): the typed name in its extension and our
 * featured extensions, with live availability (a pre-check; the registrar
 * confirms at checkout) and our prices in naira and US dollars.
 */
/**
 * DS-32: ICANN Lookup for a taken name, opened only when the customer clicks. None for Nigerian names:
 * NiRA's public RDAP does not answer, so ICANN Lookup cannot show them.
 */
export function whoisUrl(r: Pick<SearchResult, 'domain' | 'tld'>): string | null {
  if (r.tld === 'ng' || r.tld.endsWith('.ng')) return null;
  return `https://lookup.icann.org/en/lookup?name=${encodeURIComponent(r.domain)}`;
}

export function DomainSearchScreen({
  csrfToken,
  fetchImpl,
  onCheckout,
  cartVersion = 0,
  onCartChange,
  visitor = false,
  initialQuery = '',
}: {
  /** A visitor who is not signed in (public website PW-2): no cart, no portal calls. */
  visitor?: boolean;
  /** A name to search for straight away, put into the box as text (PW-6). */
  initialQuery?: string;
  csrfToken?: string | undefined;
  fetchImpl?: typeof fetch | undefined;
  onCheckout?: () => void;
  cartVersion?: number;
  onCartChange?: () => void;
}) {
  const [query, setQuery] = useState(initialQuery);
  const [error, setError] = useState<string | undefined>();
  const [results, setResults] = useState<readonly SearchResult[] | null>(null);
  const [ideas, setIdeas] = useState<readonly SearchResult[]>([]);
  const [loading, setLoading] = useState(false);
  const [confirming, setConfirming] = useState(false);
  const [cart, setCart] = useState<Cart | null>(null);
  const [cartError, setCartError] = useState<string | undefined>();
  const [busy, setBusy] = useState<string | null>(null);
  const top = useRef<HTMLDivElement>(null);

  // The cart lives on the server (CD-20), so choices survive a refresh.
  useEffect(() => {
    if (visitor) return;
    let active = true;
    void fetchCart(fetchImpl).then((r) => {
      if (!active) return;
      if (r.kind === 'ok') setCart(r.cart);
      else setCartError(r.message);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, cartVersion, visitor]);

  const inCart = new Map((cart?.lines ?? []).map((l) => [l.domain, l]));

  /** A card or price-list row puts that extension into the search box. */
  function pick(tld: string) {
    const name = query.trim().toLowerCase().split('.')[0] ?? '';
    setQuery(`${name || 'yourname'}.${tld}`);
    setError(undefined);
    top.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    top.current?.querySelector('input')?.focus();
  }

  async function search(event: FormEvent) {
    event.preventDefault();
    await runSearch(query);
  }

  async function runSearch(typed: string) {
    const name = typed.trim().toLowerCase();
    if (name === '') {
      setError('Type the name you want, like yourbusiness.');
      return;
    }
    setLoading(true);
    setError(undefined);
    const outcome = await searchDomains(name, fetchImpl);
    setLoading(false);
    if (outcome.kind === 'error') {
      setError(outcome.message);
      setResults(null);
      return;
    }
    setResults(outcome.results);
    setIdeas([]);
    const toConfirm = outcome.results.filter((r) => r.status !== 'taken').map((r) => r.domain);
    const ideaNames = outcome.ideas.map((i) => i.domain);
    if (toConfirm.length > 0) {
      setConfirming(true);
      const answers = await confirmWithRegistrar(toConfirm, fetchImpl, undefined, ideaNames);
      setConfirming(false);
      if (answers.length > 0) {
        setResults((current) => (current ? mergeAnswers(current, answers) : current));
        setIdeas(availableIdeas(outcome.ideas, answers, outcome.ideasShown));
      }
    }
  }

  async function toggle(result: SearchResult) {
    if (!csrfToken || busy) return;
    setBusy(result.domain);
    setCartError(undefined);
    const line = inCart.get(result.domain);
    const outcome: CartResult = line ? await removeFromCart(line.id, csrfToken, fetchImpl) : await addDomainToCart(result.domain, csrfToken, fetchImpl);
    setBusy(null);
    if (outcome.kind === 'ok') {
      setCart(outcome.cart);
      onCartChange?.();
    } else setCartError(outcome.message);
  }

  // The total covers hosting plans too, so they are counted with the domains.
  const hostingCount = cart?.hosting.length ?? 0;
  const inCartCount = (cart?.lines.length ?? 0) + hostingCount;

  // A name handed over from the landing page is searched once, on arrival.
  const searchedInitial = useRef(false);
  useEffect(() => {
    if (searchedInitial.current || initialQuery.trim() === '') return;
    searchedInitial.current = true;
    void runSearch(initialQuery);
  });

  /** One result row: exact match, other extension or name idea. */
  function row(r: SearchResult, exact: boolean) {
    const chosen = inCart.has(r.domain);
    const whois = r.status === 'taken' ? whoisUrl(r) : null;
    return (
      <li key={r.domain} className={`pc-result${exact ? ' pc-result--exact' : ''}`}>
        <div className="pc-result__name">
          <span className="pc-result__domain">{r.domain}</span>
          {r.status === 'available' && <Badge tone="success">Available</Badge>}
          {r.status === 'taken' && <Badge tone="neutral">Taken</Badge>}
          {r.status === 'unknown' && <Badge tone="warning">{confirming ? 'Checking…' : "Couldn't check"}</Badge>}
          {r.status === 'unavailable' && <Badge tone="neutral">Not available</Badge>}
          {/* DS-35: "Premium" only on a name the customer could buy; on a taken name it is noise. */}
          {r.premium && r.status === 'available' && <Badge tone="accent">Premium</Badge>}
          {/* DS-32: a promotion only on a name the customer can buy. */}
          {r.status === 'available' && <PromoLabel label={r.label} />}
          {(r.tld === 'ng' || r.tld.endsWith('.ng')) && <Badge tone="info">Nigeria</Badge>}
        </div>
        {r.status === 'available' ? (
          <div className="pc-result__buy">
            <span className="pc-result__price">
              {formatMoney({ minor: r.register.ngn, currency: 'NGN' })}
              <span className="pc-muted pc-small">/yr</span>
              <br />
              <span className="pc-muted pc-small">
                {formatMoney({ minor: r.register.usd, currency: 'USD' })}
                {r.renew && r.renew.ngn !== null && r.renew.ngn !== r.register.ngn
                  ? ` · renews at ${formatMoney({ minor: r.renew.ngn, currency: 'NGN' })}`
                  : ''}
              </span>
            </span>
            {/* DS-35: premium names are not sold online yet (CRT-003; checkout refuses them, CD-23). */}
            {visitor && !r.premium ? (
              <a href="/register" className="pc-button pc-button--primary pc-button--sm" aria-label={`Create an account to buy ${r.domain}`}>
                Create account to buy
              </a>
            ) : r.premium && !chosen ? (
              <span className="pc-small pc-muted">Premium name: not sold online yet</span>
            ) : (
              <Button
                size="sm"
                variant={chosen ? 'secondary' : 'primary'}
                aria-pressed={chosen}
                aria-label={`${chosen ? 'Remove' : 'Choose'} ${r.domain}`}
                loading={busy === r.domain}
                disabled={!csrfToken || (busy !== null && busy !== r.domain)}
                onClick={() => void toggle(r)}
              >
                {chosen ? (
                  <>
                    <CheckIcon />
                    Chosen
                  </>
                ) : (
                  'Choose'
                )}
              </Button>
            )}
          </div>
        ) : (
          <span className="pc-small pc-muted">
            {r.status === 'taken' ? (
              <>
                Already registered
                {whois !== null && (
                  <>
                    {' · '}
                    <a href={whois} target="_blank" rel="noopener noreferrer" aria-label={`Who owns ${r.domain}? Opens ICANN Lookup in a new tab`}>
                      Who owns it?
                    </a>
                  </>
                )}
              </>
            ) : r.status === 'unavailable'
                ? r.premium
                  ? 'Premium name: contact us for the price'
                  : 'Reserved by the registry'
                : confirming
                  ? 'Asking the registry…'
                  : 'Try again in a minute'}
          </span>
        )}
      </li>
    );
  }

  return (
    <div className={visitor ? 'pc-publicpage' : 'pc-stack'} ref={top}>
      {/* On the public website the title and the search box sit in the navy page band. */}
      <SearchIntro visitor={visitor}>
        <form onSubmit={(e) => void search(e)} role="search" noValidate>
          <TextField
            label="Domain name"
            placeholder="yourbusiness.ng"
            autoComplete="off"
            spellCheck={false}
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            error={error}
            trailing={
              <Button type="submit" loading={loading}>
                <SearchIcon />
                Search
              </Button>
            }
          />
        </form>
      </SearchIntro>

      <div aria-live="polite" className="pc-stack">
        {results && (
          <Card title="Results" icon={<SearchIcon />} actions={<span className="pc-small pc-muted">{confirming ? 'Confirming with the registry…' : 'Checked with the registry; confirmed again at checkout.'}</span>}>
            {results.length === 0 ? (
              <p className="pc-muted">No extensions are on sale yet. Please check back soon.</p>
            ) : (
              <ul className="pc-results">{results.map((r, i) => row(r, i === 0))}</ul>
            )}
          </Card>
        )}

        {ideas.length > 0 && (
          <Card title="More ideas" icon={<GlobeIcon />} actions={<span className="pc-small pc-muted">Available right now; confirmed again at checkout.</span>}>
            <ul className="pc-results">{ideas.map((r) => row(r, false))}</ul>
          </Card>
        )}

        {cartError && <Alert tone="danger">{cartError}</Alert>}
        {inCartCount > 0 && (
          <div className="pc-cartbar" role="status">
            <span>
              <strong>{inCartCount}</strong> {hostingCount > 0 ? (inCartCount === 1 ? 'item' : 'items') : inCartCount === 1 ? 'domain' : 'domains'} in your cart ·{' '}
              <strong>
                {cart?.total.ngn !== null && cart?.total.ngn !== undefined
                  ? formatMoney({ minor: cart.total.ngn, currency: 'NGN' })
                  : formatMoney({
                      minor: cart?.total.usd ?? 0,
                      currency: 'USD',
                    })}
              </strong>{' '}
              before VAT
            </span>
            {onCheckout && (
              <Button size="sm" onClick={onCheckout}>
                Check out
              </Button>
            )}
          </div>
        )}
      </div>

      <DomainPriceListView fetchImpl={fetchImpl} onPick={pick} />
    </div>
  );
}
