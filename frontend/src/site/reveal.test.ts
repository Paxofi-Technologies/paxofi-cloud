import { afterEach, describe, expect, it, vi } from 'vitest';
import { reveal, revealItems } from './reveal';

type Callback = (entries: { target: Element; isIntersecting: boolean }[]) => void;

function setUp(lessMotion = false) {
  let arrive: Callback = () => undefined;
  const observer = { observe: vi.fn(), unobserve: vi.fn(), disconnect: vi.fn() };
  vi.stubGlobal(
    'IntersectionObserver',
    vi.fn(function (callback: Callback) {
      arrive = callback;
      return observer;
    }),
  );
  vi.stubGlobal('matchMedia', () => ({ matches: lessMotion }));
  const list = document.createElement('ul');
  list.innerHTML = '<li>a</li><li>b</li><li>c</li>';
  const items = [...list.children] as HTMLElement[];
  return { list, items, observer, arrive: (entries: Parameters<Callback>[0]) => arrive(entries) };
}

afterEach(() => vi.unstubAllGlobals());

describe('parts that arrive as the visitor scrolls', () => {
  it('waits for each item, then shows items that arrive together one after another, once', () => {
    const { list, items, observer, arrive } = setUp();
    revealItems(list);
    expect(items.map((i) => i.dataset.motion)).toEqual(['wait', 'wait', 'wait']);

    arrive(items.map((target, i) => ({ target, isIntersecting: i < 2 })));
    expect(items.map((i) => i.dataset.motion)).toEqual(['in', 'in', 'wait']);
    expect(items.slice(0, 2).map((i) => i.style.getPropertyValue('--pc-i'))).toEqual(['0', '1']);
    expect(observer.unobserve).toHaveBeenCalledTimes(2);
  });

  it('hides nothing when the visitor asked for less motion', () => {
    const { list, items, observer } = setUp(true);
    expect(revealItems(list)).toBeUndefined();
    expect(items.every((i) => i.dataset.motion === undefined)).toBe(true);
    expect(observer.observe).not.toHaveBeenCalled();
  });

  it('hides nothing in a browser without IntersectionObserver', () => {
    vi.stubGlobal('IntersectionObserver', undefined);
    const part = document.createElement('div');
    expect(reveal(part)).toBeUndefined();
    expect(part.dataset.motion).toBeUndefined();
  });

  it('leaves nothing hidden or watched after it is cleaned up', () => {
    const { list, items, observer } = setUp();
    revealItems(list)?.();
    expect(observer.disconnect).toHaveBeenCalledOnce();
    expect(items.every((i) => i.dataset.motion === undefined)).toBe(true);
  });
});
