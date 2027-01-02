import { useEffect } from 'react';
import { LEGAL_PAGES } from '../site/legalInfo';

const SITE = 'PaxofiCloud';

export interface PageInfo {
  /** What the tab, the history and a search result call the page; the site name is added. */
  title: string;
  /** One or two sentences for search results. */
  description: string;
}

/** The same words as the description in index.html, which previews read without running scripts. */
export const SITE_DESCRIPTION = 'Register .ng, .com.ng, .com and other domain names, pay in naira or dollars, and manage them all from one account.';

/** The home page's title: the words people search for, then our name. */
export const HOME_TITLE = 'Domain names and web hosting in Nigeria | PaxofiCloud';

const PAGES: Readonly<Record<string, PageInfo>> = {
  '/search': { title: 'Find your domain', description: 'Search .ng, .com.ng, .com and more, and see the first-year price of every name before you order.' },
  '/prices': { title: 'Domain prices', description: 'Registration, renewal and transfer prices of every domain extension we sell, in naira and dollars.' },
  '/report-abuse': { title: 'Report abuse', description: 'Tell us about a fake website, harmful software, spam or other abuse that uses a domain or hosting from PaxofiCloud.' },
  '/register': { title: 'Create your account', description: SITE_DESCRIPTION },
  '/sign-in': { title: 'Sign in', description: SITE_DESCRIPTION },
  '/reset-password': { title: 'Reset your password', description: SITE_DESCRIPTION },
  '/verify-email': { title: 'Confirm your email address', description: SITE_DESCRIPTION },
  '/confirm-email-change': { title: 'Confirm your new sign-in email', description: SITE_DESCRIPTION },
  '/revert-email-change': { title: 'Undo the change of sign-in email', description: SITE_DESCRIPTION },
  '/cancel-mfa-reset': { title: 'Keep two-step verification on', description: SITE_DESCRIPTION },
};

/** The words for a page chosen by its address, or null when the portal chooses them. */
export function pageInfo(path: string): PageInfo | null {
  const legal = LEGAL_PAGES.find((page) => page.path === path);
  if (legal) return { title: legal.title, description: `The ${legal.title} of ${SITE}, a service of Paxofi Technologies.` };
  return Object.hasOwn(PAGES, path) ? (PAGES[path] ?? null) : null;
}

/** Names the page in the browser tab (WCAG 2.4.2) and for search engines. Null leaves both as they are. */
export function usePageInfo(info: PageInfo | null): void {
  const title = info === null ? null : info.title === '' ? HOME_TITLE : `${info.title} | ${SITE}`;
  const description = info?.description;
  useEffect(() => {
    if (title === null) return;
    document.title = title;
    document.querySelector('meta[name="description"]')?.setAttribute('content', description ?? '');
  }, [title, description]);
}
