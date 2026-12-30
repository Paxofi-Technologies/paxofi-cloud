# Threat Model — Public website (landing, search, prices, legal pages)

| | |
|---|---|
| Epics | Domains-first launch, item B (public website) |
| Method | STRIDE per element of the data-flow diagram |
| Requirements | SEC-004 (security headers), SEC-012 (no calls to hosts that are not allow-listed), NFR accessibility (WCAG 2.2 AA) |
| Standard | OWASP ASVS 5.0, Level 2 |
| Status | Written **before** its code (19 Dec 2026). Builds on THREAT-MODEL-IDENTITY.md (§6.11 portal sign-in redirect, §6.12 Turnstile and CSP, §6.19 admin host separation) and THREAT-MODEL-DOMAIN-SEARCH.md (the public search and price API, its limits and bot checks). |

## 1. Scope

Before launch, people who are not signed in need somewhere to land. This model covers:

- **Landing page** at `/` for visitors. Signed-in customers still get their dashboard there.
- **Domain search** for visitors at `/search`.
- **Price list** of domain extensions at `/prices`.
- **Legal pages:**
  - Terms of Service: `/legal/terms`
  - Privacy Policy: `/legal/privacy`
  - Acceptable Use Policy: `/legal/acceptable-use`
  - Refund Policy: `/legal/refunds`
  - Cookie Policy: `/legal/cookies`
- **Cookie notice.**
- **`/.well-known/security.txt`** (RFC 9116), and a `robots.txt`.

Sign-up (`/register`) already exists. It now links to the Terms and the Privacy Policy.

Out of scope:
- Marketing analytics, chat widgets, newsletters and any other third-party script. None is added. PW-3 says what a later addition must do first.
- Phishing copies of the site on other domains. Cloudflare and registrar abuse reporting cover these; there is nothing to build here.

## 2. Assets

| Asset | Why it matters |
|---|---|
| Customer sessions | A public page must never show portal data, or start a portal call that could, before the session check answers |
| Integrity of the pages | Injected script on a public page can phish credentials on our own origin |
| Honest legal text | A policy that promises something the platform does not do, or a draft that looks final, is a legal and trust risk |
| Prices shown | A visitor must never be shown a price that checkout will not honour without saying so |
| The security contact | Researchers need a working private channel; a wrong one loses reports |

## 3. Data flow and trust boundaries

```
Visitor browser ──HTTPS (Cloudflare)──▶ nginx (customer host)
   │  GET /, /search, /prices, /legal/*        ─▶ static SPA build (index.html + hashed assets), web security headers
   │  GET /.well-known/security.txt, /robots.txt ─▶ static text files
   │  GET /api/v1/domains/search, /domains/prices, POST|GET /domains/check ─▶ php (existing public routes, DS limits)
   │  GET /api/v1/auth/session (only at /)    ─▶ php (existing; 401 for visitors)
   └─ cookie notice dismissal ─▶ the visitor's own localStorage (one fixed key, value "1")
```

Boundaries:
1. The browser and everything in the URL are untrusted.
2. The public API routes are the existing ones. This change adds no endpoint, no parameter and no server code.

## 4. Design decisions

| ID | Decision |
|---|---|
| PW-1 | **Same build, same host.** The public pages are routes in the customer single-page app. They are served by the same nginx location with the same security headers (SEC-004). The CSP is unchanged: same-origin scripts, styles, fonts and images only, plus Turnstile on forms. There is no new host or origin, and no inline script or style. |
| PW-2 | **No new server surface.** Search and prices call only the existing public routes `GET /api/v1/domains/search`, `GET /api/v1/domains/prices` and the registrar confirmation `POST`/`GET /api/v1/domains/check`, with their existing limits, bot checks and output rules (domain search threat model). No endpoint, parameter or setting is added. |
| PW-3 | **Only strictly necessary cookies.** The site sets no analytics, advertising or tracking cookies or storage, and loads no third-party content apart from Turnstile on forms. The cookies in use are the `__Host-` session, device, second-step and staff cookies already defined in the identity threat model. Under the NDPA and GDPR these are needed for a service the visitor asked for, so no consent is needed. The page shows a notice that says so and links to the Cookie Policy, which lists every cookie by name, purpose and lifetime. **Rule:** a non-essential cookie or storage item needs this model updated first, plus an opt-in that is off by default and is asked before anything is set. A visitor's dismissal of the notice is kept under one fixed `localStorage` key with the value `1`, and is never sent to the server. |
| PW-4 | **Visitors never see portal data.** At `/`, the app asks the existing session endpoint first. While it waits, a neutral loading state is shown. Only a confirmed session shows the dashboard. A 401 shows the landing page and no other portal call is made. Every other public path renders without asking for the session at all. |
| PW-5 | **Text only, never HTML.** Legal pages and the landing page are React components with literal text. No Markdown is turned into HTML, and nothing uses `dangerouslySetInnerHTML` (lint already forbids it). The search box value goes only to the existing API, as a query parameter that `URLSearchParams` encodes. Results are rendered as text. |
| PW-6 | **Sign-up hand-off without open redirects.** Buttons on the public pages go only to fixed same-origin paths: `/register`, `/sign-in` and `/search`. The sign-in return path stays limited to the exact portal paths in `returnPath` (identity §6.11). A name typed on the landing page goes to `/search?name=…`. `URLSearchParams` builds that path, so it is always same-origin. On arrival the name, at most 253 characters, is only placed into the search box as text and sent to the search API. |
| PW-7 | **Prices are indicative and say so.** The price list and the search results show the API's integer minor-unit amounts, formatted without floating-point arithmetic. They are labelled as prices for the first year, before VAT, with checkout showing the final amount. No price is computed in the browser. |
| PW-8 | **Legal drafts are marked.** Until counsel approves the text (launch plan section E), every legal page shows a visible "Draft: under legal review" notice. A single flag, `LEGAL_TEXT_APPROVED`, removes it, and turning it on needs the CEO's recorded approval in the pull request. Each page shows its version, which matches `TERMS_VERSION` for the Terms and the Privacy Policy, so the version a customer accepts at sign-up is the one on the page. The texts describe only what the platform does today. Payment gateways, registrars, email providers and Cloudflare are named as processors. No account IDs, internal figures or margins are named. Company registration details are not hard-coded: the text points to the seller details on every invoice, which staff maintain. |
| PW-9 | **security.txt.** This is a static file. `Contact` is the repository's GitHub private vulnerability reporting URL, the same channel as `SECURITY.md`. It also has `Expires` (at most one year ahead), `Preferred-Languages: en`, `Policy` (the URL of `SECURITY.md`) and `Canonical`. A unit test parses the file and fails once `Expires` is less than 30 days away, so it is renewed before it lapses. nginx serves exactly `/.well-known/security.txt` as `text/plain`. Every other dot path stays denied. |
| PW-10 | **External links.** The only links to other origins are the security contact and policy in security.txt, and the search page's existing ICANN Lookup link for a taken name. Links that open a new tab use `rel="noopener noreferrer"`. |
| PW-11 | **Accessibility.** Public pages use the design-system components and tokens (WCAG 2.2 AA contrast is tested). They have one `h1` per page, a skip link, labelled landmarks and visible focus. |
| PW-12 | **Pages for search engines (SRS WEB-003).** The build writes one HTML file for each public page from the same `index.html`, with that page's title, description, canonical address and preview tags, plus `sitemap.xml`. Everything written is constant text from the repository, escaped; nothing comes from a request, a customer or the API. The home page also carries one schema.org data block (`application/ld+json`), which browsers do not run, so the CSP is unchanged; it holds no price. Nginx serves these files from a fixed list of paths, never from a general "add .html" rule, which would serve the staff console's page at `/admin` on the customer host. `robots.txt` allows only the three public API answers the pages need (session check, catalogue, prices); the rest of the API and the portal stay out. It is a request to search engines, not a protection. |

## 5. Threats (STRIDE)

| ID | STRIDE | Threat | Mitigation | Evidence |
|---|---|---|---|---|
| PW-T1 | T/E | Script injected into a public page (via the search box, the URL or legal text) phishes credentials on our origin | PW-5: text-only rendering and lint ban; PW-1: unchanged strict CSP with no inline script and same-origin sources only | Page tests that render hostile input as text; lint; header tests |
| PW-T2 | I | A visitor sees a flash of portal data, or a portal call runs without a session | PW-4: a confirmed session is needed before the dashboard renders; a 401 shows the landing page with no further calls | `App.test.tsx` (visitor at `/` sees the landing page and makes only the session call) |
| PW-T3 | S | A public button is turned into an open redirect to a look-alike site | PW-6: fixed same-origin targets; `returnPath` accepts exact portal paths only | `App.test.tsx`, public page tests |
| PW-T4 | I | A tracking cookie or third-party script is added silently and breaks the cookie promise | PW-3 rule; PW-1: the CSP blocks third-party script hosts by default, so adding one needs a reviewed header change | Header file review; Cookie Policy test that lists exactly the cookies defined in code |
| PW-T5 | R | A customer disputes which terms they accepted | PW-8: the page version matches `TERMS_VERSION`, which sign-up already records with the time of acceptance | Legal page test (version shown); identity store |
| PW-T6 | I | Draft legal text is taken as final, or promises something the platform does not do | PW-8: a visible draft notice until counsel approves; the texts describe only current behaviour | Legal page tests (draft notice shown while the flag is off) |
| PW-T7 | T | A visitor is shown a price that checkout does not honour | PW-7: API amounts only, labelled indicative; checkout is authoritative (commerce threat model) | Price list and search tests |
| PW-T8 | D | Public search is used to flood the registrars or lookups | PW-2: the existing public routes keep their rate limits and bot checks (domain search threat model); nothing new is exposed | Existing search tests |
| PW-T9 | I | security.txt expires or names the wrong channel, so a report is lost | PW-9: the same channel as SECURITY.md; a test fails 30 days before `Expires` | `securityTxt.test.ts` |
| PW-T10 | I | The nginx exception for `/.well-known/security.txt` exposes other dot files | PW-9: an exact-match location for that one path; the `/\.` deny stays for everything else | nginx config review; production smoke test |
| PW-T11 | I | A page file rule serves the staff console's page on the customer host | PW-12: Nginx names each page; the admin locations are unchanged | `seo.test.ts`; smoke test (`/admin` serves the customer app) |
| PW-T12 | D | Search engines are kept from an answer a page needs and list the site as unreachable | PW-12: the needed answers are allowed and tested | `seo.test.ts` |

## 6. Residual risks

| ID | Risk | Why accepted |
|---|---|---|
| PW-R1 | ~~Legal texts are drafts until counsel reviews them~~ | Closed 19 Dec 2026: the CEO confirmed counsel's approval of version 2026-12-19 and authorised publishing it; `LEGAL_TEXT_APPROVED` is on. Later changes need a new version and approval (PW-8). |
| PW-R2 | Cloudflare may set its own strictly necessary cookies (bot management, Turnstile) that our code does not control | They are security cookies set by our CDN. The Cookie Policy names them as Cloudflare's, with their purpose. |
| PW-R3 | security.txt points to GitHub rather than a security email address | It is the channel SECURITY.md already uses. A dedicated mailbox is a CEO decision and can be added as a second `Contact` line. |
| PW-R4 | The site is served from the app host (`cloud.paxofi.com`), not a separate marketing host | This is one origin with one CSP and no extra attack surface. Moving it later is a deploy change only. |

## 7. Review log

| Date | Change | By |
|---|---|---|
| 2026-12-19 | Baseline, written before code (launch plan item B) | Claude (security engineering) |
| 2026-12-19 | PW-R1 closed: counsel's approval of the legal texts confirmed by the CEO; draft notice removed | Claude (security engineering) |
| 2026-12-22 | Version 2026-12-22: Privacy Policy section 5, registrant details sent outside Nigeria (provisioning PV-356). Draft notice back on until counsel approves it and the CEO records that approval | Claude (security engineering) |
| 2026-12-23 | Counsel's approval of version 2026-12-22 confirmed by the CEO in chat (recorded on PR #305); draft notice removed | Claude (security engineering) |
| 2026-12-26 | Version 2026-12-26: Privacy Policy section 5, the customer's agreement, ICANN and data escrow, United Kingdom for DomainNameAPI (provisioning PV-384). Draft notice back on until counsel approves it and the CEO records that approval | Claude (security engineering) |
| 2026-12-26 | Counsel's approval of version 2026-12-26 confirmed by the CEO in chat and recorded on the pull request; draft notice removed | Claude (security engineering) |
| 2026-12-26 | Version 2026-12-27: web hosting in the Terms of Service (section 4) and the Refund Policy (hosting HO-58), written at the CEO's direction. Not reviewed by a lawyer. Draft notice back on until counsel approves it and the CEO records that approval | Claude (security engineering) |
| 2026-12-29 | Version 2026-12-27 also covers getting ended hosting back (HO-85) and account credit (TF-10). The lawyer's approval confirmed by the CEO in chat and recorded on the pull request; draft notice removed | Claude (security engineering) |
| 2026-12-30 | Version 2026-12-30: support messages in Privacy Policy section 2 (THREAT-MODEL-SUPPORT.md). The CEO confirmed in chat that the lawyer gave approval in advance for the changes the launch needs, and authorised publishing it; that approval came before this sentence was written | Claude (security engineering) |
| 2026-12-30 | PW-12: titles, addresses, previews, sitemap and structured data for search engines; robots.txt no longer hides what the home page needs | Claude (security engineering) |
| 2026-12-30 | The CEO confirmed in chat that the lawyer has since approved the support sentence of version 2026-12-30 itself | Claude (security engineering) |
