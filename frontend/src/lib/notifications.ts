import { useCallback, useEffect, useRef, useState } from 'react';
import { postJson } from './api';

/** The parts of the portal a notice can belong to (THREAT-MODEL-NOTIFICATIONS.md NB-7). The server never sends a link. */
export type NoticeArea = 'billing' | 'domains' | 'hosting' | 'security' | 'support';

export interface Notice {
  id: string;
  /** A name the screen looks up in its own list of pages; an unknown one leads nowhere. */
  area: string;
  title: string;
  createdAt: string;
  read: boolean;
}

export interface Notices {
  items: Notice[];
  unread: number;
}

export function parseNotices(data: unknown): Notices | null {
  if (typeof data !== 'object' || data === null) return null;
  const { notifications, unread } = data as Record<string, unknown>;
  if (!Array.isArray(notifications) || typeof unread !== 'number') return null;
  const items = notifications.flatMap((raw: unknown): Notice[] => {
    if (typeof raw !== 'object' || raw === null) return [];
    const n = raw as Record<string, unknown>;
    if (typeof n.id !== 'string' || typeof n.title !== 'string' || typeof n.created_at !== 'string' || typeof n.area !== 'string') return [];
    return [{ id: n.id, area: n.area, title: n.title, createdAt: n.created_at, read: n.read === true }];
  });
  return { items, unread };
}

export async function fetchNotices(api: string, fetchImpl: typeof fetch = fetch): Promise<Notices | null> {
  try {
    const response = await fetchImpl(`${api}/notifications`, { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
    return response.ok ? parseNotices(await response.json()) : null;
  } catch {
    return null;
  }
}

export interface NoticesState {
  /** Null until they were read once; what could not be read is never guessed. */
  notices: Notices | null;
  failed: boolean;
  refresh: () => void;
  read: (id: string) => void;
  readAll: () => void;
}

/**
 * Asks once for each page (`page` changes) and when `refresh` is called.
 * There is no timer on purpose: it would keep an unattended session alive (NB-6).
 */
export function useNotices(api: '/api/v1' | '/admin-api/v1', enabled: boolean, page: string, csrfToken: string, fetchImpl?: typeof fetch): NoticesState {
  const [notices, setNotices] = useState<Notices | null>(null);
  const [failed, setFailed] = useState(false);
  const [asked, setAsked] = useState(0);
  // Counts up when a change starts and when it ends. An answer asked for before or during one is out of date.
  const changes = useRef(0);

  useEffect(() => {
    if (!enabled) return;
    let active = true;
    const before = changes.current;
    void fetchNotices(api, fetchImpl).then((next) => {
      if (!active || before % 2 !== 0 || changes.current !== before) return;
      setFailed(next === null);
      if (next !== null) setNotices(next);
    });
    return () => {
      active = false;
    };
  }, [api, enabled, page, asked, fetchImpl]);

  const mark = useCallback(
    async (body: { id: string; older: boolean }) => {
      if (changes.current % 2 !== 0) return;
      changes.current += 1;
      const result = await postJson(`${api}/notifications/read`, body, fetchImpl, { 'X-CSRF-Token': csrfToken });
      changes.current += 1;
      const next = result.kind === 'ok' ? parseNotices(result.data) : null;
      setFailed(next === null);
      if (next !== null) setNotices(next);
    },
    [api, csrfToken, fetchImpl],
  );

  // Everything up to the newest one shown, so what arrives meanwhile stays unread.
  const newest = notices?.items[0]?.id;
  return {
    notices,
    failed,
    refresh: useCallback(() => setAsked((n) => n + 1), []),
    read: useCallback((id: string) => void mark({ id, older: false }), [mark]),
    readAll: useCallback(() => {
      if (newest !== undefined) void mark({ id: newest, older: true });
    }, [mark, newest]),
  };
}
