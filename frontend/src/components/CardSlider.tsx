import { useEffect, useRef, useState, type ReactNode } from 'react';
import { PauseIcon, PlayIcon } from './icons';

/** As in screens.css: from this width down the cards are one row to swipe. */
const PHONE = '(max-width: 640px)';
const matches = (query: string) => typeof window.matchMedia === 'function' && window.matchMedia(query).matches;

/**
 * Cards in a grid on a computer and, on a phone, in one row that shows two at
 * a time. The row is swiped by hand and also moves one card on by itself
 * (`everyMs`). It stops for good when somebody touches it, uses the keyboard
 * in it or presses Pause, does not move while it is out of sight, and never
 * starts for people who asked their device for less movement (WCAG 2.2.2).
 */
export function CardSlider({ label, className, everyMs = 3500, children }: { label: string; className: string; everyMs?: number; children: ReactNode }) {
  const row = useRef<HTMLDivElement>(null);
  const [phone, setPhone] = useState(() => matches(PHONE));
  const [playing, setPlaying] = useState(() => !matches('(prefers-reduced-motion: reduce)'));

  useEffect(() => {
    if (typeof window.matchMedia !== 'function') return;
    const media = window.matchMedia(PHONE);
    const changed = () => setPhone(media.matches);
    media.addEventListener('change', changed);
    return () => media.removeEventListener('change', changed);
  }, []);

  useEffect(() => {
    if (!phone || !playing) return;
    const timer = window.setInterval(() => {
      const el = row.current;
      const first = el?.firstElementChild;
      const second = first?.nextElementSibling;
      if (!el || !first || !second || document.hidden) return;
      const box = el.getBoundingClientRect();
      if (box.bottom < 0 || box.top > window.innerHeight) return;
      const step = second.getBoundingClientRect().left - first.getBoundingClientRect().left;
      const atEnd = el.scrollLeft + el.clientWidth >= el.scrollWidth - 4;
      el.scrollTo({ left: atEnd ? 0 : el.scrollLeft + step, behavior: 'smooth' });
    }, everyMs);
    return () => window.clearInterval(timer);
  }, [phone, playing, everyMs]);

  const stop = () => setPlaying(false);
  return (
    <section aria-label={label} className="pc-slider">
      <div ref={row} className={`pc-slider__row ${className}`} onPointerDown={stop} onKeyDown={stop} onWheel={stop}>
        {children}
      </div>
      {phone && (
        <div className="pc-slider__bar">
          <span className="pc-small pc-muted">Swipe to see more</span>
          <button type="button" className="pc-slider__toggle" onClick={() => setPlaying((p) => !p)} aria-label={playing ? 'Pause the moving cards' : 'Move the cards by themselves'}>
            {playing ? <PauseIcon /> : <PlayIcon />}
          </button>
        </div>
      )}
    </section>
  );
}
