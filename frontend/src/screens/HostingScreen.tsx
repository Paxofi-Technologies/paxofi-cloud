import { useEffect, useId, useState } from 'react';
import { Alert, Badge, Button, Card, PlanLabel, TextField } from '../components';
import { GlobeIcon, ReceiptIcon, ServerIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { addDomainToCart, fetchCart } from '../lib/cart';
import { addHostingToCart, CYCLE_LABELS, CYCLES, fetchPlans, fetchProof, proveDomain, type Cycle, type DomainProof, type DomainSource, type HostingPlans, type ProofState } from '../lib/hosting';
import { formatMoney } from '../lib/money';
import type { SearchResult } from './DomainSearchScreen';
import { HostingNewDomain } from './HostingNewDomain';

/** What the page offers: a new name, searched for right here, goes to the server as a domain from the cart. */
type Choice = DomainSource | 'new';

export interface HostingScreenProps {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  onFindDomains: () => void;
  onCheckout: () => void;
  onCartChange?: () => void;
  /** Polling interval while a TXT record is being read; tests shorten it. */
  pollMs?: number;
}

const PROOF: Record<ProofState, { tone: Tone; label: string; note: string }> = {
  waiting: { tone: 'neutral', label: 'Not checked yet', note: 'Add the record where your domain is managed, then check it here.' },
  checking: { tone: 'info', label: 'Checking…', note: 'We are reading the record. This takes a few seconds.' },
  verified: { tone: 'success', label: 'Confirmed', note: 'The domain is confirmed. Keep the record until your hosting is set up.' },
  record_missing: { tone: 'warning', label: 'Record not found', note: 'We cannot see the record yet. A new record can take up to an hour to show. Check the name and value, then try again.' },
  no_answer: { tone: 'warning', label: "Couldn't check", note: 'The check did not get an answer. Please try again in a minute.' },
};

/** How many times the page asks for the result before the customer has to press the button again. */
const MAX_POLLS = 30;

/**
 * Web hosting (THREAT-MODEL-HOSTING.md HO-7, HO-8): choose a billing period
 * and plan, choose the domain, add both to the cart. A domain registered
 * elsewhere needs a TXT record first, so nobody can take hosting (and mail)
 * for a name that is not theirs.
 */
export function HostingScreen({ csrfToken, fetchImpl, onFindDomains, onCheckout, onCartChange, pollMs = 2000 }: HostingScreenProps) {
  const [data, setData] = useState<HostingPlans | null>(null);
  const [cartDomains, setCartDomains] = useState<string[]>([]);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [cycle, setCycle] = useState<Cycle | null>(null);
  const [plan, setPlan] = useState<string | null>(null);
  const [source, setSource] = useState<Choice>('new');
  const [picked, setPicked] = useState<Partial<Record<'cart' | 'account', string>>>({});
  const [fresh, setFresh] = useState<SearchResult | null>(null);
  const [typed, setTyped] = useState('');
  const [proof, setProof] = useState<DomainProof | null>(null);
  const [polls, setPolls] = useState(0);
  const [busy, setBusy] = useState<'proof' | 'add' | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [added, setAdded] = useState<string | null>(null);
  const ids = useId();

  useEffect(() => {
    let active = true;
    void Promise.all([fetchPlans(fetchImpl), fetchCart(fetchImpl)]).then(([plans, cart]) => {
      if (!active) return;
      if (plans.kind === 'error') {
        setLoadError(plans.message);
        return;
      }
      const inCart = cart.kind === 'ok' ? cart.cart.lines.map((l) => l.domain) : [];
      setData(plans.plans);
      setCartDomains(inCart);
      const offered = CYCLES.filter((c) => plans.plans.plans.some((p) => p.cycles.some((x) => x.cycle === c)));
      setCycle(offered.find((c) => c === 'annual') ?? offered[0] ?? null);
      setSource(inCart.length > 0 ? 'cart' : plans.plans.domains.length > 0 ? 'account' : 'new');
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  const checking = proof?.state === 'checking' && polls < MAX_POLLS ? proof.domain : null;
  useEffect(() => {
    if (checking === null) return;
    let active = true;
    const timer = setTimeout(() => {
      void fetchProof(checking, fetchImpl).then((r) => {
        if (!active) return;
        setPolls((n) => n + 1);
        // A failed read is tried again; the last known state stays on screen.
        if (r.kind === 'ok') setProof(r.proof);
      });
    }, pollMs);
    return () => {
      active = false;
      clearTimeout(timer);
    };
  }, [checking, polls, fetchImpl, pollMs]);

  async function prove(check: boolean) {
    setBusy('proof');
    setError(null);
    const r = await proveDomain(check && proof ? proof.domain : typed, check, csrfToken, fetchImpl);
    setBusy(null);
    if (r.kind === 'error') {
      setError(r.message);
      return;
    }
    setPolls(0);
    setProof(r.proof);
  }

  if (loadError !== null) return <Alert tone="danger">{loadError}</Alert>;
  if (data === null) {
    return (
      <p className="pc-loading" role="status">
        Loading…
      </p>
    );
  }

  const header = (
    <div className="pc-page-header">
      <div>
        <h1>Web hosting</h1>
        <p className="pc-muted">Choose a plan, then the domain it is for.</p>
      </div>
    </div>
  );
  if (!data.available || data.plans.length === 0 || cycle === null) {
    return (
      <div className="pc-stack">
        {header}
        <Card title="Web hosting opens soon" icon={<ServerIcon />}>
          <p>We are getting our hosting ready. You can already register your domain, and add hosting to it later.</p>
          <div className="pc-row">
            <Button onClick={onFindDomains}>Find a domain</Button>
          </div>
        </Card>
      </div>
    );
  }

  const offered = CYCLES.filter((c) => data.plans.some((p) => p.cycles.some((x) => x.cycle === c)));
  const shown = data.plans.flatMap((p) => p.cycles.filter((c) => c.cycle === cycle).map((c) => ({ plan: p, price: c })));
  const chosen = shown.find((s) => s.plan.slug === plan);
  const own = source === 'cart' ? cartDomains : source === 'account' ? data.domains : [];
  const domain = source === 'new' ? (fresh?.domain ?? null) : source === 'outside' ? (proof?.state === 'verified' ? proof.domain : null) : (own.find((d) => d === picked[source]) ?? own[0] ?? null);
  const naira = (minor: number) => formatMoney({ minor, currency: 'NGN' });
  const period = CYCLE_LABELS[cycle];

  async function add() {
    if (!chosen || domain === null || cycle === null) return;
    setBusy('add');
    setError(null);
    setAdded(null);
    const isNew = source === 'new';
    if (isNew && !cartDomains.includes(domain)) {
      const d = await addDomainToCart(domain, csrfToken, fetchImpl);
      if (d.kind === 'error') {
        setBusy(null);
        setError(d.message);
        return;
      }
      setCartDomains(d.cart.lines.map((l) => l.domain));
      onCartChange?.();
    }
    const r = await addHostingToCart({ plan: chosen.plan.slug, cycle, domain, source: isNew ? 'cart' : source }, csrfToken, fetchImpl);
    setBusy(null);
    if (r.kind === 'error') {
      setError(isNew ? `${domain} is in your cart, but the hosting could not be added: ${r.message}` : r.message);
      return;
    }
    setAdded(isNew ? `${domain} and its ${chosen.plan.name} hosting are in your cart. You pay for both with one invoice.` : `${chosen.plan.name} hosting for ${domain} is in your cart.`);
    onCartChange?.();
  }

  const sources: { value: Choice; label: string }[] = [
    { value: 'new', label: 'Register a new domain' },
    ...(cartDomains.length > 0 ? [{ value: 'cart' as const, label: 'A domain already in my cart' }] : []),
    { value: 'account', label: 'A domain I already have with PaxofiCloud' },
    { value: 'outside', label: 'A domain registered with another company' },
  ];
  const state = proof ? PROOF[proof.state] : null;

  return (
    <div className="pc-stack">
      {header}

      <Card title="1. Choose a plan" icon={<ServerIcon />}>
        <fieldset className="pc-form-section">
          <legend>Pay for</legend>
          <div className="pc-row">
            {offered.map((c) => (
              <span key={c} className="pc-check">
                <input id={`${ids}-${c}`} className="pc-check__input" type="radio" name={`${ids}-cycle`} checked={cycle === c} onChange={() => setCycle(c)} />
                <label className="pc-check__label" htmlFor={`${ids}-${c}`}>
                  {CYCLE_LABELS[c]}
                </label>
              </span>
            ))}
          </div>
        </fieldset>
        <ul className="pc-plans">
          {shown.map(({ plan: p, price }) => {
            const isChosen = p.slug === chosen?.plan.slug;
            return (
              <li key={p.slug} className={isChosen ? 'pc-plan pc-plan--chosen' : 'pc-plan'}>
                <h3>
                  {p.name} <PlanLabel label={p.label} className="pc-plan-label" />
                </h3>
                {p.description !== '' && <p className="pc-small pc-muted">{p.description}</p>}
                <p className="pc-plan__price">
                  <strong>{naira(price.ngn.first)}</strong> <span className="pc-small pc-muted">for {period}</span>
                </p>
                <p className="pc-small pc-muted">
                  {formatMoney({ minor: price.usd.first, currency: 'USD' })} · then {naira(price.ngn.renewal)} for {period}
                </p>
                <Button size="sm" variant={isChosen ? 'primary' : 'secondary'} aria-pressed={isChosen} aria-label={`Choose ${p.name}`} onClick={() => setPlan(p.slug)}>
                  {isChosen ? 'Chosen' : 'Choose'}
                </Button>
              </li>
            );
          })}
        </ul>
        <p className="pc-small pc-muted">Prices are before tax.</p>
      </Card>

      <Card title="2. Choose the domain" icon={<GlobeIcon />}>
        <fieldset className="pc-form-section">
          <legend>Which domain is the hosting for?</legend>
          <div className="pc-stack pc-stack--sm">
            {sources.map((s) => (
              <div key={s.value} className="pc-check">
                <input
                  id={`${ids}-${s.value}`}
                  className="pc-check__input"
                  type="radio"
                  name={`${ids}-source`}
                  checked={source === s.value}
                  onChange={() => {
                    setSource(s.value);
                    setError(null);
                  }}
                />
                <label className="pc-check__label" htmlFor={`${ids}-${s.value}`}>
                  {s.label}
                </label>
              </div>
            ))}
          </div>
        </fieldset>

        {source === 'new' && <HostingNewDomain fetchImpl={fetchImpl} chosen={fresh} onChoose={setFresh} />}
        {(source === 'cart' || source === 'account') && own.length > 0 && (
          <div className="pc-field">
            <label className="pc-field__label" htmlFor={`${ids}-domain`}>
              Domain
            </label>
            <select id={`${ids}-domain`} className="pc-input" value={domain ?? ''} onChange={(e) => setPicked((x) => ({ ...x, [source]: e.target.value }))}>
              {own.map((d) => (
                <option key={d} value={d}>
                  {d}
                </option>
              ))}
            </select>
          </div>
        )}
        {source === 'account' && own.length === 0 && <Alert tone="info">You have no active domain with us yet. You can register one here: choose “Register a new domain”.</Alert>}

        {source === 'outside' && (
          <div className="pc-stack">
            <form
              onSubmit={(e) => {
                e.preventDefault();
                void prove(false);
              }}
              noValidate
            >
              <TextField
                label="Your domain"
                value={typed}
                onChange={(e) => {
                  setTyped(e.target.value);
                  setProof(null);
                }}
                placeholder="example.com"
                autoCapitalize="none"
                autoComplete="off"
                spellCheck={false}
                maxLength={253}
                trailing={
                  <Button type="submit" variant="secondary" loading={busy === 'proof' && proof === null} disabled={typed.trim() === '' || busy !== null}>
                    Continue
                  </Button>
                }
              />
            </form>
            {proof && state && (
              <div className="pc-stack pc-stack--sm">
                <p>
                  Add this record where <strong>{proof.domain}</strong> is managed, so we know the domain is yours:
                </p>
                <dl className="pc-facts">
                  <div>
                    <dt>Type</dt>
                    <dd>TXT</dd>
                  </div>
                  <div>
                    <dt>Name</dt>
                    <dd>{proof.recordName}</dd>
                  </div>
                  <div>
                    <dt>Value</dt>
                    <dd>{proof.recordValue}</dd>
                  </div>
                </dl>
                <p className="pc-small pc-muted">Some companies add the domain to the name by themselves. If yours does, enter only _paxoficloud as the name.</p>
                <div className="pc-row" role="status">
                  <Badge tone={state.tone}>{state.label}</Badge>
                  <span className="pc-small pc-muted">{state.note}</span>
                </div>
                {proof.state !== 'verified' && (
                  <div className="pc-row">
                    <Button size="sm" variant="secondary" loading={busy === 'proof'} disabled={busy !== null || checking !== null} onClick={() => void prove(true)}>
                      Check now
                    </Button>
                  </div>
                )}
              </div>
            )}
          </div>
        )}
      </Card>

      {source === 'new' && chosen && fresh && (
        <Card title="Your order" icon={<ReceiptIcon />}>
          <dl className="pc-facts">
            <div>
              <dt>{fresh.domain}, 1 year</dt>
              <dd>{naira(fresh.register.ngn)}</dd>
            </div>
            <div>
              <dt>
                {chosen.plan.name} hosting, {period}
              </dt>
              <dd>{naira(chosen.price.ngn.first)}</dd>
            </div>
            <div>
              <dt>Together, before tax</dt>
              <dd>
                <strong>{naira(fresh.register.ngn + chosen.price.ngn.first)}</strong>
              </dd>
            </div>
          </dl>
          <p className="pc-small pc-muted pc-facts__note">One order, one invoice, one payment. We register the domain first, then set up the hosting.</p>
        </Card>
      )}
      {error !== null && <Alert tone="danger">{error}</Alert>}
      {added !== null && (
        <Alert
          tone="success"
          action={
            <Button size="sm" onClick={onCheckout}>
              Check out
            </Button>
          }
        >
          {added}
        </Alert>
      )}
      <div className="pc-row">
        <Button onClick={() => void add()} loading={busy === 'add'} disabled={!chosen || domain === null || busy !== null}>
          {chosen && domain !== null ? (source === 'new' ? `Add ${domain} and ${chosen.plan.name}` : `Add ${chosen.plan.name} for ${domain}`) : 'Add to cart'}
        </Button>
        {!chosen && <span className="pc-small pc-muted">Choose a plan first.</span>}
        {chosen && domain === null && <span className="pc-small pc-muted">{source === 'outside' ? 'Confirm your domain first.' : 'Choose a domain first.'}</span>}
      </div>
    </div>
  );
}
