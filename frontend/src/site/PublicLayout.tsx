import { useState, type ReactNode } from 'react';
import { Logo } from '../components';
import { COOKIE_NOTICE_KEY, LEGAL_PAGES } from './legalInfo';

/** Navigation for visitors. Every link is a fixed same-origin path (PW-6). */
const NAV = [
  { href: '/search', label: 'Find a domain' },
  { href: '/prices', label: 'Prices' },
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

/** The header, footer and cookie notice around every public page (PW-11). */
export function PublicLayout({ current, children }: { current?: string; children: ReactNode }) {
  return (
    <div className="pc-site">
      <a className="pc-skip-link" href="#main">
        Skip to content
      </a>
      <header className="pc-site__header">
        <a href="/" className="pc-site__home" aria-label="PaxofiCloud home">
          <Logo />
        </a>
        <nav aria-label="Main" className="pc-site__nav">
          {NAV.map((item) => (
            <a key={item.href} href={item.href} aria-current={current === item.href ? 'page' : undefined}>
              {item.label}
            </a>
          ))}
          <a href="/sign-in">Sign in</a>
          <a href="/register" className="pc-button pc-button--primary pc-button--sm">
            Create account
          </a>
        </nav>
      </header>
      <main id="main" className="pc-site__main" tabIndex={-1}>
        {children}
      </main>
      <footer className="pc-site__footer">
        <nav aria-label="Legal">
          <ul>
            {LEGAL_PAGES.map((page) => (
              <li key={page.path}>
                <a href={page.path} aria-current={current === page.path ? 'page' : undefined}>
                  {page.title}
                </a>
              </li>
            ))}
            <li>
              <a href="/.well-known/security.txt">Report a security issue</a>
            </li>
          </ul>
        </nav>
        <p className="pc-small">© PaxofiCloud, a Paxofi Technologies service.</p>
      </footer>
      <CookieNotice />
    </div>
  );
}
