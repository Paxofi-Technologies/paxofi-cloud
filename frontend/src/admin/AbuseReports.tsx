import { useEffect, useState, type FormEvent } from 'react';
import { AbuseReportFields, Alert, Badge, Button, Card, Modal, SelectField, TextAreaField, TextField } from '../components';
import { CheckIcon, ClockIcon, FlagIcon, GlobeIcon, SearchIcon, UserIcon } from '../components/icons';
import { ABUSE_KINDS, ABUSE_STATES, abuseFailure, DETAILS_MAX, EMPTY_REPORT, type AbuseFailure } from '../lib/abuseReports';
import { formatWhen } from '../lib/activity';
import type { ApiResult } from '../lib/api';
import { fetchAbuseReport, fetchAbuseReports, parseAbuseReport, writeAbuseReport, type AbuseReport, type AbuseReportDetail, type AbuseReportList, type StaffSession } from './adminApi';

const RESULTS: readonly (readonly [string, string])[] = [
  ['acted', 'We acted on it'],
  ['not_ours', 'It is not with us'],
  ['no_abuse', 'No abuse found'],
];

/** What we hold, and the page where staff act on it. */
const OURS: Readonly<Record<string, string>> = { domain: 'Domain registered with us', hosting: 'Hosting with us', outside_dns: 'DNS with us, registered elsewhere' };

const REFUSED: Readonly<Record<string, string>> = {
  permission_denied: 'Your roles do not allow this.',
  report_not_found: 'That report no longer exists.',
  report_closed: 'Somebody has closed this report already. Go back and open it again to see the result.',
};

function failure(result: ApiResult): string {
  if (result.kind === 'invalid') return 'Choose a result and write a note.';
  return (result.kind === 'rejected' ? REFUSED[result.code] : undefined) ?? 'This could not be saved. Try again shortly.';
}

const kindOf = (report: AbuseReport): string => ABUSE_KINDS.find(([kind]) => kind === report.kind)?.[1] ?? report.kind;

function State({ report }: { report: AbuseReport }) {
  const known = ABUSE_STATES[report.state];
  return report.overdue ? <Badge tone="danger">Past its target</Badge> : <Badge tone={known?.tone ?? 'neutral'}>{known?.label ?? report.state}</Badge>;
}

/** Abuse reports (THREAT-MODEL-ABUSE-REPORTS.md AB-6 to AB-13). What was reported is shown as text, never as a link (AB-8). */
export function AbuseReportsPage({ session, fetchImpl, onOpenOrder }: { session: StaffSession; fetchImpl?: typeof fetch | undefined; onOpenOrder: (orderId: string) => void }) {
  const [filters, setFilters] = useState({ state: 'open', search: '', page: 1 });
  const [search, setSearch] = useState('');
  const [data, setData] = useState<AbuseReportList | null>(null);
  const [failed, setFailed] = useState(false);
  const [open, setOpen] = useState<string | null>(null);
  const [adding, setAdding] = useState(false);

  useEffect(() => {
    if (open !== null) return;
    let active = true;
    void fetchAbuseReports(filters, fetchImpl).then((next) => {
      if (!active) return;
      if (next !== null) setData(next);
      setFailed(next === null);
    });
    return () => {
      active = false;
    };
  }, [filters, fetchImpl, open]);

  if (open !== null) return <ReportPage key={open} id={open} session={session} fetchImpl={fetchImpl} onOpenOrder={onOpenOrder} onBack={() => setOpen(null)} />;

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Abuse reports</h1>
          <p className="pc-muted">Take a report within 1 hour for fake websites, harmful software and children at risk, and within 24 hours for the rest. Never open a reported address on your own computer.</p>
        </div>
        <Button variant="secondary" onClick={() => setAdding(true)}>
          Add a report
        </Button>
      </div>
      {data && (
        <Card title="Waiting for us" icon={<ClockIcon />}>
          <dl className="pc-counts">
            <div>
              <dt>New</dt>
              <dd>{data.counts.open}</dd>
            </div>
            <div>
              <dt>Being looked into</dt>
              <dd>{data.counts.taken}</dd>
            </div>
            <div>
              <dt>Past their target</dt>
              <dd>{data.counts.overdue}</dd>
            </div>
          </dl>
        </Card>
      )}
      <Card title="Find reports" icon={<SearchIcon />}>
        <form
          className="pc-admin__filters"
          onSubmit={(e) => {
            e.preventDefault();
            setFilters((f) => ({ ...f, page: 1, search: search.trim() }));
          }}
        >
          <SelectField label="State" value={filters.state} onChange={(state) => setFilters((f) => ({ ...f, page: 1, state }))} options={Object.entries(ABUSE_STATES).map(([value, s]) => [value, s.label] as const)} />
          <TextField label="Search" hint="A reference such as A-ABCD2345, or the full name such as shop.example.com" value={search} onChange={(e) => setSearch(e.target.value)} maxLength={253} autoComplete="off" spellCheck={false} />
          <Button type="submit">Search</Button>
        </form>
      </Card>
      <Card title="Reports" icon={<FlagIcon />}>
        {failed && <Alert tone="danger">The reports could not be loaded. Try again shortly.</Alert>}
        {data === null && !failed && <p className="pc-muted">Loading reports…</p>}
        {data !== null && (
          <>
            {data.reports.length === 0 ? (
              <p className="pc-muted">No reports here.</p>
            ) : (
              <div className="pc-table-scroll pc-table-scroll--stack">
                <table role="table" className="pc-table">
                  <caption className="pc-visually-hidden">Abuse reports</caption>
                  <thead role="rowgroup">
                    <tr role="row">
                      <th role="columnheader" scope="col">Report</th>
                      <th role="columnheader" scope="col">Address</th>
                      <th role="columnheader" scope="col">Received</th>
                      <th role="columnheader" scope="col">Take it before</th>
                      <th role="columnheader" scope="col">State</th>
                    </tr>
                  </thead>
                  <tbody role="rowgroup">
                    {data.reports.map((r) => (
                      <tr role="row" key={r.id}>
                        <td role="cell">
                          <button type="button" className="pc-link-button pc-ticket-title" onClick={() => setOpen(r.id)}>
                            {kindOf(r)}
                          </button>
                          <br />
                          <span className="pc-muted">{r.reference}</span>
                        </td>
                        <td data-label="Address" role="cell" className="pc-breakable">
                          {r.address}
                        </td>
                        <td data-label="Received" role="cell">{formatWhen(r.createdAt)}</td>
                        <td data-label="Take it before" role="cell">{r.state === 'open' ? formatWhen(r.dueAt) : 'Taken'}</td>
                        <td data-label="State" role="cell">
                          <State report={r} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
            <nav className="pc-admin__row" aria-label="Report pages">
              <Button variant="secondary" disabled={filters.page <= 1} onClick={() => setFilters((f) => ({ ...f, page: f.page - 1 }))}>
                Previous
              </Button>
              <Button variant="secondary" disabled={!data.more} onClick={() => setFilters((f) => ({ ...f, page: f.page + 1 }))}>
                Next
              </Button>
            </nav>
          </>
        )}
      </Card>
      <Modal open={adding} title="Add a report that came by email" onClose={() => setAdding(false)}>
        {adding && <AddReport csrfToken={session.csrfToken} fetchImpl={fetchImpl} onAdded={setOpen} />}
      </Modal>
    </>
  );
}

function AddReport({ csrfToken, fetchImpl, onAdded }: { csrfToken: string; fetchImpl?: typeof fetch | undefined; onAdded: (id: string) => void }) {
  const [report, setReport] = useState(EMPTY_REPORT);
  const [problem, setProblem] = useState<AbuseFailure | null>(null);
  const [busy, setBusy] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    setBusy(true);
    const result = await writeAbuseReport('', report, csrfToken, fetchImpl);
    setBusy(false);
    const added = result.kind === 'ok' ? parseAbuseReport(result.data) : null;
    if (added !== null) onAdded(added.id);
    else setProblem(result.kind === 'invalid' ? abuseFailure(result) : { message: failure(result), fields: {} });
  }

  return (
    <form className="pc-stack" onSubmit={(e) => void submit(e)} noValidate>
      <AbuseReportFields value={report} errors={problem?.fields ?? {}} onChange={setReport} forStaff />
      {problem && <Alert tone="danger">{problem.message}</Alert>}
      <div className="pc-modal__actions">
        <Button type="submit" loading={busy}>
          Add report
        </Button>
      </div>
    </form>
  );
}

function ReportPage({ id, session, fetchImpl, onOpenOrder, onBack }: { id: string; session: StaffSession; fetchImpl?: typeof fetch | undefined; onOpenOrder: (orderId: string) => void; onBack: () => void }) {
  const [report, setReport] = useState<AbuseReportDetail | null>(null);
  const [failed, setFailed] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [result, setResult] = useState('');
  const [note, setNote] = useState('');

  useEffect(() => {
    let active = true;
    void fetchAbuseReport(id, fetchImpl).then((next) => {
      if (!active) return;
      setReport(next);
      setFailed(next === null);
    });
    return () => {
      active = false;
    };
  }, [id, fetchImpl]);

  async function write(action: '/take' | '/close', body: Record<string, string>) {
    setBusy(action);
    setProblem(null);
    const answer = await writeAbuseReport(action, { id, ...body }, session.csrfToken, fetchImpl);
    setBusy(null);
    const next = answer.kind === 'ok' ? parseAbuseReport(answer.data) : null;
    if (next !== null) setReport(next);
    else setProblem(failure(answer));
  }

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>{report ? kindOf(report) : 'Report'}</h1>
          {report && (
            <p className="pc-muted">
              {report.reference}, received {formatWhen(report.createdAt)}
              {report.enteredBy !== null && ` by email, added by ${report.enteredBy}`}
            </p>
          )}
        </div>
        <Button variant="secondary" onClick={onBack}>
          All reports
        </Button>
      </div>
      {failed && <Alert tone="danger">This report could not be loaded. Try again shortly.</Alert>}
      {report === null && !failed && <p className="pc-muted">Loading report…</p>}
      {problem && <Alert tone="danger">{problem}</Alert>}
      {report && (
        <>
          <Card title="What was reported" icon={<FlagIcon />} actions={<State report={report} />}>
            <p className="pc-breakable">
              <strong>{report.address}</strong>
            </p>
            <p className="pc-breakable pc-prewrap">{report.details}</p>
            {report.state === 'open' && (
              <div className="pc-row">
                <Button loading={busy === '/take'} disabled={busy !== null} onClick={() => void write('/take', {})}>
                  Take it
                </Button>
                <span className="pc-muted">Before {formatWhen(report.dueAt)}</span>
              </div>
            )}
            {report.takenBy !== null && report.takenAt !== null && (
              <p className="pc-muted">
                Taken by {report.takenBy}, {formatWhen(report.takenAt)}
              </p>
            )}
          </Card>
          <Card title="Is it ours?" icon={<GlobeIcon />} subtitle="What we hold under this name now. Holding a domain, stopping hosting and switching DNS off are done on their own pages.">
            {report.ours.length === 0 ? (
              <p className="pc-muted">We hold nothing under this name.</p>
            ) : (
              <ul className="pc-lines">
                {report.ours.map((o) => (
                  <li key={`${o.type} ${o.name} ${o.orderId ?? ''}`} className="pc-row-between">
                    <span>
                      {o.name}
                      <br />
                      <span className="pc-muted">
                        {OURS[o.type] ?? o.type}
                        {o.type === 'hosting' && ': stop it on Hosting accounts'}
                        {o.type === 'outside_dns' && ': switch it off on Customer DNS'}
                      </span>
                    </span>
                    {o.orderId !== null && (
                      <Button size="sm" variant="secondary" aria-label={`Open the order of ${o.name}`} onClick={() => onOpenOrder(o.orderId ?? '')}>
                        Open order
                      </Button>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </Card>
          <Card title="Who reported it" icon={<UserIcon />} subtitle="Never tell the customer who reported them.">
            <p className="pc-breakable">
              {report.reporter.name} <span className="pc-muted">{report.reporter.email}</span>
            </p>
          </Card>
          {report.state === 'closed' ? (
            <Card title="Result" icon={<CheckIcon />}>
              <p>{RESULTS.find(([value]) => value === report.result)?.[1] ?? report.result}</p>
              <p className="pc-breakable pc-prewrap">{report.note}</p>
              <p className="pc-muted">
                Closed by {report.closedBy}
                {report.closedAt !== null && `, ${formatWhen(report.closedAt)}`}
              </p>
            </Card>
          ) : (
            <Card title="Close the report" icon={<CheckIcon />} subtitle="A closed report cannot be changed or opened again.">
              <form
                className="pc-stack"
                noValidate
                onSubmit={(e) => {
                  e.preventDefault();
                  void write('/close', { result, note });
                }}
              >
                <SelectField label="Result" value={result} onChange={setResult} options={[['', 'Choose one'], ...RESULTS]} />
                <TextAreaField label="Note" hint="What you saw, when, and what you did. Only staff who handle abuse see it." value={note} onChange={setNote} rows={4} maxLength={DETAILS_MAX} />
                <div>
                  <Button type="submit" loading={busy === '/close'} disabled={busy !== null || result === '' || note.trim() === ''}>
                    Close report
                  </Button>
                </div>
              </form>
            </Card>
          )}
        </>
      )}
    </>
  );
}
