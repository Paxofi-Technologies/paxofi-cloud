import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, Checkbox, TextField } from '../components';
import { PulseIcon, SearchIcon } from '../components/icons';
import { describeWait, type ApiResult } from '../lib/api';
import { formatWhen } from '../lib/activity';
import {
  fetchLookupCoverage,
  fetchLookupTest,
  startLookupTest,
  type LookupCoverageView,
  type LookupTestSource,
  type StaffSession,
} from './adminApi';

type Tone = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'accent';

export const SOURCE_LABELS: Record<string, string> = { dns: 'DNS', registrar: 'Registrar', rdap: 'RDAP', whois: 'WHOIS' };
const SOURCES = ['dns', 'registrar', 'rdap', 'whois'];

const STATUS: Record<string, { label: string; tone: Tone }> = {
  available: { label: 'Available', tone: 'success' },
  taken: { label: 'Taken', tone: 'neutral' },
  unavailable: { label: 'Not for sale', tone: 'neutral' },
  unknown: { label: 'No answer', tone: 'warning' },
  not_used: { label: 'Not used', tone: 'neutral' },
};

const VERDICTS: Record<string, { label: string; tone: Tone }> = {
  works: { label: 'Works', tone: 'success' },
  wrong: { label: 'Wrong answer', tone: 'danger' },
  reserved_name: { label: 'Test name held back', tone: 'info' },
  no_test_name: { label: 'No test name', tone: 'info' },
  no_answer: { label: 'No answer', tone: 'warning' },
  none: { label: 'None', tone: 'neutral' },
};

/** Fixed reason codes from the worker, in plain words. Unknown codes are shown as they are. */
const REASONS: Record<string, string> = {
  'dns.no_ns': 'No nameservers (proves nothing)',
  'rdap.private_extension': 'Private extension: the registry does not cover names under it',
  'whois.private_extension': 'Private extension: the registry does not cover names under it',
  'dns.not_set_up': 'DNS check not set up',
  'registrar.not_connected': 'Registrar not connected',
  'registrar.no_answer': 'Registrar gave no answer for this name',
  'registrar.premium': 'Premium name',
  'registrar.transport': 'Could not reach the registrar',
  'registrar.rate_limited': 'Registrar rate limit',
  'registrar.unauthorised': 'Registrar refused our key',
  'registrar.provider_error': 'Registrar error',
  'registrar.malformed': 'Registrar answer not understood',
  'rdap.no_server': 'IANA lists no RDAP server',
  'rdap.rate_limited': 'Our per-server limit was reached',
  'rdap.no_answer': 'No usable answer (error, timeout or rate limit)',
  'rdap.cached_unknown': 'Recently unanswered',
  'whois.no_server': 'No WHOIS server known',
  'whois.rate_limited': 'Our per-server limit was reached',
  'whois.refused': 'Server refused or rate-limited us',
  'whois.timeout': 'Timed out',
  'whois.connect_failed': 'Could not connect',
  'whois.not_resolved': 'Server name does not resolve',
  'whois.not_public': 'Server resolves to a private address (blocked)',
  'whois.empty': 'Empty reply',
};

export function reasonText(code: string | null): string {
  if (code === null) return '';
  return REASONS[code] ?? code;
}

function failure(result: ApiResult): string {
  if (result.kind === 'throttled') return `Too many tests. Try again ${describeWait(result.retryAfterSeconds)}.`;
  if (result.kind === 'rejected' && result.code === 'invalid') return 'Enter a full domain name, like paxofi.com.ng.';
  if (result.kind === 'rejected' && result.code === 'not_on_sale') return 'No registrar offers that extension. Sync domain costs first.';
  if (result.kind === 'rejected' && result.code === 'permission_denied') return 'Testing a lookup needs the Catalogue role.';
  return 'The test could not be started. Try again.';
}

/**
 * Test a lookup (THREAT-MODEL-DOMAIN-SEARCH.md DS-28): the provider worker
 * asks every source and the answer is shown once, to whoever asked. The
 * WHOIS reply is plain text in a <pre>; React escapes it, never HTML.
 */
export function TestLookupCard({
  session,
  fetchImpl,
  pollMs = 1000,
}: {
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  pollMs?: number;
}) {
  const [domain, setDomain] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | undefined>();
  const [result, setResult] = useState<{ domain: string; mode: string; sources: LookupTestSource[] } | null>(null);

  async function run(event: FormEvent) {
    event.preventDefault();
    const name = domain.trim().toLowerCase();
    if (!/^[a-z0-9-]+(\.[a-z0-9-]+)+\.?$/.test(name)) {
      setError('Enter a full domain name, like paxofi.com.ng.');
      return;
    }
    setBusy(true);
    setError(undefined);
    setResult(null);
    const started = await startLookupTest(session.csrfToken, name, fetchImpl);
    const id = started.kind === 'ok' && typeof (started.data as { id?: unknown } | null)?.id === 'string' ? (started.data as { id: string }).id : null;
    if (id === null) {
      setBusy(false);
      setError(failure(started));
      return;
    }
    // The worker answers within a few seconds; the answer is kept for 2 minutes.
    for (let i = 0; i < 30; i++) {
      await new Promise((resolve) => setTimeout(resolve, pollMs));
      const answer = await fetchLookupTest(id, fetchImpl);
      if (answer.kind === 'pending') continue;
      setBusy(false);
      if (answer.kind === 'done') setResult(answer);
      else setError('No answer came back. The provider worker may be busy or stopped; try again in a minute.');
      return;
    }
    setBusy(false);
    setError('No answer within 30 seconds. The provider worker may be busy or stopped.');
  }

  const whois = result?.sources.find((s) => s.source === 'whois');

  return (
    <Card title="Test a lookup" icon={<SearchIcon />}>
      <form onSubmit={(e) => void run(e)} className="pc-stack" noValidate>
        <p className="pc-muted pc-small">
          Asks DNS, the registrar, RDAP and WHOIS about one name, whatever the extension is set to, and shows each answer. The name is not saved or
          logged; the audit log records only the extension.
        </p>
        <div className="pc-row">
          <TextField label="Domain name" value={domain} placeholder="paxofi.com.ng" autoComplete="off" spellCheck={false} onChange={(e) => setDomain(e.target.value)} />
          <Button type="submit" loading={busy}>
            Test
          </Button>
        </div>
        {error && <Alert tone="danger">{error}</Alert>}
      </form>
      {result && (
        <div className="pc-stack">
          <p>
            <strong>{result.domain}</strong> <span className="pc-muted">· customer searches use: {result.mode === 'auto' ? 'automatic order' : `${SOURCE_LABELS[result.mode] ?? result.mode} only`}</span>
          </p>
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table role="table" className="pc-table" aria-label="Lookup test result">
              <thead role="rowgroup">
                <tr role="row">
                  <th role="columnheader" scope="col">Source</th>
                  <th role="columnheader" scope="col">Answer</th>
                  <th role="columnheader" scope="col">Server</th>
                  <th role="columnheader" scope="col">Time</th>
                  <th role="columnheader" scope="col">Note</th>
                </tr>
              </thead>
              <tbody role="rowgroup">
                {result.sources.map((s) => {
                  const status = STATUS[s.status] ?? { label: s.status, tone: 'neutral' as Tone };
                  return (
                    <tr role="row" key={s.source}>
                      <th role="rowheader" scope="row">{SOURCE_LABELS[s.source] ?? s.source}</th>
                      <td data-label="Answer" role="cell">
                        <Badge tone={status.tone}>{status.label}</Badge>
                      </td>
                      <td data-label="Server" role="cell">{s.server ?? <span className="pc-muted">—</span>}</td>
                      <td data-label="Time" role="cell">{s.status === 'not_used' ? '—' : `${s.ms} ms`}</td>
                      <td data-label="Note" role="cell">{reasonText(s.reason)}</td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
          {whois?.reply && (
            <details>
              <summary>WHOIS reply from {whois.server}</summary>
              <pre className="pc-reply" aria-label="WHOIS reply">
                {whois.reply}
              </pre>
            </details>
          )}
        </div>
      )}
    </Card>
  );
}

/**
 * Lookup coverage and health (DS-29 to DS-31): which sources can answer for
 * each extension, the last answer, the daily nic.<extension> self-test, and
 * 24-hour counts per source and server.
 */
export function LookupCoverageCard({ fetchImpl }: { fetchImpl?: typeof fetch | undefined }) {
  const [data, setData] = useState<LookupCoverageView | 'loading' | 'failed'>('loading');
  const [filter, setFilter] = useState('');
  const [problemsOnly, setProblemsOnly] = useState(false);

  useEffect(() => {
    let live = true;
    void fetchLookupCoverage(fetchImpl).then((result) => {
      if (live) setData(result.kind === 'ok' ? result.data : 'failed');
    });
    return () => {
      live = false;
    };
  }, [fetchImpl]);

  if (data === 'loading') return <Card title="Lookup coverage and health" icon={<PulseIcon />}>Loading lookup coverage…</Card>;
  if (data === 'failed')
    return (
      <Card title="Lookup coverage and health" icon={<PulseIcon />}>
        <Alert tone="danger">The lookup coverage could not be loaded. Refresh to try again.</Alert>
      </Card>
    );

  const needle = filter.trim().toLowerCase().replace(/^\./, '');
  const hasProblem = (r: LookupCoverageView['extensions'][number]) =>
    r.dnsOnly || Object.values(r.selfTest?.sources ?? {}).some((v) => v.verdict === 'wrong');
  const onSale = data.extensions.filter((r) => r.onSale);
  const dnsOnly = onSale.filter((r) => r.dnsOnly).length;
  const wrong = onSale.filter((r) => Object.values(r.selfTest?.sources ?? {}).some((v) => v.verdict === 'wrong')).length;
  const rows = data.extensions.filter((r) => (needle === '' || r.tld.includes(needle)) && (!problemsOnly || hasProblem(r)));

  return (
    <Card title="Lookup coverage and health" icon={<PulseIcon />}>
      <div className="pc-stack">
        <p className="pc-muted pc-small">
          Every day the worker checks each extension on sale with its registry's own name (nic.extension) through every source. "Works" means the
          source said taken; "Wrong answer" means it said available while another source said taken. "Test name held back" means only the
          registrar refused the name and nothing shows it in use: the registry keeps it back without registering it, so that is not a fault.
          {data.selfTest
            ? ` Current pass started ${formatWhen(data.selfTest.startedAt)}: ${data.selfTest.total - data.selfTest.pending} of ${data.selfTest.total} checked.`
            : ' The first pass has not started yet.'}
        </p>
        {dnsOnly > 0 && (
          <Alert tone="warning">
            {dnsOnly === 1 ? '1 extension on sale has' : `${dnsOnly} extensions on sale have`} no lookup server that covers its names (no RDAP or WHOIS server, or a private extension) and no registrar check.
            Searches can show those names as taken but never as available; customers can still buy them, and checkout confirms with the registrar.
          </Alert>
        )}
        {wrong > 0 && (
          <Alert tone="danger">
            {wrong === 1 ? '1 extension has' : `${wrong} extensions have`} a source that gave a wrong answer in the self-test. Set that extension to
            another source on the table above, or use Test a lookup to look closer.
          </Alert>
        )}
        <h3>Last 24 hours</h3>
        {data.registrar && (
          <p className="pc-small">
            Latest registrar check {formatWhen(data.registrar.at)}: {data.registrar.outcome === 'answered' ? 'answered' : reasonText(`registrar.${data.registrar.outcome}`)},{' '}
            {data.registrar.answered} of {data.registrar.asked} names answered.
          </p>
        )}
        {data.health.length === 0 ? (
          <p className="pc-muted">No lookups in the last 24 hours.</p>
        ) : (
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table role="table" className="pc-table" aria-label="Lookup health">
              <thead role="rowgroup">
                <tr role="row">
                  <th role="columnheader" scope="col">Source</th>
                  <th role="columnheader" scope="col">Server</th>
                  <th role="columnheader" scope="col">Answered</th>
                  <th role="columnheader" scope="col">No answer</th>
                  <th role="columnheader" scope="col">Failed</th>
                  <th role="columnheader" scope="col">Last problem</th>
                </tr>
              </thead>
              <tbody role="rowgroup">
                {data.health.map((h) => (
                  <tr role="row" key={`${h.source}|${h.server ?? ''}`}>
                    <th role="rowheader" scope="row">{SOURCE_LABELS[h.source] ?? h.source}</th>
                    <td data-label="Server" role="cell">{h.server ?? <span className="pc-muted">—</span>}</td>
                    <td data-label="Answered" role="cell">{h.answered}</td>
                    <td data-label="No answer" role="cell">{h.unknown}</td>
                    <td data-label="Failed" role="cell">{h.failed > 0 ? <Badge tone="danger">{h.failed}</Badge> : 0}</td>
                    <td data-label="Last problem" role="cell">{h.lastFailure ? `${reasonText(h.lastFailure)}${h.lastFailureAt ? `, ${formatWhen(h.lastFailureAt)}` : ''}` : ''}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <h3>Coverage per extension</h3>
        <div className="pc-row">
          <TextField label="Find an extension" value={filter} placeholder=".ng" autoComplete="off" onChange={(e) => setFilter(e.target.value)} />
          <Checkbox label="Only problems" checked={problemsOnly} onChange={() => setProblemsOnly((v) => !v)} />
        </div>
        <div className="pc-table-scroll pc-table-scroll--stack">
          <table role="table" className="pc-table" aria-label="Lookup coverage">
            <thead role="rowgroup">
              <tr role="row">
                <th role="columnheader" scope="col">Extension</th>
                <th role="columnheader" scope="col">RDAP</th>
                <th role="columnheader" scope="col">WHOIS</th>
                <th role="columnheader" scope="col">Registrar check</th>
                <th role="columnheader" scope="col">Last answer</th>
                {SOURCES.map((s) => (
                  <th role="columnheader" scope="col" key={s}>
                    Self-test: {SOURCE_LABELS[s]}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody role="rowgroup">
              {rows.slice(0, 300).map((r) => (
                <tr role="row" key={r.tld}>
                  <th role="rowheader" scope="row">
                    .{r.tld} {!r.onSale && <Badge tone="neutral">Not priced</Badge>} {r.private && <Badge tone="info">Private extension</Badge>} {r.dnsOnly && <Badge tone="danger">DNS only</Badge>}
                  </th>
                  <td data-label="RDAP" role="cell">{r.private ? <span className="pc-muted">Not used</span> : (r.rdapServer ?? <span className="pc-muted">None</span>)}</td>
                  <td data-label="WHOIS" role="cell">
                    {r.private && !r.whoisServer ? (
                      <span className="pc-muted">Not used</span>
                    ) : (
                      (r.whoisServer ?? <span className="pc-muted">{r.whoisAsked ? 'None' : 'Not learned yet'}</span>)
                    )}
                  </td>
                  <td data-label="Registrar check" role="cell">{r.registrar ? 'Yes' : <span className="pc-muted">No</span>}</td>
                  <td data-label="Last answer" role="cell">
                    {r.last ? (
                      `${SOURCE_LABELS[r.last.source] ?? r.last.source}${r.last.server ? ` (${r.last.server})` : ''}, ${formatWhen(r.last.at)}`
                    ) : (
                      <span className="pc-muted">—</span>
                    )}
                  </td>
                  {SOURCES.map((s) => {
                    const v = r.selfTest?.sources[s];
                    const verdict = v ? (VERDICTS[v.verdict] ?? { label: v.verdict, tone: 'neutral' as Tone }) : null;
                    return (
                      <td role="cell" data-label={`Self-test: ${SOURCE_LABELS[s]}`} key={s} title={v?.reason ? reasonText(v.reason) : undefined}>
                        {verdict ? <Badge tone={verdict.tone}>{verdict.label}</Badge> : <span className="pc-muted">—</span>}
                      </td>
                    );
                  })}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        {rows.length > 300 && <p className="pc-muted pc-small">Showing 300 of {rows.length}. Type to narrow the list.</p>}
      </div>
    </Card>
  );
}
