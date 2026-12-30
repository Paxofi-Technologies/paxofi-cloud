import type { Plugin } from 'vite';
import { PAGE_FILES, pageHtml, sitemap } from '../src/site/seo';

/** In a build: one HTML file for each public page, and sitemap.xml (PW-12). */
export function searchEnginePages(): Plugin {
  return {
    name: 'search-engine-pages',
    apply: 'build',
    enforce: 'post',
    generateBundle: {
      order: 'post',
      handler(_options, bundle) {
        const index = bundle['index.html'];
        if (index?.type !== 'asset') throw new Error('the build has no index.html');
        const template = String(index.source);
        index.source = pageHtml(template, '/');
        for (const path of PAGE_FILES) this.emitFile({ type: 'asset', fileName: `${path.slice(1)}.html`, source: pageHtml(template, path) });
        this.emitFile({ type: 'asset', fileName: 'sitemap.xml', source: sitemap() });
      },
    },
  };
}
