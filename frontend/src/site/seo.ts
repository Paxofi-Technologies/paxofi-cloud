import { HOME_TITLE, pageInfo, SITE_DESCRIPTION } from '../lib/pageInfo';
import { FAQ } from './faq';
import { LEGAL_PAGES } from './legalInfo';

/**
 * What search engines and link previews read (THREAT-MODEL-PUBLIC-WEBSITE.md
 * PW-12, SRS WEB-003). The build writes one HTML file for each public page, with
 * that page's own title, description and address already in it, and the sitemap.
 */

/** The one public address of the site. Changing the site's address starts here; seo.test.ts names the other places. */
export const SITE_URL = 'https://cloud.paxofi.com';

/** Pages people should find. */
export const INDEXED_PATHS: readonly string[] = ['/', '/search', '/prices', '/report-abuse', '/register', ...LEGAL_PAGES.map((page) => page.path)];

/** Every page with its own file. Nginx names the same paths (docker/production/nginx.conf). */
export const PAGE_FILES: readonly string[] = [...INDEXED_PATHS.filter((path) => path !== '/'), '/sign-in'];

const IMAGE = { url: `${SITE_URL}/share.png`, width: 1200, height: 630, alt: 'PaxofiCloud: domain names and web hosting' };

const escape = (text: string): string => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/** JSON for a data block: "<" is escaped, so no text can end the element. */
const dataBlock = (data: unknown): string => `<script type="application/ld+json">${JSON.stringify(data).replace(/</g, '\\u003c')}</script>`;

/** Who we are and the home page's questions, in the schema.org words search engines read. No prices: those change, and are only shown live. */
function structuredData(): unknown {
  return {
    '@context': 'https://schema.org',
    '@graph': [
      {
        '@type': 'Organization',
        '@id': `${SITE_URL}/#organization`,
        name: 'PaxofiCloud',
        url: `${SITE_URL}/`,
        logo: `${SITE_URL}/email/logo-mark.png`,
        parentOrganization: { '@type': 'Organization', name: 'Paxofi Technologies' },
      },
      { '@type': 'WebSite', '@id': `${SITE_URL}/#website`, name: 'PaxofiCloud', url: `${SITE_URL}/`, publisher: { '@id': `${SITE_URL}/#organization` } },
      { '@type': 'FAQPage', mainEntity: FAQ.map(({ q, a }) => ({ '@type': 'Question', name: q, acceptedAnswer: { '@type': 'Answer', text: a } })) },
    ],
  };
}

/** The built index.html with the head of one page. Throws when the template lost a tag, so the build fails instead of shipping wrong pages. */
export function pageHtml(template: string, path: string): string {
  const info = pageInfo(path);
  if (path !== '/' && info === null) throw new Error(`no page words for ${path}`);
  const title = escape(info === null ? HOME_TITLE : `${info.title} | PaxofiCloud`);
  const description = escape(info?.description ?? SITE_DESCRIPTION);
  const address = `${SITE_URL}${path}`;
  const replacements: readonly (readonly [RegExp, string])[] = [
    [/<title>[^<]*<\/title>/, `<title>${title}</title>`],
    [/(<meta name="description" content=")[^"]*"/, `$1${description}"`],
    [/(<meta property="og:title" content=")[^"]*"/, `$1${title}"`],
    [/(<meta property="og:description" content=")[^"]*"/, `$1${description}"`],
  ];
  let html = template;
  for (const [pattern, replacement] of replacements) {
    if (!pattern.test(html)) throw new Error(`index.html has no ${pattern.source}`);
    html = html.replace(pattern, replacement);
  }
  const head = [
    `<link rel="canonical" href="${address}" />`,
    `<meta property="og:url" content="${address}" />`,
    `<meta property="og:image" content="${IMAGE.url}" />`,
    `<meta property="og:image:width" content="${String(IMAGE.width)}" />`,
    `<meta property="og:image:height" content="${String(IMAGE.height)}" />`,
    `<meta property="og:image:alt" content="${IMAGE.alt}" />`,
    '<meta name="twitter:card" content="summary_large_image" />',
    ...(path === '/' ? [dataBlock(structuredData())] : []),
    ...(path === '/' || INDEXED_PATHS.includes(path) ? [] : ['<meta name="robots" content="noindex" />']),
  ];
  return html.replace('</head>', () => `  ${head.join('\n    ')}\n  </head>`);
}

export function sitemap(): string {
  const urls = INDEXED_PATHS.map((path) => `  <url><loc>${SITE_URL}${path}</loc></url>`).join('\n');
  return `<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n${urls}\n</urlset>\n`;
}
