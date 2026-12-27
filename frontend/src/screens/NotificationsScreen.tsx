import { Alert, Button, Card, NoticeList } from '../components';
import { BellIcon } from '../components/icons';
import type { Notice, NoticesState } from '../lib/notifications';

/** Every notice of the last 90 days, the newest 100 (THREAT-MODEL-NOTIFICATIONS.md NB-8). */
export function NotificationsScreen({ state, onOpen }: { state: NoticesState; onOpen: (notice: Notice) => void }) {
  const { notices, failed } = state;
  return (
    <div className="pc-stack">
      <div className="pc-page-header">
        <div>
          <h1>Notifications</h1>
          <p className="pc-muted">What happened on your account in the last 90 days. We email you all of it too.</p>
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
          {notices.items.length === 0 ? <p className="pc-muted">Nothing yet. News about your domains, hosting, payments and security appears here.</p> : <NoticeList items={notices.items} onOpen={onOpen} />}
        </Card>
      )}
    </div>
  );
}
