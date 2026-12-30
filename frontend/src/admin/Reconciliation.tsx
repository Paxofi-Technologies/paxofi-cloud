import { useEffect, useState } from 'react';
import { Alert, Badge, Button, Card, Modal, SelectField, TextField } from '../components';
import { ClockIcon, ListIcon, PulseIcon } from '../components/icons';
import { formatWhen } from '../lib/activity';
import type { ApiResult } from '../lib/api';
import { changeDifference, fetchReconciliation, requestReconciliation, type DifferenceState, type Reconciliation, type ReconciliationDifference, type ReconciliationSource, type StaffSession } from './adminApi';

/** What a difference means and what a person can do about it. Nothing here is done by the comparison itself (RC-1). */
const KINDS: Readonly<Record<string, { label: string; what: string }>> = {
  payment_missed: { label: 'Paid, but not booked here', what: 'The gateway took this payment and we did not book it yet. We asked the gateway again; when it confirms, the payment is booked and this row closes by itself. If it is still here tomorrow, look at the payment at the gateway.' },
  payment_unknown: { label: 'Payment we do not know', what: 'The reference is of our kind, but there is no such payment here. Look at the payment at the gateway and find the customer. Refund it there if nobody is waiting for it.' },
  payment_not_ours: { label: 'Payment without our reference', what: 'Somebody paid into the same gateway account in another way, for example by a payment link. Check at the gateway what it was for.' },
  payment_amount: { label: 'Different amount', what: 'The gateway took another amount than we booked. Compare the payment at the gateway with the order here.' },
  payment_twice: { label: 'Paid twice', what: 'The gateway took a second payment for the same reference. Refund the one we did not book, at the gateway.' },
  payment_not_there: { label: 'Booked, but not a success there', what: 'We booked this payment and the gateway does not list it as successful. Look at it at the gateway: it may have been reversed.' },
  domain_not_there: { label: 'Domain missing at the registrar', what: 'A customer has this domain here and it is not in our account at the registrar. Look there whether it moved or expired.' },
  domain_not_ours: { label: 'Domain without a customer', what: 'It appeared in our account at the registrar and nobody has it here. Find its customer on the Existing domains page, or set it aside there.' },
  domain_expiry: { label: 'Different expiry date', what: 'If the registrar’s date is earlier, customers already see that one and are reminded by it. If it is later, our earlier date stays, so no domain runs out unnoticed. Look at the registrar which date is right.' },
  hosting_not_there: { label: 'Hosting account missing', what: 'We have this account and its server does not. Look on the server at once: the website may be gone. A backup may be needed.' },
  hosting_not_ours: { label: 'Hosting account we do not know', what: 'It is on the server and belongs to no order. Somebody may have made it by hand.' },
  hosting_left_over: { label: 'Hosting account left over', what: 'It was deleted here or never started, and is still on the server. Look at it there before you remove it.' },
  hosting_stopped: { label: 'Stopped on one side only', what: 'The account is stopped here and running on the server, or the other way round. Look at the reason on the Hosting accounts page first.' },
};

const NOT_CHECKED: Readonly<Record<string, string>> = {
  permission_missing: 'its key may not read the list of payments',
  unauthorised: 'its key was refused',
  credential_missing: 'no key is saved',
  no_token: 'no key is saved',
  refused: 'its key was refused',
  list_too_old: 'the daily list from the registrar is too old',
  domains_not_read: 'the registrar did not answer about our domains for three days',
  too_many: 'the list was too long to read completely',
  malformed: 'its answer was incomplete',
  bad_answer: 'its answer was incomplete',
};
const REMARKS: Readonly<Record<string, string>> = {
  no_list: 'This registrar has no list, so a domain without a customer there would not be found.',
  some_not_read: 'The registrar did not answer about some of our domains for three days.',
};

const STATES: Readonly<Record<DifferenceState, { label: string; tone: 'warning' | 'info' | 'success' }>> = {
  open: { label: 'Open', tone: 'warning' },
  seen: { label: 'Seen', tone: 'info' },
  solved: { label: 'Solved', tone: 'success' },
};

const NOTE_FIRST = 'Write a short note first: what did you find or do?';

function failure(result: ApiResult): string {
  if (result.kind === 'throttled') return 'Everything was compared less than an hour ago. Try again later.';
  if (result.kind === 'invalid') return result.errors.note === 'invalid' ? 'This note cannot be saved. Use plain text of up to 1,000 characters.' : NOTE_FIRST;
  if (result.kind === 'rejected') {
    if (result.code === 'permission_denied') return 'Your roles do not allow this.';
    if (result.code === 'difference_changed') return 'Somebody else changed this row meanwhile. Close this window and look again.';
  }
  return 'That did not work. Try again shortly.';
}

/** The source's last comparison in words; silence never reads as good news (RC-8). */
function Source({ source }: { source: ReconciliationSource }) {
  const remark = source.code === null ? undefined : REMARKS[source.code];
  const failed = source.code !== null && remark === undefined;
  return (
    <li className="pc-row-between">
      <span>
        {source.label}
        <br />
        <span className="pc-muted">
          {source.completedAt === null ? 'Never compared yet.' : `Compared ${formatWhen(source.completedAt)}, ${source.compared} looked at.`}
          {failed && ` The last try failed: ${NOT_CHECKED[source.code ?? ''] ?? 'it did not answer'}. It is tried again every hour.`}
          {remark !== undefined && ` ${remark}`}
          {source.cutOff && ' There were more differences than the 500 listed here.'}
        </span>
      </span>
      {source.waiting ? <Badge tone="info">Waiting</Badge> : source.late ? <Badge tone="danger">Not checked</Badge> : failed || remark !== undefined || source.cutOff ? <Badge tone="warning">Partly checked</Badge> : <Badge tone="success">Checked</Badge>}
    </li>
  );
}

export function ReconciliationPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const [filters, setFilters] = useState({ state: '', area: '', page: 1 });
  const [data, setData] = useState<Reconciliation | null>(null);
  const [failed, setFailed] = useState(false);
  const [version, setVersion] = useState(0);
  const [open, setOpen] = useState<ReconciliationDifference | null>(null);
  const [notice, setNotice] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let active = true;
    void fetchReconciliation(filters, fetchImpl).then((next) => {
      if (!active) return;
      if (next !== null) setData(next);
      setFailed(next === null);
    });
    return () => {
      active = false;
    };
  }, [filters, fetchImpl, version]);

  const filter = (change: Partial<typeof filters>) => setFilters((f) => ({ ...f, page: 1, ...change }));

  async function compare() {
    setBusy(true);
    const result = await requestReconciliation(session.csrfToken, fetchImpl);
    setBusy(false);
    setNotice(result.kind === 'ok' ? { tone: 'success', text: 'Asked for. The results appear here within a few minutes.' } : { tone: 'danger', text: failure(result) });
    setVersion((v) => v + 1);
  }

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Reconciliation</h1>
          <p className="pc-muted">
            Every night at 2:00 Lagos time our payments, domains and hosting accounts are compared with the companies we use. Differences are only listed: nothing is refunded, charged, stopped or deleted by it.
          </p>
        </div>
      </div>
      {notice && <Alert tone={notice.tone}>{notice.text}</Alert>}
      {failed && <Alert tone="danger">The page could not be loaded. Try again shortly.</Alert>}
      {data === null && !failed && <p className="pc-muted">Loading…</p>}
      {data !== null && (
        <>
          <Card title="Waiting for somebody" icon={<ClockIcon />}>
            <dl className="pc-counts">
              <div>
                <dt>Differences not solved</dt>
                <dd>{data.counts.open}</dd>
              </div>
              <div>
                <dt>Serious ones among them</dt>
                <dd>{data.counts.critical}</dd>
              </div>
            </dl>
          </Card>
          <Card
            title="What was compared"
            icon={<PulseIcon />}
            actions={
              data.mayCheck ? (
                <Button size="sm" variant="secondary" loading={busy} onClick={() => void compare()}>
                  Compare now
                </Button>
              ) : undefined
            }
          >
            {data.sources.length === 0 ? (
              <p className="pc-muted">Nothing is compared yet. Payments start once a gateway key is saved, hosting once a server is added, and domains with the first domain.</p>
            ) : (
              <ul className="pc-lines">
                {data.sources.map((s) => (
                  <Source key={s.source} source={s} />
                ))}
              </ul>
            )}
          </Card>
          <Card title="Differences" icon={<ListIcon />}>
            <div className="pc-admin__filters">
              <SelectField label="State" value={filters.state} onChange={(state) => filter({ state })} options={[['', 'Not solved'], ...Object.entries(STATES).map(([value, s]) => [value, s.label] as const)]} />
              <SelectField label="About" value={filters.area} onChange={(area) => filter({ area })} options={[['', 'Everything'], ['payments', 'Payments'], ['domains', 'Domains'], ['hosting', 'Hosting']]} />
            </div>
            {data.differences.length === 0 ? (
              <p className="pc-muted">{data.sources.some((s) => s.late) ? 'None listed, but not everything above was checked.' : 'None.'}</p>
            ) : (
              <div className="pc-table-scroll pc-table-scroll--stack">
                <table role="table" className="pc-table">
                  <caption className="pc-visually-hidden">Differences</caption>
                  <thead role="rowgroup">
                    <tr role="row">
                      <th role="columnheader" scope="col">Difference</th>
                      <th role="columnheader" scope="col">Company</th>
                      <th role="columnheader" scope="col">Here</th>
                      <th role="columnheader" scope="col">There</th>
                      <th role="columnheader" scope="col">First seen</th>
                      <th role="columnheader" scope="col">State</th>
                    </tr>
                  </thead>
                  <tbody role="rowgroup">
                    {data.differences.map((d) => (
                      <tr role="row" key={d.id}>
                        <td role="cell">
                          <button type="button" className="pc-link-button pc-ticket-title" onClick={() => setOpen(d)}>
                            {KINDS[d.kind]?.label ?? d.kind}
                          </button>
                          <br />
                          <span className="pc-muted pc-break">{d.subject}</span>
                        </td>
                        <td data-label="Company" role="cell">{d.label}</td>
                        <td data-label="Here" role="cell">{d.ours}</td>
                        <td data-label="There" role="cell">{d.theirs}</td>
                        <td data-label="First seen" role="cell">{formatWhen(d.firstSeenAt)}</td>
                        <td data-label="State" role="cell">
                          {d.critical && d.state !== 'solved' && <Badge tone="danger">Serious</Badge>} <Badge tone={STATES[d.state].tone}>{STATES[d.state].label}</Badge>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
            <nav className="pc-admin__row" aria-label="Pages of differences">
              <Button variant="secondary" disabled={filters.page <= 1} onClick={() => setFilters((f) => ({ ...f, page: f.page - 1 }))}>
                Previous
              </Button>
              <Button variant="secondary" disabled={!data.more} onClick={() => setFilters((f) => ({ ...f, page: f.page + 1 }))}>
                Next
              </Button>
            </nav>
          </Card>
        </>
      )}
      <Modal open={open !== null} title={open === null ? '' : (KINDS[open.kind]?.label ?? open.kind)} onClose={() => setOpen(null)}>
        {open && (
          <Difference
            key={open.id}
            difference={open}
            csrfToken={session.csrfToken}
            fetchImpl={fetchImpl}
            onChanged={() => {
              setOpen(null);
              setNotice({ tone: 'success', text: 'Saved.' });
              setVersion((v) => v + 1);
            }}
          />
        )}
      </Modal>
    </>
  );
}

function Difference({ difference: d, csrfToken, fetchImpl, onChanged }: { difference: ReconciliationDifference; csrfToken: string; fetchImpl?: typeof fetch | undefined; onChanged: () => void }) {
  const [note, setNote] = useState('');
  const [problem, setProblem] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function save(state: DifferenceState) {
    if (note.trim() === '' && (state === 'solved' || state === d.state)) {
      setProblem(NOTE_FIRST);
      return;
    }
    setBusy(true);
    const result = await changeDifference({ id: d.id, from: d.state, state, note: note.trim() }, csrfToken, fetchImpl);
    setBusy(false);
    if (result.kind === 'ok') onChanged();
    else setProblem(failure(result));
  }

  return (
    <div className="pc-stack">
      <p>{KINDS[d.kind]?.what ?? 'Look at both sides and find out which is right.'}</p>
      <p className="pc-muted pc-break">
        {d.label}: {d.subject}. Here: {d.ours}. There: {d.theirs}. Last seen {formatWhen(d.lastSeenAt)}.
        {d.state !== 'open' && ` ${STATES[d.state].label} ${formatWhen(d.stateChangedAt)} by ${d.changedBy ?? 'the comparison itself'}.`}
      </p>
      {d.notes.length > 0 && (
        <ul className="pc-lines" aria-label="Notes">
          {d.notes.map((n, i) => (
            <li key={i}>
              <span className="pc-break">{n.body}</span>
              <br />
              <span className="pc-muted">
                {n.name}, {formatWhen(n.createdAt)}
              </span>
            </li>
          ))}
        </ul>
      )}
      {d.mayChange ? (
        <>
          <TextField label="Note" hint="What you found or did. Notes stay and cannot be changed later." value={note} onChange={(e) => setNote(e.target.value)} maxLength={1000} autoComplete="off" />
          {problem && <Alert tone="danger">{problem}</Alert>}
          <div className="pc-modal__actions">
            <Button variant="secondary" disabled={busy} onClick={() => void save(d.state)}>
              Only add the note
            </Button>
            {d.state === 'open' && (
              <Button variant="secondary" disabled={busy} onClick={() => void save('seen')}>
                Mark as seen
              </Button>
            )}
            {d.state === 'solved' ? (
              <Button loading={busy} onClick={() => void save('open')}>
                Open again
              </Button>
            ) : (
              <Button loading={busy} onClick={() => void save('solved')}>
                Mark as solved
              </Button>
            )}
          </div>
        </>
      ) : (
        <p className="pc-muted">Your roles can see this row but not change it.</p>
      )}
    </div>
  );
}
