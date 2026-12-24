import type { ReactNode } from 'react';
import astronautImage from '../site/images/hero-astronaut.svg';
import { Logo } from './Logo';

/** The two-column layout shared by sign-in, sign-up and verification screens, in the public site's look. */
export function AuthLayout({ children }: { children: ReactNode }) {
  return (
    <div className="pc-auth pc-auth--public">
      <div className="pc-auth__panel">
        <a href="/" className="pc-auth__home" aria-label="PaxofiCloud home">
          <Logo />
        </a>
        {children}
      </div>
      <div className="pc-auth__aside" aria-hidden="true">
        <div className="pc-auth__aside-inner">
          <p className="pc-auth__headline">Your domains, looked after in one place.</p>
          <ul className="pc-auth__points">
            <li>.ng, .com.ng, .com and more</li>
            <li>Pay in naira or US dollars</li>
            <li>Email reminders before a domain expires</li>
            <li>Two-step sign-in when you turn it on</li>
          </ul>
        </div>
        <img className="pc-auth__art" src={astronautImage} alt="" width="420" height="520" />
      </div>
    </div>
  );
}
