import { useEffect, useState, type FormEvent } from 'react';
import { SearchIcon } from '../components/icons';
import { formatMoney } from '../lib/money';
import { PublicLayout } from './PublicLayout';
import { extensionSearchPath, fetchHomeData, lowestDomain, lowestMonthly, type HomeData, type HomeProduct } from './homeData';
import heroImage from './images/hero-datacentre.webp';
import earthImage from './images/domains-earth.webp';
import racksImage from './images/servers-racks.webp';
import laptopImage from './images/hosting-laptop.webp';
import phoneImage from './images/transfer-phone.webp';
import padlockImage from './images/security-padlock.webp';
import teamImage from './images/team.webp';
import cablesImage from './images/cables.webp';

const ngn = (minor: number) => formatMoney({ minor, currency: 'NGN' });

/** Words the extension slider cycles through; the first is repeated so the loop is seamless. */
const SLIDER = ['.ng', '.com.ng', '.com', '.africa', '.ng'] as const;

const REASONS = [
  { mark: '₦', title: 'Naira prices, no surprises', text: 'Pay in naira or dollars. The renewal price sits next to the first-year price, every time.' },
  { mark: '2FA', title: 'Secure by default', text: 'Two-step verification on every account, and an email when someone signs in from a new browser.' },
  { mark: '!', title: 'Reminders before expiry', text: 'We tell you well before a domain or service lapses, so your website and email never go dark.' },
  { mark: '0', title: 'No tracking cookies', text: 'We don’t follow you around the web. What you do in your account stays in your account.' },
] as const;

const STEPS = [
  { image: phoneImage, alt: 'Searching for a name on a phone and a laptop', title: 'Search your name', text: 'Type your business name. We check .ng and .com.ng names live with the registry.' },
  { image: teamImage, alt: 'A team working together at their laptops', title: 'Pay in naira', text: 'Check out with Paystack or Flutterwave. The renewal price is shown before you pay.' },
  { image: laptopImage, alt: 'A laptop on a desk showing code', title: 'Go live', text: 'Point the domain at your website, or add hosting and a server from the same account.' },
] as const;

function FromPrice({ minor, unit }: { minor: number | null; unit: string }) {
  if (minor === null) return null;
  return (
    <span className="pc-home-tile__price">
      From <strong>{ngn(minor)}</strong>
      {unit}
    </span>
  );
}

function Check() {
  return (
    <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false" className="pc-home-check">
      <path d="m5 12 5 5 9-10" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/** The server plans from the catalogue, one tab per VPS product when there are several. */
function ServerPlans({ products }: { products: HomeProduct[] }) {
  const servers = products.filter((p) => p.kind === 'vps');
  const [chosen, setChosen] = useState(0);
  const product = servers[Math.min(chosen, servers.length - 1)];
  if (!product) {
    return (
      <p className="pc-home-servers__empty">
        Server plans and prices appear here as soon as they go on sale. <a href="/register">Create an account</a> to be ready.
      </p>
    );
  }
  return (
    <>
      {servers.length > 1 && (
        <div className="pc-home-servers__tabs" role="group" aria-label="Server type">
          {servers.map((s, i) => (
            <button key={s.slug} type="button" aria-pressed={s === product} onClick={() => setChosen(i)}>
              {s.name}
            </button>
          ))}
        </div>
      )}
      <ul className="pc-home-plans" aria-label={`${product.name} plans`}>
        {product.plans.map((plan, i) => (
          <li key={plan.slug} className={`pc-home-plan${i === 1 ? ' pc-home-plan--featured' : ''}`}>
            {i === 1 && <span className="pc-home-plan__badge">Most chosen</span>}
            <h3>{plan.name}</h3>
            {plan.description !== '' && <p className="pc-home-plan__desc">{plan.description}</p>}
            {plan.monthly ? (
              <p className="pc-home-plan__price">
                <strong>{ngn(plan.monthly.firstTerm)}</strong>/month
                {plan.monthly.renewal !== plan.monthly.firstTerm && <span>Renews at {ngn(plan.monthly.renewal)}/month</span>}
              </p>
            ) : (
              <p className="pc-home-plan__price">Sold yearly</p>
            )}
            <a href="/register" className="pc-home-plan__cta">
              Choose {plan.name}
            </a>
          </li>
        ))}
      </ul>
    </>
  );
}

/**
 * The page visitors see at / (PW-4). A search goes to /search?name=…, where
 * the name is only put into the search box as text (PW-6). Prices come from
 * the public price list and catalogue; when either is unreachable, that part
 * shows no prices rather than made-up ones. Photos are self-hosted (PW-1).
 */
export function LandingPage({ onSearch, fetchImpl }: { onSearch: (name: string) => void; fetchImpl?: typeof fetch | undefined }) {
  const [name, setName] = useState('');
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
    onSearch(name.trim().toLowerCase());
  }

  const { extensions, products } = data;
  const ticker = extensions.filter((row) => row.register !== null);

  return (
    <PublicLayout current="/" wide>
      <section className="pc-home-hero" aria-labelledby="home-title">
        <img className="pc-home-hero__photo" src={heroImage} alt="" />
        <div className="pc-home-hero__inner">
          <div className="pc-home-hero__copy">
            <p className="pc-home-pill">
              <span className="pc-home-pulse" aria-hidden="true" />
              .ng and .com.ng checked live with the registry
            </p>
            <h1 id="home-title">
              Put your business online. <span className="pc-home-gradient">Keep it running.</span>
            </h1>
            <p className="pc-home-hero__lead">
              Domains, hosting and cloud servers from one Nigerian account, with clear naira prices and renewals shown before you pay.
            </p>
            <form onSubmit={submit} role="search" noValidate className="pc-home-search">
              <label htmlFor="home-search" className="pc-visually-hidden">
                Find your domain
              </label>
              <input
                id="home-search"
                placeholder="Find your name, e.g. yourbusiness.ng"
                autoComplete="off"
                spellCheck={false}
                value={name}
                onChange={(e) => setName(e.target.value)}
              />
              <button type="submit">
                <SearchIcon />
                Search
              </button>
            </form>
          </div>
          <div className="pc-home-hero__cards" aria-hidden="true">
            <div className="pc-home-float pc-home-float--a">
              <span className="pc-home-float__icon pc-home-float__icon--ok">
                <Check />
              </span>
              <span>
                <strong>yourbusiness.ng</strong>
                <small>Available</small>
              </span>
            </div>
            <div className="pc-home-float pc-home-float--b">
              <span className="pc-home-float__row">
                <span>shop-server-01</span>
                <span className="pc-home-float__live">● Running</span>
              </span>
              <svg viewBox="0 0 264 60" width="100%" height="60" focusable="false">
                <path d="M0 46 L24 40 L48 44 L72 30 L96 34 L120 20 L144 26 L168 14 L192 22 L216 10 L240 16 L264 6 L264 60 L0 60Z" fill="rgba(0,191,166,.15)" />
                <path d="M0 46 L24 40 L48 44 L72 30 L96 34 L120 20 L144 26 L168 14 L192 22 L216 10 L240 16 L264 6" fill="none" stroke="#5EEAD4" strokeWidth="2.5" />
              </svg>
              <span className="pc-home-float__row">
                <span>2 vCPU · 4 GB</span>
                <span>CPU 34%</span>
              </span>
            </div>
            <div className="pc-home-float pc-home-float--c">
              <span className="pc-home-float__icon">
                <svg viewBox="0 0 24 24" width="22" height="22" focusable="false">
                  <path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z" fill="none" stroke="currentColor" strokeWidth="2" />
                  <path d="m9 12 2 2 4-4" fill="none" stroke="currentColor" strokeWidth="2" />
                </svg>
              </span>
              <span>
                <strong>Two-step is on</strong>
                <small>New sign-in alert sent</small>
              </span>
            </div>
          </div>
        </div>
        {ticker.length > 0 && (
          <div className="pc-home-ticker">
            <ul aria-label="Popular extensions">
              {ticker.map((row) => (
                <li key={row.tld}>
                  <a href={extensionSearchPath(row.tld)}>
                    <strong>.{row.tld}</strong> from <span>{row.register ? ngn(row.register.ngn) : ''}</span>
                  </a>
                </li>
              ))}
            </ul>
            <ul aria-hidden="true">
              {ticker.map((row) => (
                <li key={row.tld}>
                  <strong>.{row.tld}</strong> from <span>{row.register ? ngn(row.register.ngn) : ''}</span>
                </li>
              ))}
            </ul>
          </div>
        )}
      </section>

      <section className="pc-home-section" aria-labelledby="home-names">
        <div className="pc-home-wrap">
          <div className="pc-home-head pc-home-head--center">
            <p className="pc-home-eyebrow">Domains</p>
            <h2 id="home-names">
              Own your name with{' '}
              <span className="pc-home-slider" aria-hidden="true">
                <span>
                  {SLIDER.map((word, i) => (
                    <span key={i}>{word}</span>
                  ))}
                </span>
              </span>
              <span className="pc-visually-hidden">.ng, .com.ng, .com or .africa</span>
            </h2>
          </div>
          {extensions.length > 0 && (
            <ul className="pc-home-tlds" aria-label="Featured extensions">
              {extensions.slice(0, 6).map((row) => (
                <li key={row.tld}>
                  <a href={extensionSearchPath(row.tld)} className="pc-home-tld">
                    <span className="pc-home-tld__name">.{row.tld}</span>
                    {row.register && (
                      <span className="pc-home-tld__price">
                        {ngn(row.register.ngn)}
                        <small>/yr</small>
                      </span>
                    )}
                    {row.renew && <span className="pc-home-tld__renew">Renews {ngn(row.renew.ngn)}</span>}
                  </a>
                </li>
              ))}
            </ul>
          )}
          <p className="pc-home-center">
            <a href="/prices" className="pc-home-link">
              See every extension and price →
            </a>
          </p>
        </div>
      </section>

      <section className="pc-home-section pc-home-section--tight" aria-labelledby="home-products">
        <div className="pc-home-wrap">
          <div className="pc-home-head">
            <p className="pc-home-eyebrow">Products</p>
            <h2 id="home-products">Everything a business needs online</h2>
          </div>
          <div className="pc-home-bento">
            <a href="/search" className="pc-home-tile pc-home-tile--big">
              <img src={earthImage} alt="" />
              <span className="pc-home-tile__kicker">Domains</span>
              <strong className="pc-home-tile__title">.ng, .com.ng, .com and many more</strong>
              <span className="pc-home-tile__text">Every .ng name checked live with the registry before you pay, with DNS and renewal reminders included.</span>
              <FromPrice minor={lowestDomain(extensions)} unit="/yr" />
            </a>
            <a href="#servers" className="pc-home-tile pc-home-tile--wide">
              <img src={racksImage} alt="" />
              <span className="pc-home-tile__kicker">Cloud servers</span>
              <strong className="pc-home-tile__title">Your own server, ready in minutes</strong>
              <FromPrice minor={lowestMonthly(products, 'vps')} unit="/mo" />
            </a>
            <a href="/register" className="pc-home-tile">
              <img src={laptopImage} alt="" />
              <span className="pc-home-tile__kicker">Hosting</span>
              <strong className="pc-home-tile__title">Web and WordPress</strong>
              <FromPrice minor={lowestMonthly(products, 'hosting')} unit="/mo" />
            </a>
            <a href="#security" className="pc-home-tile">
              <img src={padlockImage} alt="" />
              <span className="pc-home-tile__kicker">Security</span>
              <strong className="pc-home-tile__title">Locked down by default</strong>
            </a>
          </div>
          <div className="pc-home-invoice">
            <div>
              <h3>One account. One invoice.</h3>
              <p>Domains, hosting and servers on the same dashboard, paid in naira or dollars with Paystack or Flutterwave.</p>
            </div>
            <ul aria-label="Payment providers">
              <li>Paystack</li>
              <li>Flutterwave</li>
            </ul>
          </div>
        </div>
      </section>

      <section className="pc-home-section pc-home-section--subtle" aria-labelledby="home-steps">
        <div className="pc-home-wrap">
          <div className="pc-home-head pc-home-head--center">
            <p className="pc-home-eyebrow">How it works</p>
            <h2 id="home-steps">From idea to online in minutes</h2>
          </div>
          <ol className="pc-home-steps">
            {STEPS.map((step) => (
              <li key={step.title}>
                <img src={step.image} alt={step.alt} loading="lazy" />
                <div>
                  <h3>{step.title}</h3>
                  <p>{step.text}</p>
                </div>
              </li>
            ))}
          </ol>
        </div>
      </section>

      <section className="pc-home-servers" id="servers" aria-labelledby="home-servers">
        <img className="pc-home-servers__photo" src={cablesImage} alt="" loading="lazy" />
        <div className="pc-home-wrap">
          <div className="pc-home-servers__top">
            <div>
              <p className="pc-home-eyebrow pc-home-eyebrow--teal">Cloud servers</p>
              <h2 id="home-servers">Servers that are ready in minutes</h2>
              <p className="pc-home-servers__lead">Full root access and a fixed monthly price in naira. Resize, rebuild or take a snapshot from your account at any time.</p>
            </div>
            <div className="pc-home-terminal" aria-hidden="true">
              <div className="pc-home-terminal__dots">
                <span />
                <span />
                <span />
              </div>
              <p>
                <b>$</b> ssh root@203.0.113.24
              </p>
              <p className="pc-home-terminal__dim">Welcome to Ubuntu 24.04 LTS</p>
              <p>
                <b>root@shop-01:~#</b> apt install nginx
              </p>
              <p className="pc-home-terminal__dim">Setting up nginx… done</p>
              <p>
                <b>root@shop-01:~#</b> systemctl status nginx
              </p>
              <p>
                <i>● active (running)</i>
                <span className="pc-home-terminal__caret" />
              </p>
            </div>
          </div>
          <ServerPlans products={products} />
        </div>
      </section>

      <section className="pc-home-section" aria-labelledby="home-why">
        <div className="pc-home-wrap pc-home-why">
          <div className="pc-home-why__photo">
            <img src={teamImage} alt="A team working together at their laptops" loading="lazy" />
            <p className="pc-home-float pc-home-float--note" aria-hidden="true">
              <strong>Renewal reminder sent</strong>
              <small>yourbusiness.ng renews in 30 days</small>
            </p>
          </div>
          <div>
            <p className="pc-home-eyebrow">Why PaxofiCloud</p>
            <h2 id="home-why">Built for how Nigerian businesses buy</h2>
            <ul className="pc-home-reasons">
              {REASONS.map((r) => (
                <li key={r.title}>
                  <span aria-hidden="true">{r.mark}</span>
                  <div>
                    <h3>{r.title}</h3>
                    <p>{r.text}</p>
                  </div>
                </li>
              ))}
            </ul>
          </div>
        </div>
      </section>

      <section className="pc-home-security" id="security" aria-labelledby="home-security">
        <img className="pc-home-security__photo" src={padlockImage} alt="" loading="lazy" />
        <div className="pc-home-wrap">
          <p className="pc-home-eyebrow pc-home-eyebrow--teal">Security</p>
          <h2 id="home-security">Locked down from the first sign-in</h2>
          <ul>
            <li>
              <Check />
              Two-step verification on every account
            </li>
            <li>
              <Check />
              An email when someone signs in from a new browser
            </li>
            <li>
              <Check />
              Rebuilding or deleting a server needs a fresh two-step check
            </li>
            <li>
              <Check />
              No advertising or tracking cookies
            </li>
          </ul>
        </div>
      </section>

      <section className="pc-home-section" aria-labelledby="home-cta">
        <div className="pc-home-wrap">
          <div className="pc-home-cta">
            <img src={earthImage} alt="" loading="lazy" />
            <div>
              <h2 id="home-cta">Ready when you are</h2>
              <p>Create your account in a minute. You only pay when you buy something.</p>
            </div>
            <div className="pc-home-cta__actions">
              <a href="/register" className="pc-home-cta__primary">
                Create account
              </a>
              <a href="/prices" className="pc-home-cta__secondary">
                See prices
              </a>
            </div>
          </div>
        </div>
      </section>
    </PublicLayout>
  );
}
