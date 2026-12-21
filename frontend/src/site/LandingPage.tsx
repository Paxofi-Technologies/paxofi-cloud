import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { SearchIcon } from '../components/icons';
import { formatMoney } from '../lib/money';
import { PublicLayout } from './PublicLayout';
import { extensionSearchPath, fetchHomeData, lowestDomain, lowestMonthly, type HomeData, type HomePlan, type HomeProduct } from './homeData';
import rocketImage from './images/hero-rocket.svg';
import globeImage from './images/domain-globe.svg';
import serverImage from './images/server-cloud.svg';

const ngn = (minor: number) => formatMoney({ minor, currency: 'NGN' });

/** Where "Transfer" sends a visitor: moving a domain in happens from My domains, after signing in. */
const TRANSFER_PATH = `/sign-in?next=${encodeURIComponent('/my-domains')}`;

type IconName = 'search' | 'naira' | 'bell' | 'server' | 'root' | 'snapshot' | 'shield' | 'cookie' | 'globe' | 'cloud' | 'card' | 'user';

/** Line icons drawn in the accent colour. */
function Icon({ name, size = 28 }: { name: IconName; size?: number }) {
  const paths: Record<IconName, ReactNode> = {
    search: <><circle cx="11" cy="11" r="6.5" /><path d="m16 16 4.5 4.5" /></>,
    naira: <><path d="M7 19V5l10 14V5" /><path d="M4 10h16M4 14h16" /></>,
    bell: <><path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z" /><path d="M10 20.5a2 2 0 0 0 4 0" /></>,
    server: <><rect x="3.5" y="4" width="17" height="7" rx="2" /><rect x="3.5" y="13" width="17" height="7" rx="2" /><path d="M7 7.5h.01M7 16.5h.01M11 7.5h6M11 16.5h6" /></>,
    root: <><path d="m5 8 4 4-4 4" /><path d="M12 16h7" /></>,
    snapshot: <><path d="M4 8h3l2-2.5h6L17 8h3v11H4z" /><circle cx="12" cy="13" r="3.5" /></>,
    shield: <><path d="M12 3 4.5 6v6c0 4.5 3.2 7.6 7.5 9 4.3-1.4 7.5-4.5 7.5-9V6z" /><path d="m8.8 12 2.2 2.2 4.2-4.4" /></>,
    cookie: <><circle cx="12" cy="12" r="8.5" /><path d="M5 5l14 14" /></>,
    globe: <><circle cx="12" cy="12" r="8.5" /><path d="M3.5 12h17M12 3.5c-3 3-3 14 0 17M12 3.5c3 3 3 14 0 17" /></>,
    cloud: <><path d="M7 18h10.5a4 4 0 0 0 .5-8 6 6 0 0 0-11.5 1.5A3.3 3.3 0 0 0 7 18z" /></>,
    card: <><rect x="3" y="5.5" width="18" height="13" rx="2" /><path d="M3 10h18M7 15h3" /></>,
    user: <><circle cx="12" cy="8.5" r="4" /><path d="M4.5 20a7.5 7.5 0 0 1 15 0" /></>,
  };
  return (
    <svg viewBox="0 0 24 24" width={size} height={size} aria-hidden="true" focusable="false" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round">
      {paths[name]}
    </svg>
  );
}

const DOMAIN_POINTS = [
  { icon: 'search', title: 'Live name search', text: 'Every .ng and .com.ng name is checked live with the registry before you pay.' },
  { icon: 'naira', title: 'Clear naira prices', text: 'The renewal price sits next to the first-year price, every time.' },
  { icon: 'bell', title: 'Reminders before expiry', text: 'We email you well before a domain lapses, so your website and email never go dark.' },
] as const;

const SERVER_POINTS = [
  { icon: 'root', title: 'Full root access', text: 'Your own cloud server with Ubuntu or Debian, ready in minutes.' },
  { icon: 'snapshot', title: 'Resize, rebuild and snapshot', text: 'Change your server from your account at any time, without a support ticket.' },
  { icon: 'naira', title: 'A fixed monthly price', text: 'Pay in naira or dollars. No surprise bandwidth or usage bills.' },
] as const;

const REASONS = [
  { icon: 'naira', title: 'Naira prices', text: 'Pay in naira or dollars with Paystack or Flutterwave.' },
  { icon: 'shield', title: 'Secure by default', text: 'Two-step verification on every account, and an email when someone signs in from a new browser.' },
  { icon: 'bell', title: 'Renewal reminders', text: 'We tell you well before a domain or service lapses.' },
  { icon: 'cookie', title: 'No tracking cookies', text: 'What you do in your account stays in your account.' },
] as const;

const FAQ = [
  { q: 'Which domain names can I buy?', a: 'Nigerian names such as .ng and .com.ng, and global names such as .com, .net and .africa. The prices page lists every extension we sell, with its registration, transfer and renewal price.' },
  { q: 'How do I pay?', a: 'Check out with Paystack or Flutterwave, in naira or dollars. The renewal price is shown before you pay, and every payment appears on your billing page.' },
  { q: 'Can I move my domain to PaxofiCloud?', a: 'Yes. Sign in, open My domains and choose Transfer in. You need the transfer code (EPP or auth code) from your current registrar.' },
  { q: 'What happens before my domain expires?', a: 'We email you reminders well before the expiry date, so you have time to renew and keep your website and email running.' },
  { q: 'How is my account kept secure?', a: 'Two-step verification is on for every account, we email you when someone signs in from a new browser, and rebuilding or deleting a server needs a fresh two-step check.' },
] as const;

function PlanPriceLine({ plan, yearly }: { plan: HomePlan; yearly: boolean }) {
  const price = yearly ? plan.yearly : plan.monthly;
  const unit = yearly ? '/ yr' : '/ mo';
  if (!price) return <p className="pc-hx-plan__price">{yearly ? 'Sold monthly' : 'Sold yearly'}</p>;
  return (
    <>
      {price.renewal !== price.firstTerm && (
        <p className="pc-hx-plan__renew">
          Renews at {ngn(price.renewal)}
          {unit}
        </p>
      )}
      <p className="pc-hx-plan__price">
        <strong>{ngn(price.firstTerm)}</strong> {unit}
      </p>
    </>
  );
}

/** "Choose your plan": hosting and server plans from the catalogue, monthly or yearly. */
function Plans({ products }: { products: HomeProduct[] }) {
  const [chosen, setChosen] = useState(0);
  const [yearly, setYearly] = useState(false);
  const product = products[Math.min(chosen, products.length - 1)];
  if (!product) {
    return (
      <p className="pc-hx-empty">
        Hosting and server plans and prices appear here as soon as they go on sale. <a href="/register">Create an account</a> to be ready.
      </p>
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
          <div className="pc-hx-tabs pc-hx-tabs--outline" role="group" aria-label="Billing period">
            <button type="button" aria-pressed={!showYearly} onClick={() => setYearly(false)}>
              Monthly
            </button>
            <button type="button" aria-pressed={showYearly} onClick={() => setYearly(true)}>
              Yearly
            </button>
          </div>
        )}
      </div>
      <ul className="pc-hx-plans" aria-label={`${product.name} plans`}>
        {product.plans.map((plan, i) => (
          <li key={plan.slug} className={`pc-hx-plan${i === 1 ? ' pc-hx-plan--featured' : ''}`}>
            {i === 1 && <span className="pc-hx-plan__badge">Most chosen</span>}
            <span className="pc-hx-plan__icon">
              <Icon name={product.kind === 'vps' ? (i % 2 ? 'cloud' : 'server') : i % 2 ? 'globe' : 'server'} size={44} />
            </span>
            <h3>{plan.name}</h3>
            <PlanPriceLine plan={plan} yearly={showYearly} />
            <a href="/register" className={`pc-hx-btn ${i === 1 ? 'pc-hx-btn--solid' : 'pc-hx-btn--outline'}`}>
              Get started
            </a>
            {plan.description !== '' && <p className="pc-hx-plan__desc">{plan.description}</p>}
          </li>
        ))}
      </ul>
    </>
  );
}

function Feature({ icon, title, text }: { icon: IconName; title: string; text: string }) {
  return (
    <li className="pc-hx-feature">
      <span className="pc-hx-feature__icon">
        <Icon name={icon} />
      </span>
      <div>
        <h3>{title}</h3>
        <p>{text}</p>
      </div>
    </li>
  );
}

/**
 * The page visitors see at / (PW-4). A search goes to /search?name=…, where
 * the name is only put into the search box as text (PW-6). Prices come from
 * the public price list and catalogue; when either is unreachable, that part
 * shows no prices rather than made-up ones. Illustrations are self-hosted (PW-1).
 */
export function LandingPage({ onSearch, fetchImpl }: { onSearch: (name: string) => void; fetchImpl?: typeof fetch | undefined }) {
  const [name, setName] = useState('');
  const [mode, setMode] = useState<'register' | 'transfer'>('register');
  const [showcase, setShowcase] = useState<'domains' | 'hosting' | 'vps'>('domains');
  const [data, setData] = useState<HomeData>({ extensions: [], products: [] });

  useEffect(() => {
    let active = true;
    void fetchHomeData(fetchImpl).then((next) => {
      if (active) setData(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  function submit(event: FormEvent) {
    event.preventDefault();
    if (mode === 'transfer') {
      window.location.assign(TRANSFER_PATH);
      return;
    }
    onSearch(name.trim().toLowerCase());
  }

  const { extensions, products } = data;
  const priced = extensions.filter((row) => row.register !== null);
  const sold = products.filter((p) => p.kind === 'hosting' || p.kind === 'vps');
  const hostingFrom = lowestMonthly(products, 'hosting');
  const vpsFrom = lowestMonthly(products, 'vps');

  return (
    <PublicLayout current="/" wide>
      <section className="pc-hx-hero" aria-labelledby="home-title">
        <span className="pc-hx-hero__stars" aria-hidden="true" />
        <span className="pc-hx-hero__planet" aria-hidden="true" />
        <span className="pc-hx-hero__moon" aria-hidden="true" />
        <img className="pc-hx-hero__rocket" src={rocketImage} alt="" />
        <div className="pc-hx-hero__inner">
          <h1 id="home-title">Fast and reliable hosting</h1>
          <p className="pc-hx-hero__lead">Domains, hosting and cloud servers from one Nigerian account, with clear naira prices.</p>
          <div className="pc-hx-hero__modes" role="group" aria-label="What do you want to do?">
            <button type="button" aria-pressed={mode === 'register'} onClick={() => setMode('register')}>
              Register
            </button>
            <button type="button" aria-pressed={mode === 'transfer'} onClick={() => setMode('transfer')}>
              Transfer
            </button>
          </div>
          <form onSubmit={submit} role="search" noValidate className="pc-hx-search">
            <label htmlFor="home-search" className="pc-visually-hidden">
              {mode === 'register' ? 'Find your domain' : 'Domain to transfer'}
            </label>
            <span className="pc-hx-search__icon">
              <SearchIcon />
            </span>
            <input
              id="home-search"
              placeholder={mode === 'register' ? 'Enter your domain name, e.g. yourbusiness.ng' : 'Enter the domain you want to move'}
              autoComplete="off"
              spellCheck={false}
              value={name}
              onChange={(e) => setName(e.target.value)}
            />
            <button type="submit">{mode === 'register' ? 'Search' : 'Transfer'}</button>
          </form>
          {priced.length > 0 && (
            <ul className="pc-hx-hero__prices" aria-label="Popular extensions">
              {priced.slice(0, 3).map((row) => (
                <li key={row.tld}>
                  <a href={extensionSearchPath(row.tld)}>
                    <strong>.{row.tld}</strong> only {row.register ? ngn(row.register.ngn) : ''}
                  </a>
                </li>
              ))}
            </ul>
          )}
        </div>
      </section>

      <section className="pc-hx-section" aria-labelledby="home-names">
        <div className="pc-hx-wrap">
          <h2 id="home-names" className="pc-hx-title">
            Register a domain and access
            <br /> everything you need
          </h2>
          <div className="pc-hx-tabs pc-hx-tabs--center" role="group" aria-label="Show">
            <button type="button" aria-pressed={showcase === 'domains'} onClick={() => setShowcase('domains')}>
              Domains
            </button>
            <button type="button" aria-pressed={showcase === 'hosting'} onClick={() => setShowcase('hosting')}>
              Hosting
            </button>
            <button type="button" aria-pressed={showcase === 'vps'} onClick={() => setShowcase('vps')}>
              Cloud servers
            </button>
          </div>
          {showcase === 'domains' &&
            (priced.length > 0 ? (
              <ul className="pc-hx-tlds" aria-label="Featured extensions">
                {priced.slice(0, 8).map((row, i) => (
                  <li key={row.tld}>
                    <a href={extensionSearchPath(row.tld)} className={`pc-hx-tld${i === 1 || i === 5 ? ' pc-hx-tld--hot' : ''}`}>
                      <span className="pc-hx-tld__name">.{row.tld}</span>
                      <span className="pc-hx-tld__text">{row.renew ? `Renews ${ngn(row.renew.ngn)} a year` : 'Your name, your place online'}</span>
                      {row.register && (
                        <span className="pc-hx-tld__price">
                          {ngn(row.register.ngn)}
                          <small>/yr</small>
                        </span>
                      )}
                      <span className="pc-hx-tld__cta">Get offer →</span>
                    </a>
                  </li>
                ))}
              </ul>
            ) : (
              <p className="pc-hx-empty">
                <a href="/search">Search for your name</a> to see its price.
              </p>
            ))}
          {showcase !== 'domains' && (
            <div className="pc-hx-showcase">
              <img src={showcase === 'vps' ? serverImage : globeImage} alt="" loading="lazy" />
              <div>
                <h3>{showcase === 'vps' ? 'Your own cloud server' : 'Web and WordPress hosting'}</h3>
                <p>
                  {showcase === 'vps'
                    ? 'Full root access, resize and snapshots from your account, and a fixed monthly price.'
                    : 'A home for your website and business email, on the same account as your domain.'}
                </p>
                {(showcase === 'vps' ? vpsFrom : hostingFrom) !== null && (
                  <p className="pc-hx-showcase__from">
                    From <strong>{ngn((showcase === 'vps' ? vpsFrom : hostingFrom) ?? 0)}</strong> / mo
                  </p>
                )}
                <a href="#plans" className="pc-hx-btn pc-hx-btn--solid">
                  See plans
                </a>
              </div>
            </div>
          )}
          <p className="pc-hx-center">
            <a href="/prices" className="pc-hx-link">
              See every extension and price →
            </a>
          </p>
        </div>
      </section>

      <section className="pc-hx-section pc-hx-section--flush" id="plans" aria-labelledby="home-plans">
        <div className="pc-hx-wrap">
          <h2 id="home-plans" className="pc-hx-title">
            Choose your plan
          </h2>
          <Plans products={sold} />
        </div>
      </section>

      <section className="pc-hx-section pc-hx-section--peach" aria-labelledby="home-find">
        <div className="pc-hx-wrap pc-hx-split">
          <img src={globeImage} alt="" loading="lazy" className="pc-hx-split__art" />
          <div>
            <h2 id="home-find" className="pc-hx-title pc-hx-title--left">
              Find and buy a domain
            </h2>
            <p className="pc-hx-lead">
              The right name is the first step to a business people can find. Search it, see the price in naira and own it in minutes.
              {lowestDomain(extensions) !== null && <> Names start from {ngn(lowestDomain(extensions) ?? 0)} a year.</>}
            </p>
            <ul className="pc-hx-features">
              {DOMAIN_POINTS.map((p) => (
                <Feature key={p.title} {...p} />
              ))}
            </ul>
          </div>
        </div>
      </section>

      <section className="pc-hx-section" id="servers" aria-labelledby="home-servers">
        <div className="pc-hx-wrap pc-hx-split pc-hx-split--reverse">
          <div>
            <h2 id="home-servers" className="pc-hx-title pc-hx-title--left">
              Cloud servers, ready in minutes
            </h2>
            <ul className="pc-hx-features">
              {SERVER_POINTS.map((p) => (
                <Feature key={p.title} {...p} />
              ))}
            </ul>
          </div>
          <div className="pc-hx-split__card">
            <img src={serverImage} alt="" loading="lazy" />
          </div>
        </div>
      </section>

      <section className="pc-hx-section pc-hx-section--peach" aria-labelledby="home-why">
        <div className="pc-hx-wrap">
          <h2 id="home-why" className="pc-hx-title">
            Why PaxofiCloud
          </h2>
          <ul className="pc-hx-reasons">
            {REASONS.map((r, i) => (
              <li key={r.title} className={i === 1 ? 'pc-hx-reason pc-hx-reason--hot' : 'pc-hx-reason'}>
                <span className="pc-hx-reason__icon">
                  <Icon name={r.icon} size={30} />
                </span>
                <h3>{r.title}</h3>
                <p>{r.text}</p>
              </li>
            ))}
          </ul>
        </div>
      </section>

      <section className="pc-hx-section" id="faq" aria-labelledby="home-faq">
        <div className="pc-hx-wrap pc-hx-wrap--narrow">
          <h2 id="home-faq" className="pc-hx-title">
            Frequently asked questions
          </h2>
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

      <section className="pc-hx-section pc-hx-section--flush" aria-label="Get started">
        <div className="pc-hx-wrap">
          <ul className="pc-hx-help">
            <li>
              <a href="/search">
                <Icon name="search" size={34} />
                <span>
                  <strong>Find a domain</strong>
                  <small>Check any name live and see its price before you pay.</small>
                </span>
              </a>
            </li>
            <li>
              <a href="/prices">
                <Icon name="card" size={34} />
                <span>
                  <strong>See every price</strong>
                  <small>Registration, transfer and renewal prices for every extension.</small>
                </span>
              </a>
            </li>
            <li>
              <a href="/register">
                <Icon name="user" size={34} />
                <span>
                  <strong>Create an account</strong>
                  <small>Takes a minute. You only pay when you buy something.</small>
                </span>
              </a>
            </li>
          </ul>
        </div>
      </section>
    </PublicLayout>
  );
}
