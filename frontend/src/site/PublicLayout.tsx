import { useState, type ReactNode } from 'react';
import { Logo } from '../components';
import { COOKIE_NOTICE_KEY, LEGAL_PAGES } from './legalInfo';

/** Navigation for visitors. Every link is a fixed same-origin path (PW-6). */
const NAV = [
  { href: '/search', label: 'Domains' },
  { href: '/prices', label: 'Prices' },
  { href: '/#plans', label: 'Hosting and servers' },
  { href: '/#faq', label: 'Help' },
] as const;

function noticeDismissed(): boolean {
  try {
    return window.localStorage.getItem(COOKIE_NOTICE_KEY) === '1';
  } catch {
    return false;
  }
}

/**
 * PW-3: we set only strictly necessary cookies, so this is a notice, not a
 * consent choice. Its dismissal is kept in this browser only, never sent.
 */
export function CookieNotice() {
  const [shown, setShown] = useState(() => !noticeDismissed());
  if (!shown) return null;
  function dismiss() {
    try {
      window.localStorage.setItem(COOKIE_NOTICE_KEY, '1');
    } catch {
      // Storage blocked: hide it for this visit only.
    }
    setShown(false);
  }
  return (
    <section className="pc-cookie-notice" aria-label="Cookies">
      <p>
        We use only the cookies needed to sign you in and keep your account secure. No advertising or tracking cookies.{' '}
        <a href="/legal/cookies">Cookie Policy</a>
      </p>
      <button type="button" className="pc-button pc-button--secondary pc-button--sm" onClick={dismiss}>
        OK
      </button>
    </section>
  );
}

/** The navy band with the title of an inner public page. */
export function PageHero({ title, children }: { title: string; children?: ReactNode }) {
  return (
    <div className="pc-pagehero">
      <div className="pc-pagehero__inner">
        <h1>{title}</h1>
        {children}
      </div>
    </div>
  );
}

/** The header, footer and cookie notice around every public page (PW-11). `wide` lets the homepage run edge to edge. */
export function PublicLayout({ current, wide = false, children }: { current?: string; wide?: boolean; children: ReactNode }) {
  const [menuOpen, setMenuOpen] = useState(false);
  return (
    <div className="pc-site">
      <a className="pc-skip-link" href="#main">
        Skip to content
      </a>
      <div className="pc-site__topbar">
        <p>
          See the first-year and renewal price of every domain. <a href="/prices">View prices</a>
        </p>
      </div>
      <header className="pc-site__header">
        <div className="pc-site__bar">
          <a href="/" className="pc-site__home" aria-label="PaxofiCloud home">
            <Logo />
          </a>
          <button type="button" className="pc-site__toggle" aria-expanded={menuOpen} aria-controls="site-menu" onClick={() => setMenuOpen((open) => !open)}>
            <svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round">
              {menuOpen ? <path d="m6 6 12 12M18 6 6 18" /> : <path d="M4 7h16M4 12h16M4 17h16" />}
            </svg>
            Menu
          </button>
          <div id="site-menu" className={`pc-site__menu${menuOpen ? ' pc-site__menu--open' : ''}`}>
            <nav aria-label="Main" className="pc-site__nav">
              {NAV.map((item) => (
                <a key={item.href} href={item.href} aria-current={current === item.href ? 'page' : undefined} onClick={() => setMenuOpen(false)}>
                  {item.label}
                </a>
              ))}
            </nav>
            <div className="pc-site__actions">
              <a href="/sign-in" className="pc-site__signin">
                Sign in
              </a>
              <a href="/register" className="pc-site__signup">
                Create account
              </a>
            </div>
          </div>
        </div>
      </header>
      <main id="main" className={wide ? 'pc-site__main pc-site__main--wide' : 'pc-site__main'} tabIndex={-1}>
        {children}
      </main>
      <footer className="pc-site__footer">
        <div className="pc-site__footer-grid">
          <div>
            <Logo />
            <p>Domains, hosting and cloud servers for Nigerian businesses.</p>
            <ul className="pc-site__pay" aria-label="Payment providers">
              <li>Paystack</li>
              <li>Flutterwave</li>
            </ul>
          </div>
          <nav aria-label="Products">
            <h2>Products</h2>
            <ul>
              <li>
                <a href="/search">Find a domain</a>
              </li>
              <li>
                <a href="/prices">Domain prices</a>
              </li>
              <li>
                <a href="/#plans">Hosting and servers</a>
              </li>
            </ul>
          </nav>
          <nav aria-label="Account">
            <h2>Account</h2>
            <ul>
              <li>
                <a href="/sign-in">Sign in</a>
              </li>
              <li>
                <a href="/register">Create account</a>
              </li>
            </ul>
          </nav>
          <nav aria-label="Legal">
            <h2>Legal</h2>
            <ul>
              {LEGAL_PAGES.map((page) => (
                <li key={page.path}>
                  <a href={page.path} aria-current={current === page.path ? 'page' : undefined}>
                    {page.title}
                  </a>
                </li>
              ))}
              <li>
                {/* THREAT-MODEL-PROVISIONING.md PV-334: one published abuse contact, monitored by staff. */}
                <a href="mailto:abuse@paxofi.com">Report abuse</a>
              </li>
              <li>
                <a href="/.well-known/security.txt">Report a security issue</a>
              </li>
            </ul>
          </nav>
        </div>
        <p className="pc-site__copyright">© PaxofiCloud, a Paxofi Technologies service.</p>
      </footer>
      <CookieNotice />
    </div>
  );
}
