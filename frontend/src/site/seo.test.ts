import { describe, expect, it } from 'vitest';
import HTML from '../../index.html?raw';
import robots from '../../public/robots.txt?raw';
import securityTxt from '../../public/.well-known/security.txt?raw';
import nginx from '../../../docker/production/nginx.conf?raw';
import production from '../../../deploy/production/compose.yaml?raw';
import { FAQ } from './faq';
import { INDEXED_PATHS, PAGE_FILES, pageHtml, SITE_URL, sitemap } from './seo';

/** THREAT-MODEL-PUBLIC-WEBSITE.md PW-12, SRS WEB-003. */

const page = (path: string) => new DOMParser().parseFromString(pageHtml(HTML, path), 'text/html');
const content = (doc: Document, selector: string) => doc.querySelector(selector)?.getAttribute('content');

/** robots.txt as search engines read it (RFC 9309): the longest matching rule wins, and Allow wins a tie. */
function allowed(path: string): boolean {
  let best = { length: -1, allow: true };
  for (const line of robots.split('\n')) {
    const rule = /^(Allow|Disallow): (\/\S*)$/.exec(line);
    if (rule === null) continue;
    const [, kind, value = ''] = rule;
    const matches = value.endsWith('$') ? path === value.slice(0, -1) : path.startsWith(value);
    if (matches && (value.length > best.length || (value.length === best.length && kind === 'Allow'))) best = { length: value.length, allow: kind === 'Allow' };
  }
  return best.allow;
}

describe('pages for search engines (PW-12)', () => {
  it('gives every page its own title, description and address, with the preview in the same words', () => {
    const all = ['/', ...PAGE_FILES];
    const titles = all.map((path) => {
      const doc = page(path);
      expect(doc.querySelectorAll('link[rel="canonical"]')).toHaveLength(1);
      expect(doc.querySelector('link[rel="canonical"]')?.getAttribute('href')).toBe(`${SITE_URL}${path}`);
      expect(content(doc, 'meta[property="og:url"]')).toBe(`${SITE_URL}${path}`);
      expect(content(doc, 'meta[property="og:title"]')).toBe(doc.title);
      expect(content(doc, 'meta[property="og:description"]')).toBe(content(doc, 'meta[name="description"]'));
      expect(content(doc, 'meta[property="og:image"]')).toBe(`${SITE_URL}/share.png`);
      expect(doc.getElementById('root')).not.toBeNull();
      return doc.title;
    });
    expect(new Set(titles).size).toBe(all.length);
  });

  it('keeps only the sign-in page out of search results', () => {
    for (const path of ['/', ...PAGE_FILES]) expect(content(page(path), 'meta[name="robots"]')).toBe(path === '/sign-in' ? 'noindex' : undefined);
  });

  it('describes the company and the questions shown on the home page, and no price', () => {
    const block = page('/').querySelector('script[type="application/ld+json"]')?.textContent ?? '';
    const data = JSON.parse(block) as { '@graph': { '@type': string; mainEntity?: { name: string }[] }[] };
    expect(data['@graph'].map((node) => node['@type'])).toEqual(['Organization', 'WebSite', 'FAQPage']);
    expect(data['@graph'][2]?.mainEntity?.map((question) => question.name)).toEqual(FAQ.map(({ q }) => q));
    expect(block).not.toMatch(/₦|price"/i);
    expect(block).not.toContain('<');
    expect(page('/prices').querySelector('script[type="application/ld+json"]')).toBeNull();
  });

  it('fails the build when index.html lost a tag or a page has no words', () => {
    expect(() => pageHtml(HTML.replace(/<title>.*<\/title>/, ''), '/')).toThrow();
    expect(() => pageHtml(HTML, '/billing')).toThrow();
  });

  it('lists exactly the pages people should find in the sitemap', () => {
    const listed = [...sitemap().matchAll(/<loc>([^<]+)<\/loc>/g)].map(([, url]) => url);
    expect(listed).toEqual(INDEXED_PATHS.map((path) => `${SITE_URL}${path}`));
    expect(robots).toContain(`Sitemap: ${SITE_URL}/sitemap.xml`);
  });

  it('lets search engines read what the public pages need, and nothing else of the API or the portal', () => {
    // Without the session answer the home page only says it cannot reach us, and that is what Google would show.
    for (const path of [...INDEXED_PATHS, '/api/v1/auth/session', '/api/v1/catalogue', '/api/v1/domains/prices', '/api/v1/domains/prices?page=1', '/assets/index-abc.js', '/sitemap.xml']) expect([path, allowed(path)]).toEqual([path, true]);
    for (const path of ['/api/v1/auth/sessions', '/api/v1/domains/search?name=a', '/api/v1/account/billing', '/billing', '/checkout', '/dns', '/my-domains', '/my-hosting', '/notifications', '/security']) expect([path, allowed(path)]).toEqual([path, false]);
  });

  it('is served by Nginx for exactly these pages, never the staff console', () => {
    const pattern = /location ~ (\^\/\(search.*\$) \{/.exec(nginx)?.[1];
    const served = new RegExp(pattern ?? '(?!)');
    for (const path of PAGE_FILES) expect([path, served.test(path)]).toEqual([path, true]);
    for (const path of ['/', '/admin', '/index', '/legal/other', '/legal/terms/x', '/billing']) expect([path, served.test(path)]).toEqual([path, false]);
  });

  it('uses the same site address everywhere', () => {
    expect(production).toContain(`APP_URL: ${SITE_URL}\n`);
    expect(securityTxt).toContain(`Canonical: ${SITE_URL}/`);
  });
});
