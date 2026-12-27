import { useId, useState } from 'react';
import { formatWhen } from '../lib/activity';
import type { Notice, NoticeArea, NoticesState } from '../lib/notifications';
import { Button } from './Button';
import { BellIcon, GlobeIcon, ReceiptIcon, ServerIcon, ShieldIcon } from './icons';
import { useFlyout } from './useFlyout';

const ICONS: Readonly<Record<NoticeArea, () => React.JSX.Element>> = { billing: ReceiptIcon, domains: GlobeIcon, hosting: ServerIcon, security: ShieldIcon };

/** How many the panel shows; "See all" opens the page with the rest. */
const SHOWN = 5;

export interface NoticeListProps {
  items: readonly Notice[];
  /** Marks it as read and opens its part of the portal. */
  onOpen: (notice: Notice) => void;
}

/** Notices as buttons. Titles are text from our own emails, shown as text (THREAT-MODEL-NOTIFICATIONS.md NB-7). */
export function NoticeList({ items, onOpen }: NoticeListProps) {
  return (
    <ul className="pc-notices">
      {items.map((n) => {
        const Icon = ICONS[n.area];
        return (
          <li key={n.id}>
            <button type="button" className={`pc-notice${n.read ? '' : ' pc-notice--unread'}`} onClick={() => onOpen(n)}>
              <span className="pc-notice__icon" aria-hidden="true">
                <Icon />
              </span>
              <span className="pc-notice__text">
                <span className="pc-notice__title">
                  {!n.read && <span className="pc-visually-hidden">Unread: </span>}
                  {n.title}
                </span>
                <span className="pc-small pc-muted">{formatWhen(n.createdAt)}</span>
              </span>
              {!n.read && <span className="pc-notice__dot" aria-hidden="true" />}
            </button>
          </li>
        );
      })}
    </ul>
  );
}

export interface NotificationBellProps {
  state: NoticesState;
  onOpen: (notice: Notice) => void;
  onSeeAll: () => void;
}

/** The bell in the top bar: how many are unread, the newest few, and the way to all of them. */
export function NotificationBell({ state, onOpen, onSeeAll }: NotificationBellProps) {
  const [open, setOpen] = useState(false);
  const panelId = useId();
  const root = useFlyout(open, () => setOpen(false));
  const unread = state.notices?.unread ?? 0;
  const items = state.notices?.items ?? [];

  return (
    <div className="pc-cart" ref={root}>
      <button
        type="button"
        className="pc-cart__button"
        aria-label={unread === 0 ? 'Notifications' : `Notifications, ${unread} unread`}
        aria-expanded={open}
        aria-controls={panelId}
        onClick={() => {
          if (!open) state.refresh();
          setOpen(!open);
        }}
      >
        <BellIcon />
        {unread > 0 && (
          <span className="pc-cart__count" aria-hidden="true">
            {unread > 9 ? '9+' : unread}
          </span>
        )}
      </button>
      {open && (
        <div id={panelId} className="pc-cart__panel pc-bell__panel" role="dialog" aria-label="Notifications">
          <div className="pc-bell__head">
            <p className="pc-cart__title">Notifications</p>
            {unread > 0 && (
              <button type="button" className="pc-link-button pc-small" onClick={state.readAll}>
                Mark all as read
              </button>
            )}
          </div>
          {state.failed && <p className="pc-field__error">Your notifications could not be updated. Try again in a moment.</p>}
          {state.notices === null && !state.failed && <p className="pc-muted pc-small">Loading…</p>}
          {state.notices !== null && items.length === 0 && <p className="pc-muted pc-small">Nothing yet. News about your domains, hosting, payments and security appears here.</p>}
          {items.length > 0 && (
            <>
              <NoticeList
                items={items.slice(0, SHOWN)}
                onOpen={(n) => {
                  setOpen(false);
                  onOpen(n);
                }}
              />
              <Button
                variant="ghost"
                size="sm"
                block
                onClick={() => {
                  setOpen(false);
                  onSeeAll();
                }}
              >
                See all
              </Button>
            </>
          )}
        </div>
      )}
    </div>
  );
}
