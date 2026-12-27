import type { ReactNode } from 'react';
import { Alert, Button, Card, NoticeList } from '../components';
import { BellIcon } from '../components/icons';
import type { Notice, NoticesState } from '../lib/notifications';

export interface NotificationsScreenProps {
  state: NoticesState;
  /** The line under the heading. */
  about: string;
  empty: string;
  iconFor: (area: string) => ReactNode;
  onOpen: (notice: Notice) => void;
}

/** Every notice of the last 90 days, the newest 100 (THREAT-MODEL-NOTIFICATIONS.md NB-8). */
export function NotificationsScreen({ state, about, empty, iconFor, onOpen }: NotificationsScreenProps) {
  const { notices, failed } = state;
  return (
    <div className="pc-stack">
      <div className="pc-page-header">
        <div>
          <h1>Notifications</h1>
          <p className="pc-muted">{about}</p>
        </div>
        {notices !== null && notices.unread > 0 && (
          <Button variant="secondary" onClick={state.readAll}>
            Mark all as read
          </Button>
        )}
      </div>
      {failed && <Alert tone="danger">Your notifications could not be updated. Try again in a moment.</Alert>}
      {notices === null && !failed && (
        <p className="pc-muted" role="status">
          Loading…
        </p>
      )}
      {notices !== null && (
        <Card title={notices.unread === 0 ? 'All read' : `${notices.unread} unread`} icon={<BellIcon />}>
          {notices.items.length === 0 ? <p className="pc-muted">Nothing yet. {empty}</p> : <NoticeList items={notices.items} iconFor={iconFor} onOpen={onOpen} />}
        </Card>
      )}
    </div>
  );
}
