import { describe, expect, it } from 'vitest';

const sources = import.meta.glob('../{screens,admin,site}/**/*.tsx', { query: '?raw', import: 'default', eager: true }) as Record<string, string>;
const styles = import.meta.glob('./{components,screens,site}.css', { query: '?raw', import: 'default', eager: true }) as Record<string, string>;
const drawings = import.meta.glob('../site/images/*.svg', { query: '?raw', import: 'default', eager: true }) as Record<string, string>;

/** One brand on every screen: the website, the portal and the staff console. */
describe('Brand', () => {
  it('gives every card with a title an icon', () => {
    const bare = Object.entries(sources)
      .filter(([file]) => !file.includes('.test.'))
      .flatMap(([file, code]) => [...code.matchAll(/<Card\s(?:[^<>]|=>|<[A-Za-z]+Icon \/>)*/g)].map((m) => m[0]).filter((tag) => tag.includes('title=') && !tag.includes('icon=')).map((tag) => `${file}: ${tag.slice(0, 80)}`));
    expect(Object.keys(sources).length).toBeGreaterThan(40);
    expect(bare).toEqual([]);
  });

  it('uses one navy everywhere, never the old website blue', () => {
    const files = { ...styles, ...drawings };
    expect(Object.keys(files).length).toBeGreaterThanOrEqual(7);
    const old = Object.entries(files).filter(([, text]) => /#(0B1B4D|081440|1A2E86|0D1F63|071038|16298A|132368|0E1B55)/i.test(text));
    expect(old.map(([file]) => file)).toEqual([]);
  });
});
