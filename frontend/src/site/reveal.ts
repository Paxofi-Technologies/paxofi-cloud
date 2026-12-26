/**
 * Lets parts of the public pages ease in as a visitor scrolls to them. Used as
 * a `ref`, so nothing is hidden before the script runs. The styles live in
 * design/site.css under [data-motion]. When the browser has no
 * IntersectionObserver, or the visitor asked for less motion, the parts are
 * simply there. No scroll listener, no library and no request (PW-1).
 */
function watch(parts: Element[], fromBottom = '10%'): (() => void) | undefined {
  if (typeof IntersectionObserver === 'undefined' || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return undefined;

  const observer = new IntersectionObserver(
    (entries) => {
      entries
        .filter((entry) => entry.isIntersecting)
        .forEach((entry, i) => {
          const part = entry.target as HTMLElement;
          // Parts that arrive together follow one another; the CSS sets the pace.
          part.style.setProperty('--pc-i', String(i));
          part.dataset.motion = 'in';
          observer.unobserve(part);
        });
    },
    { rootMargin: `0px 0px -${fromBottom} 0px` },
  );
  for (const part of parts) {
    (part as HTMLElement).dataset.motion = 'wait';
    observer.observe(part);
  }
  return () => {
    observer.disconnect();
    for (const part of parts) delete (part as HTMLElement).dataset.motion;
  };
}

/** `ref` for one part that moves as a whole. */
export function reveal(part: HTMLElement | null): (() => void) | undefined {
  return part === null ? undefined : watch([part]);
}

/** `ref` for a part with its own small scene: starts once it is well into view. Not for the end of a page, which may never scroll that far. */
export function revealScene(part: HTMLElement | null): (() => void) | undefined {
  return part === null ? undefined : watch([part], '30%');
}

/** `ref` for a list: each item arrives when it is reached, so a long list on a phone does not finish off screen. */
export function revealItems(list: HTMLElement | null): (() => void) | undefined {
  return list === null ? undefined : watch([...list.children]);
}
