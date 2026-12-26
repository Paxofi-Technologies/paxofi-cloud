import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { CheckIcon, SearchIcon } from '../components/icons';
import { formatMoney } from '../lib/money';
import type { PriceRow } from '../screens/DomainPriceList';
import { PublicLayout } from './PublicLayout';
import { extensionSearchPath, fetchHomeData, type HomeData, type HomePlan, type HomeProduct } from './homeData';
import { reveal, revealItems, revealScene } from './reveal';
import astronautImage from './images/hero-astronaut.svg';
import groundImage from './images/hero-ground.svg';
import planetImage from './images/hero-planet.svg';
import rocketImage from './images/hero-rocket.svg';

/** Naira for headlines: whole amounts lose their ".00"; kobo, when there are any, always show. */
const ngn = (minor: number) => {
  const full = formatMoney({ minor, currency: 'NGN' });
  return minor % 100 === 0 ? full.replace(/\.00$/, '') : full;
};

/** Where "Transfer" sends a visitor: moving a domain in happens from My domains, after signing in. */
const TRANSFER_PATH = `/sign-in?next=${encodeURIComponent('/my-domains')}`;

type IconName = 'search' | 'naira' | 'bell' | 'server' | 'shield' | 'cookie' | 'globe' | 'dns' | 'lock' | 'renew' | 'card' | 'user';

const ICONS: Record<IconName, ReactNode> = {
  search: <><circle cx="11" cy="11" r="6.5" /><path d="m16 16 4.5 4.5" /></>,
  naira: <><path d="M7 19V5l10 14V5" /><path d="M4 10h16M4 14h16" /></>,
  bell: <><path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z" /><path d="M10 20.5a2 2 0 0 0 4 0" /></>,
  server: <><rect x="3.5" y="4" width="17" height="7" rx="2" /><rect x="3.5" y="13" width="17" height="7" rx="2" /><path d="M7 7.5h.01M7 16.5h.01M11 7.5h6M11 16.5h6" /></>,
  shield: <><path d="M12 3 4.5 6v6c0 4.5 3.2 7.6 7.5 9 4.3-1.4 7.5-4.5 7.5-9V6z" /><path d="m8.8 12 2.2 2.2 4.2-4.4" /></>,
  cookie: <><circle cx="12" cy="12" r="8.5" /><path d="m6 6 12 12" /></>,
  globe: <><circle cx="12" cy="12" r="8.5" /><path d="M3.5 12h17M12 3.5c-3.5 3.5-3.5 13.5 0 17M12 3.5c3.5 3.5 3.5 13.5 0 17" /></>,
  dns: <><circle cx="12" cy="5" r="2" /><circle cx="5" cy="19" r="2" /><circle cx="19" cy="19" r="2" /><path d="M12 7v5M5 17v-5h14v5" /></>,
  lock: <><rect x="5" y="11" width="14" height="9.5" rx="2" /><path d="M8 11V8a4 4 0 0 1 8 0v3M12 15v2" /></>,
  renew: <><path d="M19.5 12a7.5 7.5 0 0 1-13.4 4.6M4.5 12a7.5 7.5 0 0 1 13.4-4.6" /><path d="M18.5 3.5v4h-4M5.5 20.5v-4h4" /></>,
  card: <><rect x="3" y="5.5" width="18" height="13" rx="2" /><path d="M3 10h18M7 15h3" /></>,
  user: <><circle cx="12" cy="8.5" r="4" /><path d="M4.5 20a7.5 7.5 0 0 1 15 0" /></>,
};

function Icon({ name, size = 26 }: { name: IconName; size?: number }) {
  return (
    <svg viewBox="0 0 24 24" width={size} height={size} aria-hidden="true" focusable="false" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round">
      {ICONS[name]}
    </svg>
  );
}

const FACTS = [
  { icon: 'naira', title: 'Pay in naira or dollars', text: 'With Paystack or Flutterwave' },
  { icon: 'renew', title: 'Renewal price up front', text: 'Shown before you pay' },
  { icon: 'bell', title: 'Four expiry reminders', text: '60, 30, 7 and 1 days before' },
] as const;

/** Only what a customer can do in the portal today. */
const CONTROLS = [
  { icon: 'dns', title: 'Edit your DNS', text: 'Point your name at any website or email service.' },
  { icon: 'shield', title: 'Keep your details private', text: 'WHOIS privacy is chosen for you wherever the extension offers it.' },
  { icon: 'lock', title: 'Lock it against transfers', text: 'Stop your domain from being moved without you.' },
  { icon: 'renew', title: 'Renew automatically', text: 'Turn on auto-renew and stop watching the calendar.' },
] as const;

const STEPS = [
  { title: 'Search your name', text: 'Type a business name and see which endings are free.' },
  { title: 'Check the price', text: 'See the first year and the renewal side by side, then pay.' },
  { title: 'Put it to work', text: 'Connect your website and email from your account.' },
] as const;

const REASONS = [
  { icon: 'naira', title: 'Prices in naira', text: 'Know what a name costs this year and next year before you buy it.' },
  { icon: 'shield', title: 'Two-step sign-in', text: 'Protect your account with an authenticator app. We also email you about sign-ins from a new browser.' },
  { icon: 'card', title: 'Card details stay away', text: 'Paystack or Flutterwave handles your payment. We never see your card number.' },
  { icon: 'cookie', title: 'No tracking cookies', text: 'We set only the cookies needed to sign you in and keep you secure.' },
] as const;

const FAQ = [
  { q: 'Which domain names can I buy?', a: 'Nigerian names such as .ng and .com.ng, and global names such as .com. The prices page lists every extension we sell, with its registration, transfer and renewal price.' },
  { q: 'How do I pay?', a: 'Check out with Paystack or Flutterwave, in naira or dollars. The renewal price is shown before you pay, and your invoices are on your billing page.' },
  { q: 'Can I move my domain to PaxofiCloud?', a: 'Yes, for extensions with a transfer price. Sign in, open My domains and start a transfer. You need the transfer code (also called an EPP or auth code) from your current registrar.' },
  { q: 'What happens before my domain expires?', a: 'We email you 60, 30, 7 and 1 days before the expiry date. You can also turn on auto-renew.' },
  { q: 'How do I protect my account?', a: 'Turn on two-step sign-in from the Security page. You can also see where you are signed in there, and sign out other sessions.' },
] as const;

/** Domain or transfer search. An ending is added only when one is chosen and the name has none. */
function HeroSearch({ priced, onSearch }: { priced: PriceRow[]; onSearch: (name: string) => void }) {
  const [name, setName] = useState('');
  const [ending, setEnding] = useState('');
  const [mode, setMode] = useState<'register' | 'transfer'>('register');

  function submit(event: FormEvent) {
    event.preventDefault();
    const typed = name.trim().toLowerCase();
    onSearch(typed !== '' && ending !== '' && !typed.includes('.') ? `${typed}.${ending}` : typed);
  }

  return (
    <div className="pc-hx-finder">
      <div className="pc-hx-finder__modes" role="group" aria-label="What do you want to do?">
        <button type="button" aria-pressed={mode === 'register'} onClick={() => setMode('register')}>
          Register
        </button>
        <button type="button" aria-pressed={mode === 'transfer'} onClick={() => setMode('transfer')}>
          Transfer
        </button>
      </div>
      {mode === 'register' ? (
        <form onSubmit={submit} role="search" noValidate className="pc-hx-search">
          <label htmlFor="home-search" className="pc-visually-hidden">
            Find your domain
          </label>
          <span className="pc-hx-search__icon">
            <SearchIcon />
          </span>
          <input id="home-search" placeholder="yourbusiness" autoComplete="off" autoCapitalize="none" spellCheck={false} value={name} onChange={(e) => setName(e.target.value)} />
          {priced.length > 0 && (
            <select aria-label="Ending" value={ending} onChange={(e) => setEnding(e.target.value)}>
              <option value="">Any ending</option>
              {priced.map((row) => (
                <option key={row.tld} value={row.tld}>
                  .{row.tld}
                </option>
              ))}
            </select>
          )}
          <button type="submit">Search</button>
        </form>
      ) : (
        <div className="pc-hx-transfer">
          <p>Have your transfer code ready. Your current registrar can give it to you.</p>
          <a href={TRANSFER_PATH} className="pc-hx-btn pc-hx-btn--solid">
            Sign in to transfer
          </a>
        </div>
      )}
      {priced.length > 0 && (
        <ul className="pc-hx-finder__prices" aria-label="Popular extensions">
          {priced.slice(0, 3).map((row) => (
            <li key={row.tld}>
              <a href={extensionSearchPath(row.tld)}>
                <strong>.{row.tld}</strong> {row.register ? ngn(row.register.ngn) : ''}
              </a>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

function DomainCards({ priced, loading }: { priced: PriceRow[]; loading: boolean }) {
  if (loading) {
    return (
      <div className="pc-hx-tlds" aria-hidden="true">
        {[0, 1, 2, 3].map((i) => (
          <span key={i} className="pc-hx-skeleton" />
        ))}
      </div>
    );
  }
  if (priced.length === 0) {
    return (
      <p className="pc-hx-empty">
        <a href="/search">Search for your name</a> to see its price.
      </p>
    );
  }
  return (
    <ul ref={revealItems} className="pc-hx-tlds" aria-label="Featured extensions">
      {priced.slice(0, 8).map((row, i) => (
        <li key={row.tld}>
          <a href={extensionSearchPath(row.tld)} className={`pc-hx-tld${i === 0 ? ' pc-hx-tld--hot' : ''}`}>
            <span className="pc-hx-tld__name">.{row.tld}</span>
            {row.register && (
              <span className="pc-hx-tld__price">
                {ngn(row.register.ngn)} <small>first year</small>
              </span>
            )}
            {row.renew && <span className="pc-hx-tld__renew">Renews at {ngn(row.renew.ngn)} a year</span>}
            <span className="pc-hx-tld__cta">Find a .{row.tld} name</span>
          </a>
        </li>
      ))}
    </ul>
  );
}

function PlanPriceLine({ plan, yearly }: { plan: HomePlan; yearly: boolean }) {
  const price = yearly ? plan.yearly : plan.monthly;
  const unit = yearly ? '/year' : '/month';
  if (!price) return <p className="pc-hx-plan__price">{yearly ? 'Sold monthly' : 'Sold yearly'}</p>;
  return (
    <>
      <p className="pc-hx-plan__price">
        <strong>{ngn(price.firstTerm)}</strong>
        {unit}
      </p>
      {price.renewal !== price.firstTerm && (
        <p className="pc-hx-plan__renew">
          Renews at {ngn(price.renewal)}
          {unit}
        </p>
      )}
    </>
  );
}

/** A plan's description from the catalogue: a checklist when it is a comma-separated list, otherwise a sentence. */
function PlanDetails({ text }: { text: string }) {
  const parts = text.split(/,\s+/).filter((part) => part !== '');
  if (parts.length === 0) return null;
  if (parts.length === 1) return <p className="pc-hx-plan__desc">{text}</p>;
  return (
    <ul className="pc-hx-plan__list">
      {parts.map((part, i) => (
        <li key={i}>
          <CheckIcon />
          <span>{part}</span>
        </li>
      ))}
    </ul>
  );
}

/** Hosting and server plans from the catalogue, monthly or yearly. */
function Plans({ products }: { products: HomeProduct[] }) {
  const [chosen, setChosen] = useState(0);
  const [yearly, setYearly] = useState(false);
  const product = products[Math.min(chosen, products.length - 1)];
  if (!product) {
    return (
      <div className="pc-hx-soon">
        <Icon name="server" size={40} />
        <p>
          Hosting and server plans and prices appear here as soon as they go on sale. <a href="/search">Secure your domain now</a> so it is ready.
        </p>
      </div>
    );
  }
  const hasYearly = product.plans.some((p) => p.yearly !== null);
  const showYearly = yearly && hasYearly;
  return (
    <>
      <div className="pc-hx-switches">
        {products.length > 1 && (
          <div className="pc-hx-tabs" role="group" aria-label="Product">
            {products.map((p, i) => (
              <button key={p.slug} type="button" aria-pressed={p === product} onClick={() => setChosen(i)}>
                {p.name}
              </button>
            ))}
          </div>
        )}
        {hasYearly && (
          <div className="pc-hx-tabs" role="group" aria-label="Billing period">
            <button type="button" aria-pressed={!showYearly} onClick={() => setYearly(false)}>
              Monthly
            </button>
            <button type="button" aria-pressed={showYearly} onClick={() => setYearly(true)}>
              Yearly
            </button>
          </div>
        )}
      </div>
      <ul key={product.slug} ref={revealItems} className="pc-hx-plans" aria-label={`${product.name} plans`}>
        {product.plans.map((plan) => (
          <li key={plan.slug} className="pc-hx-plan">
            <h3>{plan.name}</h3>
            <PlanPriceLine key={showYearly ? 'yearly' : 'monthly'} plan={plan} yearly={showYearly} />
            <a href="/register" className="pc-hx-btn pc-hx-btn--outline" aria-label={`Get started with ${plan.name}`}>
              Get started
            </a>
            <PlanDetails text={plan.description} />
          </li>
        ))}
      </ul>
    </>
  );
}

/** A picture of the domain page in the portal, with an example name. Decorative: the list beside it says the same. */
function DomainPanel() {
  return (
    <div ref={revealScene} className="pc-hx-panel" aria-hidden="true">
      <div className="pc-hx-panel__top">
        <span className="pc-hx-panel__globe">
          <Icon name="globe" />
        </span>
        <span>
          <strong>yourbusiness.ng</strong>
          <small>Example domain</small>
        </span>
        <span className="pc-hx-panel__ok">Active</span>
      </div>
      {(['Auto-renew', 'Transfer lock', 'WHOIS privacy'] as const).map((label) => (
        <div key={label} className="pc-hx-panel__row">
          {label}
          <span className="pc-hx-panel__switch" />
        </div>
      ))}
      <div className="pc-hx-panel__dns">
        <small>DNS records</small>
        <span>
          <b>A</b> @ <i>203.0.113.24</i>
        </span>
        <span>
          <b>CNAME</b> www <i>yourbusiness.ng</i>
        </span>
        <span>
          <b>MX</b> @ <i>mail.yourbusiness.ng</i>
        </span>
      </div>
      <img src={rocketImage} alt="" />
    </div>
  );
}

/**
 * The page visitors see at / (PW-4). A search goes to /search?name=…, where
 * the name is only put into the search box as text (PW-6). Prices come from
 * the public price list and catalogue; when either is unreachable, that part
 * shows no prices rather than made-up ones. Illustrations are self-hosted (PW-1).
 */
export function LandingPage({ onSearch, fetchImpl }: { onSearch: (name: string) => void; fetchImpl?: typeof fetch | undefined }) {
  const [data, setData] = useState<HomeData | null>(null);

  useEffect(() => {
    let active = true;
    void fetchHomeData(fetchImpl).then((next) => {
      if (active) setData(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  const priced = (data?.extensions ?? []).filter((row) => row.register !== null);

  return (
    <PublicLayout current="/" wide>
      <section className="pc-hx-hero" aria-labelledby="home-title">
        <span className="pc-hx-hero__stars" aria-hidden="true" />
        <span className="pc-hx-hero__comet" aria-hidden="true" />
        <img className="pc-hx-hero__planet" src={planetImage} alt="" />
        <img className="pc-hx-hero__ground" src={groundImage} alt="" />
        <img className="pc-hx-hero__astronaut" src={astronautImage} alt="" />
        <div className="pc-hx-hero__inner">
          <h1 id="home-title">Claim your place on the internet</h1>
          <p className="pc-hx-hero__lead">Find a domain for your business, pay in naira and manage it all from one account.</p>
          <HeroSearch priced={priced} onSearch={onSearch} />
        </div>
      </section>

      <div className="pc-hx-factsband">
        <div className="pc-hx-wrap">
          <ul className="pc-hx-facts" aria-label="Good to know">
            {FACTS.map((f) => (
              <li key={f.title}>
                <Icon name={f.icon} size={30} />
                <span>
                  <strong>{f.title}</strong>
                  <small>{f.text}</small>
                </span>
              </li>
            ))}
          </ul>
        </div>
      </div>

      <section className="pc-hx-section" aria-labelledby="home-names">
        <div className="pc-hx-wrap">
          <div className="pc-hx-headrow">
            <h2 id="home-names" className="pc-hx-title">
              Pick the ending that fits
            </h2>
            <a href="/prices" className="pc-hx-link">
              See every extension and price
            </a>
          </div>
          <DomainCards priced={priced} loading={data === null} />
          {priced.length > 0 && <p className="pc-hx-note">Prices are before VAT. Checkout shows the final amount before you pay.</p>}
        </div>
      </section>

      <section className="pc-hx-section pc-hx-section--peach" aria-labelledby="home-manage">
        <div className="pc-hx-wrap pc-hx-split">
          <DomainPanel />
          <div>
            <h2 id="home-manage" className="pc-hx-title">
              Your domain, under your control
            </h2>
            <ul ref={revealItems} className="pc-hx-features">
              {CONTROLS.map((c) => (
                <li key={c.title}>
                  <Icon name={c.icon} size={30} />
                  <div>
                    <h3>{c.title}</h3>
                    <p>{c.text}</p>
                  </div>
                </li>
              ))}
            </ul>
          </div>
        </div>
      </section>

      <section className="pc-hx-section" aria-labelledby="home-steps">
        <div className="pc-hx-wrap">
          <h2 id="home-steps" className="pc-hx-title pc-hx-title--center">
            From idea to online in three steps
          </h2>
          <ol ref={revealItems} className="pc-hx-steps">
            {STEPS.map((s) => (
              <li key={s.title}>
                <h3>{s.title}</h3>
                <p>{s.text}</p>
              </li>
            ))}
          </ol>
        </div>
      </section>

      <section className="pc-hx-section pc-hx-section--peach" id="plans" aria-labelledby="home-plans">
        <div className="pc-hx-wrap">
          <h2 id="home-plans" className="pc-hx-title pc-hx-title--center">
            Hosting and cloud servers
          </h2>
          {data !== null && <Plans products={data.products} />}
        </div>
      </section>

      <section className="pc-hx-section" aria-labelledby="home-why">
        <div className="pc-hx-wrap">
          <h2 id="home-why" className="pc-hx-title pc-hx-title--center">
            Why PaxofiCloud
          </h2>
          <ul ref={revealItems} className="pc-hx-reasons">
            {REASONS.map((r) => (
              <li key={r.title}>
                <span className="pc-hx-reasons__icon">
                  <Icon name={r.icon} size={30} />
                </span>
                <h3>{r.title}</h3>
                <p>{r.text}</p>
              </li>
            ))}
          </ul>
        </div>
      </section>

      <section className="pc-hx-section pc-hx-section--flush" id="faq" aria-labelledby="home-faq">
        <div className="pc-hx-wrap pc-hx-faqgrid">
          <div>
            <h2 id="home-faq" className="pc-hx-title">
              Frequently asked questions
            </h2>
            <p className="pc-hx-lead">The things people ask before buying their first domain.</p>
          </div>
          <div className="pc-hx-faq">
            {FAQ.map((item, i) => (
              <details key={item.q} open={i === 0}>
                <summary>{item.q}</summary>
                <p>{item.a}</p>
              </details>
            ))}
          </div>
        </div>
      </section>

      <section className="pc-hx-section pc-hx-section--flush" aria-labelledby="home-cta">
        <div className="pc-hx-wrap">
          <div ref={reveal} className="pc-hx-cta">
            <div>
              <h2 id="home-cta">Is your name still free?</h2>
              <p>Check it now. Creating an account is free, and you only pay when you buy something.</p>
              <div className="pc-hx-cta__actions">
                <a href="/search" className="pc-hx-btn pc-hx-btn--solid">
                  Find my domain
                </a>
                <a href="/register" className="pc-hx-btn pc-hx-btn--ghost">
                  Create account
                </a>
              </div>
            </div>
            <img src={rocketImage} alt="" loading="lazy" />
          </div>
        </div>
      </section>
    </PublicLayout>
  );
}
