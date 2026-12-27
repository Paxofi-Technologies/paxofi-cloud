import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, Modal, TextField } from '../components';
import { ClockIcon, SearchIcon, ServerIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { formatWhen } from '../lib/activity';
import { fetchHostingAccounts, releaseHostingSuspensions, type HostingAccount, type HostingHold, type StaffSession } from './adminApi';
import { HostingActionDialog, STOP_CAUSES, type HostingAction } from './HostingAccountActions';
import { HostingDeletionsCard } from './HostingDeletionsCard';
import { ConfirmForm } from './HostingPlans';
import { JOB_CODE_TEXT } from './Orders';

const STATES: Record<string, { tone: Tone; label: string }> = {
  creating: { tone: 'info', label: 'Being set up' },
  active: { tone: 'success', label: 'Active' },
  suspended: { tone: 'warning', label: 'Suspended' },
  terminated: { tone: 'neutral', label: 'Ended' },
  abandoned: { tone: 'neutral', label: 'Not created' },
};

/** HO-41, HO-43: how far a change of plan is. */
const CHANGE_STATES: Record<string, string> = {
  checking: 'checking that it fits',
  fits: 'waiting for the customer to confirm',
  ordered: 'waiting for payment, or being applied',
  applying: 'being applied',
  crediting: 'credit being booked',
};

/** HO-53: why an account is off. */
const STOP_REASONS: Record<string, string> = { billing: 'not paid or not renewed', abuse: 'abuse', staff: 'by staff' };

/** HO-85: how far the return of ended hosting is. */
const COMEBACKS: Record<string, string> = {
  making: 'The customer asked for it back',
  invoiced: 'The customer asked for it back; the invoice is not paid yet',
  lapsed: 'The customer asked for it back and did not pay in time',
  paid: 'Paid to come back; it is being switched on',
};

/** HO-64: why a server was not told yet. */
const SERVER_CODES: Record<string, string> = {
  hosting_writes_off: 'Hosting changes are switched off on Operating switches',
  server_paused: 'calls to this server are paused after errors',
  account_differs: 'the server does not have the account we expect',
  server_refused: 'the server refused the call',
  server_unreachable: 'the server does not answer',
  change_unconfirmed: 'the server did not confirm it',
  suspended_by_hand: 'it was suspended on the server itself for another reason',
};

/** Hosting accounts (THREAT-MODEL-HOSTING.md HO-34): where each customer's hosting is. Staff cannot open a customer's cPanel here. They can stop an account, give a late customer more time (HO-54), keep the files of ended hosting (HO-84) and let held suspensions go on (HO-51). */
export function HostingAccountsPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const [typed, setTyped] = useState('');
  const [search, setSearch] = useState('');
  const [data, setData] = useState<{ accounts: HostingAccount[]; limit: number; hold: HostingHold | null } | 'loading' | 'failed'>('loading');
  const [version, setVersion] = useState(0);
  const [releasing, setReleasing] = useState<HostingHold | null>(null);
  const [action, setAction] = useState<HostingAction | null>(null);
  const mayStop = session.permissions.includes('hosting.suspend');
  const mayGiveDays = session.permissions.includes('service.suspend.billing');
  const [shownFor, setShownFor] = useState(search);
  if (shownFor !== search) {
    setShownFor(search);
    setData('loading');
  }

  useEffect(() => {
    let live = true;
    void fetchHostingAccounts(search, fetchImpl).then((r) => {
      if (live) setData(r.kind === 'ok' ? r : 'failed');
    });
    return () => {
      live = false;
    };
  }, [search, fetchImpl, version]);

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Hosting accounts</h1>
          <p className="pc-muted">Every hosting account, newest first, with the server it is on.</p>
        </div>
      </div>
      {typeof data === 'object' && data.hold !== null && <HoldCard hold={data.hold} onRelease={session.permissions.includes('service.suspend.billing') ? () => setReleasing(data.hold) : undefined} />}
      {session.permissions.includes('hosting.delete') && <HostingDeletionsCard session={session} fetchImpl={fetchImpl} version={version} onSaved={() => setVersion((v) => v + 1)} />}
      <Modal
        open={releasing !== null}
        title="Suspend these services"
        description={releasing === null ? '' : `${releasing.services.length} services will be suspended in the next working hours, between 09:00 and 17:00. Any that is paid before then is left alone.`}
        onClose={() => setReleasing(null)}
      >
        {releasing !== null && (
          <ConfirmForm
            danger
            label="Release the list"
            onCancel={() => setReleasing(null)}
            onSaved={() => {
              setReleasing(null);
              setVersion((v) => v + 1);
            }}
            send={(code) => releaseHostingSuspensions(session.csrfToken, { day: releasing.day, code }, fetchImpl)}
          />
        )}
      </Modal>
      <HostingActionDialog
        action={action}
        session={session}
        fetchImpl={fetchImpl}
        onClose={(saved) => {
          setAction(null);
          if (saved) setVersion((v) => v + 1);
        }}
      />
      <Card title="Find an account" icon={<SearchIcon />}>
        <form
          onSubmit={(e: FormEvent) => {
            e.preventDefault();
            setSearch(typed.trim().toLowerCase());
          }}
        >
          <TextField
            label="Domain starts with"
            value={typed}
            onChange={(e) => setTyped(e.target.value)}
            autoCapitalize="none"
            autoComplete="off"
            spellCheck={false}
            maxLength={253}
            trailing={
              <Button type="submit" variant="secondary">
                Search
              </Button>
            }
          />
        </form>
      </Card>
      {data === 'failed' && <Alert tone="danger">The hosting accounts could not be loaded. Refresh to try again.</Alert>}
      {data === 'loading' && <Card title="Accounts" icon={<ServerIcon />}>Loading hosting accounts…</Card>}
      {typeof data === 'object' && (
        <Card title="Accounts" icon={<ServerIcon />}>
          {data.accounts.length === 0 ? (
            <p>{search === '' ? 'No hosting accounts yet.' : `No hosting account for a domain that starts with ${search}.`}</p>
          ) : (
            <div className="pc-table-scroll pc-table-scroll--stack">
              <table className="pc-table" role="table">
                <thead role="rowgroup">
                  <tr role="row">
                    {['Domain', 'State', 'Plan', 'Server', 'User name', 'Order', 'Created', 'Paid until', ...(mayStop || mayGiveDays ? ['Actions'] : [])].map((h) => (
                      <th key={h} role="columnheader" scope="col">
                        {h}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody role="rowgroup">
                  {data.accounts.map((a) => {
                    const state = STATES[a.state] ?? { tone: 'neutral' as const, label: a.state };
                    return (
                      <tr role="row" key={a.id}>
                        <td role="cell">
                          {a.domain}
                        </td>
                        <td role="cell" data-label="State">
                          <Badge tone={state.tone}>{state.label}</Badge> {a.simulated && <Badge tone="neutral">Test</Badge>}
                          {a.stopReasons.length > 0 && <div className="pc-small pc-muted">Reason: {a.stopReasons.map((r) => STOP_REASONS[r] ?? r).join(', ')}</div>}
                          {a.stop !== null && (
                            <div className="pc-small pc-muted">
                              {STOP_CAUSES[a.stop.cause] ?? a.stop.cause}: {a.stop.note} ({a.stop.by ?? 'staff'}, {formatWhen(a.stop.at)})
                            </div>
                          )}
                          {a.removedAt !== null && <div className="pc-small pc-muted">Files deleted {formatWhen(a.removedAt)}</div>}
                          {a.closure !== null && <ClosureNote closure={a.closure} />}
                          {a.serverWaits && (
                            <div className="pc-small pc-muted">
                              {a.stopReasons.length > 0 ? 'Waiting to be suspended on the server' : 'Waiting to be brought back on the server'}
                              {a.serverCode !== null && `: ${SERVER_CODES[a.serverCode] ?? a.serverCode}`}
                            </div>
                          )}
                        </td>
                        <td role="cell" data-label="Plan">
                          <div>
                            {a.plan}
                            {a.change !== null && (
                              <div className="pc-small pc-muted">
                                Changing to {a.change.plan}: {CHANGE_STATES[a.change.state] ?? a.change.state}
                                {a.change.code !== null && `. ${JOB_CODE_TEXT[a.change.code] ?? a.change.code}`}
                              </div>
                            )}
                            {a.creditStuck && <Badge tone="danger">Credit for a smaller plan not booked: refund it by hand</Badge>}
                          </div>
                        </td>
                        <td role="cell" data-label="Server">
                          {a.server}
                        </td>
                        <td role="cell" data-label="User name">
                          {a.userName}
                        </td>
                        <td role="cell" data-label="Order">
                          {a.orderNumber}
                        </td>
                        <td role="cell" data-label="Created">
                          {formatWhen(a.createdAt)}
                        </td>
                        <td role="cell" data-label="Paid until">
                          <div>
                            {a.paidUntil === null ? 'Not started' : formatWhen(a.paidUntil)}
                            {!a.renews && <div className="pc-small pc-muted">The customer turned renewal off</div>}
                            {a.closure !== null && (
                              <div className="pc-small pc-muted">
                                Files kept until {formatWhen(a.closure.keptUntil)}. {a.closure.noticedAt === null ? 'Last warning not sent yet' : `Last warning sent ${formatWhen(a.closure.noticedAt)}`}
                              </div>
                            )}
                            {a.lateAndRunning && <Badge tone="warning">Period over, still running</Badge>}
                            {a.renewalInvoice !== null && <div className="pc-small pc-muted">Renewal invoice {a.renewalInvoice} is not paid</div>}
                            {a.extraDays > 0 && <div className="pc-small pc-muted">{a.extraDays} more days given to pay</div>}
                            {a.renewalRefunded === 'before_start' && <div className="pc-small pc-muted">The renewal was refunded, so it was taken back. No new invoice is made for that period.</div>}
                            {a.renewalRefunded === 'after_start' && <Badge tone="warning">This period was refunded in full: decide whether to keep it</Badge>}
                          </div>
                        </td>
                        {(mayStop || mayGiveDays) && (
                          <td role="cell" data-label="Actions">
                            <div className="pc-row">
                              {mayStop && a.stop !== null && (
                                <Button size="sm" variant="secondary" aria-haspopup="dialog" aria-label={`Lift the stop of ${a.domain}`} onClick={() => setAction({ kind: 'lift', account: a })}>
                                  Lift stop
                                </Button>
                              )}
                              {mayStop && a.stop === null && (a.state === 'active' || a.state === 'suspended') && (
                                <Button size="sm" variant="secondary" aria-haspopup="dialog" aria-label={`Stop the hosting of ${a.domain}`} onClick={() => setAction({ kind: 'stop', account: a })}>
                                  Stop
                                </Button>
                              )}
                              {mayStop && a.closure !== null && (
                                <Button
                                  size="sm"
                                  variant="secondary"
                                  aria-haspopup="dialog"
                                  aria-label={`${a.closure.hold === null ? 'Keep' : 'Stop keeping'} the files of ${a.domain}`}
                                  onClick={() => setAction({ kind: a.closure?.hold == null ? 'keep' : 'release', account: a })}
                                >
                                  {a.closure.hold === null ? 'Keep files' : 'Stop keeping'}
                                </Button>
                              )}
                              {mayGiveDays && a.canGiveDays && (
                                <Button size="sm" variant="secondary" aria-haspopup="dialog" aria-label={`Give ${a.domain} more time to pay`} onClick={() => setAction({ kind: 'days', account: a })}>
                                  More time
                                </Button>
                              )}
                            </div>
                          </td>
                        )}
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}
          {data.accounts.length >= data.limit && <p className="pc-small pc-muted">Only the newest {data.limit} are shown. Search for a domain to find others.</p>}
        </Card>
      )}
    </>
  );
}

/** HO-84, HO-85: why ended hosting is kept longer, or whether it is coming back. */
function ClosureNote({ closure }: { closure: NonNullable<HostingAccount['closure']> }) {
  return (
    <div className="pc-small pc-muted">
      {closure.hold !== null && (
        <div>
          Kept longer: {closure.hold.note} ({closure.hold.by ?? 'staff'}, {formatWhen(closure.hold.at)})
        </div>
      )}
      {closure.comeback !== null && <div>{COMEBACKS[closure.comeback] ?? closure.comeback}</div>}
    </div>
  );
}

/** HO-51: more than ten services and more than a tenth of them were due in one day, so staff look first. */
function HoldCard({ hold, onRelease }: { hold: HostingHold; onRelease?: (() => void) | undefined }) {
  return (
    <Card title="Suspensions waiting for your check" icon={<ClockIcon />}>
      <Alert tone="warning">
        {hold.wanted} of {hold.running} running services were due to be suspended in one day, which is unusually many. None of them was suspended.
      </Alert>
      <p>
        Check first that payments are being recorded and that these customers really have not paid. If the list is right, release it. If it is not, do nothing: this list cannot be used after tomorrow, and services that are still
        unpaid are looked at again.
      </p>
      <ul>
        {hold.services.map((s) => (
          <li key={s.domain}>
            {s.domain}, paid until {formatWhen(s.paidUntil)}
          </li>
        ))}
      </ul>
      {onRelease ? (
        <div className="pc-row">
          <Button variant="danger" onClick={onRelease} aria-haspopup="dialog">
            Release the list
          </Button>
        </div>
      ) : (
        <p className="pc-small pc-muted">Only staff who may suspend for billing can release it.</p>
      )}
    </Card>
  );
}
