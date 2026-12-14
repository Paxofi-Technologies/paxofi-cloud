# ADR-004: Public website stack (React + Vite, pre-rendered), not Next.js

- **Status:** Accepted. CEO decision, 14 Dec 2026, on Claude's recommendation.
- **Scope:** The public marketing website, Sprint 10 (SRS WEB-001…007, NFR-008, SEC-016, CMP-001, CMP-003). It replaces "Next.js" wherever the roadmap or the FE-01 and FE-02 ClickUp epics name it.
- **Date:** 2026-12-14

## Context

The roadmap (5 Oct 2026) planned a Next.js marketing site for Sprint 10. Since then the whole frontend has been built as **React 19 + TypeScript + Vite**. That covers the customer portal (`index.html`), the staff console (`admin.html`), the design-system tokens built by `scripts/build-tokens.mjs`, the components and price formatting. In production, Nginx serves the static build from `/app/web` and PHP serves the API. Nothing in production runs Node.

The website has to:

- rank in search, so every page needs real HTML;
- show live prices;
- hand off to domain search;
- host a knowledge base and the legal pages;
- show cookie consent;
- serve `security.txt`.

## Options

| Option | Search-ready HTML | Shares the existing design system | New production runtime | Notes |
|---|---|---|---|---|
| Next.js (SSR / ISR) | Yes | Only by copying or packaging the components | **Yes: a Node server** | A second app, build and deploy. Node must be patched and monitored, and adds attack surface for the pentest. ISR and image optimisation are not needed at our page count. |
| Static-site framework (for example Astro) | Yes | Partly (React islands) | No | Another framework and build to learn and maintain |
| **React + Vite, pre-rendered at build** | **Yes** | **Yes, the same code** | **No** | Uses React 19's own `react-dom/static` pre-render API in a build script. No new framework. |

## Decision

Build the public website in the **existing React + Vite frontend** as a third entry point. Each page is **pre-rendered to static HTML at build time** and served by the existing Nginx.

1. **Pre-rendering:** a build script (`frontend/scripts/prerender.mjs`) renders each website route with `react-dom/static` into its own `.html` file, with title, description, canonical URL, Open Graph tags and JSON-LD in the HTML. The page then hydrates so it is interactive. It also writes `sitemap.xml` and `robots.txt`.
2. **One design system:** the website imports the same tokens and components as the portal. A change to the design system shows up everywhere.
3. **Live prices:** prices from the public price API (`/api/v1/domains/prices` and the catalogue) are written into the HTML at build time, so search engines and first paint see real numbers. The browser then refreshes them from the same API on load, so customers always see current prices. The deploy pipeline rebuilds the site daily and whenever staff publish a price change.
4. **Domain search hand-off:** the search box links into the portal's existing domain search with the query in the URL. There is no second search implementation.
5. **Knowledge base and legal pages:** written in Markdown in the repository and rendered at build time. Legal texts come only from counsel-reviewed versions (CMP-001). Only public content goes in the repository: no plans, IDs, internal prices or secrets.
6. **Security:** the same strict Content Security Policy and security headers as the portal. No third-party scripts before cookie consent (CMP-003). `/.well-known/security.txt` is served as a static file (SEC-016).
7. **Hosting:** Nginx serves the website on `paxoficloud.com`. The portal and admin hosts stay as they are, and no Node process runs in production.

## Consequences

- **Fewer moving parts:** one frontend toolchain, one dependency tree for Dependabot and Dependency Review, and no new server runtime to harden, monitor or include in the pentest scope.
- **Speed:** static HTML from Nginx behind Cloudflare is as fast as or faster than server rendering, which helps NFR-008.
- **Trade-off:** pages are rebuilt rather than re-rendered on demand. With tens of pages and a daily or price-change rebuild, that is acceptable. If the site ever grows to thousands of pages that change constantly, revisit this decision (Next.js or Astro).
- **Plan changes:** the Sprint 10 entry in the roadmap and the FE-01 and FE-02 epics in ClickUp should read "React + Vite, pre-rendered (ADR-004)" instead of Next.js. Sprint 10's scope and dates do not change.
- **Threat model:** before Sprint 10 code, the website gets a short threat-model section covering CSP, the consent gate, the build-time price fetch, and no secrets in the build.
