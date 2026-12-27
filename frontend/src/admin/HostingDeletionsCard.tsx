import { useEffect, useState } from 'react';
import { Alert, Badge, Button, Card, Checkbox, Modal } from '../components';
import { ClockIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { formatDay, formatWhen } from '../lib/activity';
import { approveHostingDeletions, fetchHostingDeletions, type HostingDeletions, type StaffSession } from './adminApi';
import { ConfirmForm } from './HostingPlans';

/** HO-89: why the last approval was stopped. */
const STOPPED: Record<string, string> = {
  backup_missing: 'the server names no backup on another machine from after it was suspended',
  account_missing: 'the server says it has no such account',
  account_differs: 'the account on the server is not the one we expect',
  not_suspended_by_us: 'it is not suspended on the server, or for a reason that is not ours',
  still_there: 'the server was asked, but still has the account; check it in WHM first',
  server_refused: 'the server refused our token for deleting',
  server_unreachable: 'the server did not answer',
};

const STATES: Record<string, { tone: Tone; label: string }> = {
  approved: { tone: 'info', label: 'Approved, waiting' },
  sent: { tone: 'warning', label: 'Being deleted' },
  deleted: { tone: 'neutral', label: 'Deleted' },
};

/** "Ready to delete" (THREAT-MODEL-HOSTING.md HO-83): ended hosting past its last day, for staff to tick and approve. Nothing is chosen in advance. */
export function HostingDeletionsCard({ session, fetchImpl, version, onSaved }: { session: StaffSession; fetchImpl?: typeof fetch | undefined; version: number; onSaved: () => void }) {
  const [data, setData] = useState<HostingDeletions | 'loading' | 'failed'>('loading');
  const [chosen, setChosen] = useState<string[]>([]);
  const [asking, setAsking] = useState(false);

  useEffect(() => {
    let live = true;
    void fetchHostingDeletions(fetchImpl).then((d) => {
      if (live) setData(d ?? 'failed');
    });
    return () => {
      live = false;
    };
  }, [fetchImpl, version]);

  if (data === 'loading') return null;
  if (data === 'failed') return <Alert tone="danger">The list of ended hosting to delete could not be loaded. Refresh to try again.</Alert>;
  if (data.ready.length === 0 && data.recent.length === 0) return null;
  const picked = data.ready.filter((r) => chosen.includes(r.serviceId));
  const tooMany = picked.length > data.leftToday;

  return (
    <Card title="Ready to delete" icon={<ClockIcon />}>
      <div className="pc-stack pc-stack--sm">
      <p className="pc-muted">
        Ended hosting past its last day, whose owner got the last warning at least 3 days ago. Tick what may go. Each account is checked again, one at a time on weekdays between 09:00 and 17:00, and is only deleted when a backup of it exists on
        another machine.
      </p>
      {!data.switchedOn && <Alert tone="info">Hosting deletions are switched off on Operating switches. Approved accounts wait until they are on.</Alert>}
      {data.ready.length === 0 ? (
        <p>Nothing is waiting for approval.</p>
      ) : (
        <>
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table className="pc-table" role="table" aria-label="Ready to delete">
              <thead role="rowgroup">
                <tr role="row">
                  {['Domain', 'Server', 'Ended', 'Last warning', 'Last backup elsewhere'].map((h) => (
                    <th key={h} role="columnheader" scope="col">
                      {h}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody role="rowgroup">
                {data.ready.map((r) => (
                  <tr role="row" key={r.serviceId}>
                    <td role="cell">
                      <Checkbox label={r.domain} checked={chosen.includes(r.serviceId)} disabled={r.ownStop} onChange={(e) => setChosen((c) => (e.target.checked ? [...c, r.serviceId] : c.filter((id) => id !== r.serviceId)))} />
                      <div className="pc-small pc-muted">{r.plan}</div>
                      {r.ownStop && <div className="pc-small pc-muted">You stopped this account, so a colleague has to approve it.</div>}
                      {r.lastCode !== null && <div className="pc-small pc-muted">Not deleted last time: {STOPPED[r.lastCode] ?? r.lastCode}.</div>}
                    </td>
                    <td role="cell" data-label="Server">
                      {r.server}
                    </td>
                    <td role="cell" data-label="Ended">
                      {formatWhen(r.endedAt)}
                    </td>
                    <td role="cell" data-label="Last warning">
                      {formatWhen(r.noticedAt)}
                    </td>
                    <td role="cell" data-label="Last backup elsewhere">
                      {r.backupOn !== null ? formatDay(r.backupOn) : <Badge tone="warning">None known</Badge>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <div className="pc-row">
            <Button variant="danger" aria-haspopup="dialog" disabled={picked.length === 0 || tooMany} onClick={() => setAsking(true)}>
              {picked.length === 0 ? 'Approve deleting' : `Approve deleting ${picked.length}`}
            </Button>
            <span className="pc-small pc-muted">
              {data.leftToday} of {data.perDay} can still be approved today.
            </span>
          </div>
        </>
      )}
      {data.recent.length > 0 && (
        <div className="pc-stack pc-stack--sm">
          <h3>Lately</h3>
          <ul className="pc-plain-list">
            {data.recent.map((r, i) => (
              <li key={`${r.domain}-${i}`}>
                {r.domain} <Badge tone={STATES[r.state]?.tone ?? 'neutral'}>{STATES[r.state]?.label ?? r.state}</Badge>{' '}
                <span className="pc-small pc-muted">
                  {formatWhen(r.changedAt)}, approved by {r.approvedBy ?? 'staff'}
                </span>
              </li>
            ))}
          </ul>
        </div>
      )}
      </div>
      <Modal
        open={asking}
        title="Delete these accounts for good"
        description="The files, mailboxes and databases are deleted from the server. After about a week the backups are gone too, and nobody can bring them back."
        onClose={() => setAsking(false)}
      >
        <ConfirmForm
          danger
          label={`Approve deleting ${picked.length}`}
          onCancel={() => setAsking(false)}
          onSaved={() => {
            setAsking(false);
            setChosen([]);
            onSaved();
          }}
          send={(code) => approveHostingDeletions(session.csrfToken, { service_ids: picked.map((r) => r.serviceId), code }, fetchImpl)}
        >
          <ul>
            {picked.map((r) => (
              <li key={r.serviceId}>{r.domain}</li>
            ))}
          </ul>
        </ConfirmForm>
      </Modal>
    </Card>
  );
}
