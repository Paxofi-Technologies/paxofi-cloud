import { useEffect, useRef, useState } from 'react';
import { fetchAttentionCounts, type AttentionCounts } from './adminApi';

/**
 * Identity §6.39, T-86: the count beside a menu page and the sentence a screen
 * reader hears with it. A page that is not listed here never shows a count,
 * whatever the server sends.
 */
const ATTENTION_LABELS: Readonly<Record<string, (n: number) => string>> = {
  support: (n) => `${n} ${n === 1 ? 'ticket' : 'tickets'} waiting for an answer`,
  'abuse-reports': (n) => `${n} abuse ${n === 1 ? 'report' : 'reports'} nobody has taken`,
  orders: (n) => `${n} ${n === 1 ? 'order' : 'orders'} waiting for staff`,
  refunds: (n) => `${n} ${n === 1 ? 'refund' : 'refunds'} waiting for your decision`,
  'existing-domains': (n) => `${n} domain ${n === 1 ? 'proposal' : 'proposals'} waiting for your decision`,
  'mfa-resets': (n) => `${n} two-step reset ${n === 1 ? 'request' : 'requests'} waiting for approval`,
  reconciliation: (n) => `${n} new ${n === 1 ? 'difference' : 'differences'} to look at`,
  switches: (n) => `${n} switch ${n === 1 ? 'request' : 'requests'} waiting for approval`,
  staff: (n) => `${n} role ${n === 1 ? 'grant' : 'grants'} waiting for approval`,
};

/** The badge for a page, or undefined when nothing waits there (a count of 0 shows nothing). */
export function attentionBadge(page: string, counts: AttentionCounts): { count: number; label: string } | undefined {
  const label = ATTENTION_LABELS[page];
  const count = counts[page];
  if (label === undefined || count === undefined || count <= 0) return undefined;
  return { count, label: label(count) };
}

/** Two asks closer together than this (focus and visibility often fire together) are one. */
const MIN_GAP_MS = 5000;

/**
 * Asks on every page change, and when the console window comes back into view
 * or focus. There is no timer, as for the bell (THREAT-MODEL-NOTIFICATIONS.md
 * NB-6): a timer would keep an unattended session alive. A failed read keeps
 * the counts already shown.
 */
export function useAttentionCounts(page: string, fetchImpl?: typeof fetch): AttentionCounts {
  const [counts, setCounts] = useState<AttentionCounts>({});
  const [asked, setAsked] = useState(0);
  const last = useRef(0);

  useEffect(() => {
    const again = () => {
      if (document.visibilityState === 'visible' && Date.now() - last.current >= MIN_GAP_MS) setAsked((n) => n + 1);
    };
    window.addEventListener('focus', again);
    document.addEventListener('visibilitychange', again);
    return () => {
      window.removeEventListener('focus', again);
      document.removeEventListener('visibilitychange', again);
    };
  }, []);

  useEffect(() => {
    let active = true;
    last.current = Date.now();
    void fetchAttentionCounts(fetchImpl).then((next) => {
      if (active && next !== null) setCounts(next);
    });
    return () => {
      active = false;
    };
  }, [page, asked, fetchImpl]);

  return counts;
}
