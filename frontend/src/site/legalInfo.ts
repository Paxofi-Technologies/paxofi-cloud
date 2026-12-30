/**
 * Public website legal settings (THREAT-MODEL-PUBLIC-WEBSITE.md PW-8).
 *
 * LEGAL_TEXT_APPROVED is true only once counsel has approved the texts and the
 * CEO has recorded that approval on the pull request that turns it on. While it
 * is false every legal page says it is a draft.
 *
 * 19 Dec 2026: the CEO confirmed that counsel approves the texts of version
 * 2026-12-19 and authorised publishing them as final (recorded on PR #288).
 * Any change to a legal text needs a new version and a new approval.
 *
 * 23 Dec 2026: version 2026-12-22 adds Privacy Policy section 5 (registrant
 * details sent outside Nigeria; provisioning PV-356). The CEO confirmed in
 * chat that counsel approves it (recorded on PR #305).
 *
 * 26 Dec 2026: version 2026-12-26 changes Privacy Policy section 5: the
 * customer's agreement to the sharing, ICANN and data escrow, and the United
 * Kingdom for DomainNameAPI (provisioning PV-384). The CEO confirmed in chat the
 * same day that counsel approves it (recorded on its pull request).
 *
 * Version 2026-12-27: web hosting in the Terms (section 4) and the Refund Policy
 * (hosting HO-58), getting ended hosting back (HO-85) and account credit
 * (TF-10). The CEO confirmed in chat on 29 Dec 2026 that the lawyer approves it
 * (recorded on its pull request).
 *
 * 30 Dec 2026: version 2026-12-30 adds support messages to Privacy Policy
 * section 2 (THREAT-MODEL-SUPPORT.md). The CEO confirmed in chat that counsel
 * gave approval in advance for the changes the launch needs, and authorised
 * publishing it.
 */
export const LEGAL_TEXT_APPROVED = true;

/**
 * The version of the Terms of Service and Privacy Policy. It must equal the
 * server's TERMS_VERSION default (config/identity.php), which sign-up records
 * with the time of acceptance (PW-T5); legalInfo.test.ts checks this.
 */
export const LEGAL_VERSION = '2026-12-30';

/** The five legal pages, by path. */
export const LEGAL_PAGES = [
  { path: '/legal/terms', title: 'Terms of Service' },
  { path: '/legal/privacy', title: 'Privacy Policy' },
  { path: '/legal/acceptable-use', title: 'Acceptable Use Policy' },
  { path: '/legal/refunds', title: 'Refund Policy' },
  { path: '/legal/cookies', title: 'Cookie Policy' },
] as const;

export type LegalPath = (typeof LEGAL_PAGES)[number]['path'];

export function isLegalPath(path: string): path is LegalPath {
  return LEGAL_PAGES.some((p) => p.path === path);
}

/**
 * Every cookie the platform sets, for the Cookie Policy (PW-3). The names
 * match the server's cookie classes; legalInfo.test.ts checks that each one
 * is defined in src/Http and that nothing else is.
 */
export const COOKIES = [
  {
    name: '__Host-pc_sid',
    purpose: 'Keeps you signed in to the customer portal.',
    lifetime: 'Until you close your browser or sign out',
  },
  {
    name: '__Host-pc_dev',
    purpose: 'Recognises a browser you have used before, so we can warn you by email about a sign-in from a new one. It never skips a security check.',
    lifetime: '400 days',
  },
  {
    name: '__Host-pc_mfa',
    purpose: 'Links the two steps of signing in when you use two-step verification.',
    lifetime: '5 minutes',
  },
  {
    name: '__Host-pc_staff',
    purpose: 'Keeps PaxofiCloud staff signed in to the staff console. Customers never receive it.',
    lifetime: 'Until the browser is closed or the staff member signs out',
  },
  {
    name: '__Host-pc_staff_step',
    purpose: 'Links the steps of a staff sign-in. Customers never receive it.',
    lifetime: 'A few minutes',
  },
] as const;

/** The one browser storage item the site uses (PW-3): the cookie notice dismissal. */
export const COOKIE_NOTICE_KEY = 'pc-cookie-notice';
