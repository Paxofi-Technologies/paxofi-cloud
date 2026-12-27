import { useEffect, useRef, type RefObject } from 'react';

/**
 * Closes a panel of the top bar on Escape and on a click outside it. The
 * returned ref goes on the element that holds both the button and the panel;
 * Escape puts focus back on the button.
 */
export function useFlyout(open: boolean, close: () => void): RefObject<HTMLDivElement | null> {
  const root = useRef<HTMLDivElement>(null);
  const latest = useRef(close);
  useEffect(() => {
    latest.current = close;
  });

  useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== 'Escape') return;
      latest.current();
      root.current?.querySelector<HTMLElement>('[aria-expanded]')?.focus();
    };
    const onClick = (e: MouseEvent) => {
      if (root.current && !root.current.contains(e.target as Node)) latest.current();
    };
    document.addEventListener('keydown', onKey);
    document.addEventListener('mousedown', onClick);
    return () => {
      document.removeEventListener('keydown', onKey);
      document.removeEventListener('mousedown', onClick);
    };
  }, [open]);

  return root;
}
