import { useEffect, useState } from 'react';
import { Alert, Badge, Button, Card } from '../components';
import { PulseIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { formatWhen } from '../lib/activity';
import { fetchServiceStatus, requestServiceCheck, type ServiceCheckResult, type ServiceStatusResult, type ServiceStatusRow, type StaffSession } from './adminApi';

const STATUS: Record<ServiceStatusRow['status'], { label: string; tone: Tone }> = {
  down: { label: 'Down', tone: 'danger' },
  access_refused: { label: 'Access refused', tone: 'danger' },
  rate_limited: { label: 'Rate limited', tone: 'warning' },
  errors: { label: 'Recent errors', tone: 'warning' },
  working: { label: 'Working', tone: 'success' },
  idle: { label: 'Not used in 24 hours', tone: 'neutral' },
};

const OUTCOMES: Record<string, string> = {
  ok: 'OK',
  answered: 'Answered',
  auth_refused: 'Key refused',
  rate_limited: 'Too many requests',
  server_error: 'Server error',
  no_response: 'No response',
  old_data: 'Out of date',
};

const REACH_REASONS: Record<string, string> = {
  dns: 'Name did not resolve',
  non_public: 'Refused: not a public address',
  connect: 'Could not connect',
  tls: 'Secure connection failed',
  not_set_up: 'Not set up here',
};

const GROUPS: { id: ServiceStatusRow['group']; label: string }[] = [
  { id: 'registrars', label: 'Domain registrars' },
  { id: 'payments', label: 'Payments' },
  { id: 'email', label: 'Email' },
  { id: 'dns', label: 'Our DNS servers' },
  { id: 'other', label: 'Other services' },
];

const FAILED = ['auth_refused', 'rate_limited', 'server_error', 'no_response', 'old_data'];

/** How long to wait between refreshes while a Check now run is still going. */
export const CHECK_POLL_MS = 3000;

function outcome(code: string | null, http: number): string {
  if (code === null) return '';
  const label = OUTCOMES[code] ?? code;
  return http > 0 ? `${label} (${http})` : label;
}

function CheckCell({ result, pending }: { result: ServiceCheckResult | undefined; pending: boolean }) {
  if (result === undefined) return <span className="pc-muted">{pending ? 'Checking…' : '—'}</span>;
  if (result.reachable) return <Badge tone="success">{`Reachable · ${result.ms} ms`}</Badge>;
  return <Badge tone={result.reason === 'not_set_up' ? 'neutral' : 'danger'}>{REACH_REASONS[result.reason ?? ''] ?? 'Unreachable'}</Badge>;
}

/**
 * Service status (THREAT-MODEL-SERVICE-STATUS.md SS-5 to SS-8): is an outside API down right now?
 * "Recent calls" come from real traffic. "Check now" only proves the host can be reached securely.
 */
export function ServiceStatusPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const [result, setResult] = useState<ServiceStatusResult | 'loading'>('loading');
  const [sending, setSending] = useState(false);
  const [notice, setNotice] = useState<{ tone: 'info' | 'warning' | 'danger'; text: string } | null>(null);
  const [tick, setTick] = useState(0);
  const reload = () => setTick((t) => t + 1);

  useEffect(() => {
    let active = true;
    void fetchServiceStatus(fetchImpl).then((next) => {
      if (active) setResult(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, tick]);

  const loaded = result !== 'loading' && result.kind === 'loaded' ? result : null;
  const running = loaded?.check !== null && loaded?.check !== undefined && !loaded.check.finished && !loaded.check.abandoned;

  useEffect(() => {
    if (!running) return undefined;
    const timer = setTimeout(() => setTick((t) => t + 1), CHECK_POLL_MS);
    return () => clearTimeout(timer);
  }, [running, result]);

  const checkNow = async () => {
    setSending(true);
    setNotice(null);
    const sent = await requestServiceCheck(session.csrfToken, fetchImpl);
    setSending(false);
    if (sent.kind === 'ok') {
      reload();
      return;
    }
    if (sent.kind === 'throttled') {
      setNotice({ tone: 'warning', text: `Please wait ${sent.retryAfterSeconds} seconds before checking again.` });
    } else if (sent.kind === 'rejected' && sent.code === 'check_running') {
      setNotice({ tone: 'info', text: 'A check is already running.' });
      reload();
    } else {
      setNotice({ tone: 'danger', text: 'The check could not be started. Try again shortly.' });
    }
  };

  const down = loaded?.services.filter((s) => s.status === 'down' || s.status === 'access_refused') ?? [];
  const check = loaded?.check ?? null;

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Service status</h1>
          <p className="pc-muted">
            Whether the services PaxofiCloud depends on are answering. <strong>Recent calls</strong> show what our real calls saw, including keys a service refused.{' '}
            <strong>Check now</strong> asks the provider worker to reach each service securely; it sends no request and no key, so it shows the service can be reached, not
            that our account works. <strong>Our DNS servers</strong> are checked by themselves every minute, together with the age of the last DNS backup, so Check now leaves them out. Domain lookups (RDAP, WHOIS, DNS) are on Domain search, under Lookup coverage and health.
          </p>
        </div>
      </div>

      {down.length > 0 && (
        <Alert tone="danger" title={down.length === 1 ? '1 service needs attention' : `${down.length} services need attention`}>
          {down.map((s) => `${s.label}: ${STATUS[s.status].label.toLowerCase()}`).join('; ')}.
        </Alert>
      )}

      <Card
        title="Services"
        icon={<PulseIcon />}
        actions={
          <Button onClick={() => void checkNow()} loading={sending} disabled={running}>
            {running ? 'Checking…' : 'Check now'}
          </Button>
        }
      >
        {notice && <Alert tone={notice.tone}>{notice.text}</Alert>}
        {check?.startedAt && (
          <p className="pc-muted">
            {check.finished
              ? `Last Check now: ${formatWhen(check.startedAt)}.`
              : check.abandoned
                ? `The check started ${formatWhen(check.startedAt)} did not finish. Is the provider worker running?`
                : `Checking… ${check.remaining} left.`}
          </p>
        )}
        {result === 'loading' && <p className="pc-muted">Loading…</p>}
        {result !== 'loading' && result.kind === 'forbidden' && <Alert tone="danger">Your roles do not include reports.</Alert>}
        {result !== 'loading' && result.kind === 'failed' && <Alert tone="danger">The service status could not be loaded. Try again shortly.</Alert>}
        {loaded && (
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table role="table" className="pc-table pc-table--wrap">
              <caption className="pc-visually-hidden">Outside services and their status</caption>
              <thead role="rowgroup">
                <tr role="row">
                  <th role="columnheader" scope="col">Service</th>
                  <th role="columnheader" scope="col">Status</th>
                  <th role="columnheader" scope="col">Last call</th>
                  <th role="columnheader" scope="col">Last problem</th>
                  <th role="columnheader" scope="col">Last 24 hours</th>
                  <th role="columnheader" scope="col">Check now</th>
                </tr>
              </thead>
              {GROUPS.map((group) => {
                const rows = loaded.services.filter((s) => s.group === group.id);
                if (rows.length === 0) return null;
                return (
                  <tbody role="rowgroup" key={group.id}>
                    <tr role="row">
                      <th role="columnheader" scope="colgroup" colSpan={6}>
                        {group.label}
                      </th>
                    </tr>
                    {rows.map((s) => {
                      const ok = (s.day.ok ?? 0) + (s.day.answered ?? 0);
                      const failed = FAILED.reduce((n, k) => n + (s.day[k] ?? 0), 0);
                      return (
                        <tr role="row" key={s.key}>
                          <th role="rowheader" scope="row">{s.label}</th>
                          <td data-label="Status" role="cell">
                            <Badge tone={STATUS[s.status].tone}>{s.group === 'dns' && s.status === 'idle' ? 'Not checked yet' : STATUS[s.status].label}</Badge>
                            {s.outagesInRow >= 2 && <div className="pc-muted">{`${s.outagesInRow} failures in a row`}</div>}
                          </td>
                          <td data-label="Last call" role="cell">{s.lastAt ? `${formatWhen(s.lastAt)} · ${outcome(s.lastOutcome, s.lastCode)} · ${s.lastMs} ms` : <span className="pc-muted">None</span>}</td>
                          <td data-label="Last problem" role="cell">{s.lastFailAt ? `${formatWhen(s.lastFailAt)} · ${outcome(s.lastFailOutcome, s.lastFailCode)}` : <span className="pc-muted">None</span>}</td>
                          <td data-label="Last 24 hours" role="cell">{ok + failed === 0 ? <span className="pc-muted">No calls</span> : `${ok} OK · ${failed} failed`}</td>
                          <td data-label="Check now" role="cell">
                            <CheckCell result={check?.results[s.key]} pending={running && s.group !== 'dns'} />
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                );
              })}
            </table>
          </div>
        )}
      </Card>
    </>
  );
}
