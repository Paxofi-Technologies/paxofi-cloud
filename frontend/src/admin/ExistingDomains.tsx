import { useEffect, useId, useState, type FormEvent, type ReactNode } from 'react';
import { Alert, Badge, Button, Card, TextField } from '../components';
import { GlobeIcon } from '../components/icons';
import { formatWhen } from '../lib/activity';
import { describeWait, type ApiResult } from '../lib/api';
import { SharedEmailsCard } from './SharedEmails';
import { RegistrarRenewalsCard } from './RegistrarRenewals';
import { registrarName } from './registrarNames';
import { AddDomain, AssignDialog, ProposalsCard, UnassignDialog } from './ExistingDomainAssignments';
import { checkExistingDomain, closeUnpaidRenewal, fetchExistingDomains, hideExistingDomain, recordRenewalCheck, syncExistingDomains, type ExistingDomain, type ExistingDomains, type RegistrarSync, type StaffSession } from './adminApi';


const PROBLEMS: Record<string, string> = {
  credential_missing: 'No API key is saved for this registrar. Add it under API providers.',
  registrar_unauthorised: 'The registrar refused our API key. Check the key and the allowed server address.',
  rate_limited: 'The registrar asked us to slow down. We try again within the hour.',
  registrar_error: 'The registrar did not give a usable answer. We try again within the hour.',
  list_incomplete: 'The registrar sent only part of the list, so nothing was changed. We try again within the hour.',
};

const STATES = { waiting: 'Waiting for an owner', assigned: 'Assigned to a customer', hidden: 'Hidden', gone: 'No longer at the registrar' } as const;
type State = keyof typeof STATES;

/** How often the page looks again while a sync it asked for is running. */
const REFRESH_MS = 10_000;

const dateText = (iso: string): string => new Date(iso).toLocaleDateString('en-NG', { dateStyle: 'medium', timeZone: 'Africa/Lagos' });

function failure(result: ApiResult): string {
  if (result.kind === 'throttled') return `That was asked for a moment ago. Try again ${describeWait(result.retryAfterSeconds)}.`;
  if (result.kind === 'rejected' && result.code === 'permission_denied') return 'Your role cannot do this.';
  if (result.kind === 'rejected' && result.code === 'already_here') return 'A customer has this domain here already.';
  if (result.kind === 'rejected' && result.code === 'not_found') return 'Someone else already changed this domain. The list is now up to date.';
  return 'That did not work. Try again.';
}

function SyncState({ sync }: { sync: RegistrarSync }) {
  if (!sync.supported) return <Badge tone="neutral">Add by name</Badge>;
  if (sync.waiting) return <Badge tone="info">Syncing…</Badge>;
  if (sync.lastCode !== null) return <Badge tone="danger">Did not work</Badge>;
  return sync.completedAt === null ? <Badge tone="neutral">Not synced yet</Badge> : <Badge tone="success">Up to date</Badge>;
}

function Owner({ domain }: { domain: ExistingDomain }) {
  if (domain.ownerHint !== null)
    return (
      <>
        {domain.ownerHint} {domain.matched && <Badge tone="info">Matches a customer</Badge>}
      </>
    );
  return <span className="pc-muted">{domain.ownerRead ? 'None at the registrar' : 'Not read yet'}</span>;
}

function Customer({ domain }: { domain: ExistingDomain }) {
  return (
    <>
      {domain.customerName ?? <span className="pc-muted">Unknown</span>}
      {domain.customerEmail !== null && <div className="pc-small pc-muted">{domain.customerEmail}</div>}
    </>
  );
}

/**
 * Existing domains (THREAT-MODEL-EXISTING-DOMAINS.md ED-17 to ED-19): what is
 * in our registrar accounts but not yet with a PaxofiCloud customer. The
 * owner's email is only ever shown masked.
 */
export function ExistingDomainsPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const stateId = useId();
  const registrarId = useId();
  const [typed, setTyped] = useState('');
  const [filter, setFilter] = useState<{ state: State; registrar: string; search: string }>({ state: 'waiting', registrar: '', search: '' });
  const [version, setVersion] = useState(0);
  const [data, setData] = useState<ExistingDomains | 'loading' | 'failed'>('loading');
  const [busy, setBusy] = useState(false);
  const [asking, setAsking] = useState<{ kind: 'assign' | 'unassign'; domain: ExistingDomain } | null>(null);
  const [message, setMessage] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null);

  useEffect(() => {
    let live = true;
    void fetchExistingDomains(filter, fetchImpl).then((r) => {
      if (live) setData(r.kind === 'ok' ? r.data : 'failed');
    });
    return () => {
      live = false;
    };
  }, [filter, version, fetchImpl]);

  useEffect(() => {
    if (typeof data !== 'object' || !(data.registrars.some((r) => r.waiting) || data.checks.some((c) => c.result === null) || data.proposals.some((p) => p.state === 'approved'))) return undefined;
    const timer = setTimeout(() => setVersion((v) => v + 1), REFRESH_MS);
    return () => clearTimeout(timer);
  }, [data]);

  async function run(change: () => Promise<ApiResult>, done: string) {
    setBusy(true);
    setMessage(null);
    const result = await change();
    setMessage(result.kind === 'ok' ? { tone: 'success', text: done } : { tone: 'danger', text: failure(result) });
    setBusy(false);
    setVersion((v) => v + 1);
  }

  const sync = (registrar: string | null) =>
    run(
      () => syncExistingDomains(session.csrfToken, registrar, fetchImpl),
      `${registrar === null ? 'All registrars are' : `${registrarName(registrar)} is`} being synced. This page updates by itself, usually within a few minutes.`,
    );

  const hide = (domain: ExistingDomain, hidden: boolean) =>
    run(() => hideExistingDomain(session.csrfToken, domain.id, hidden, fetchImpl), hidden ? `${domain.name} is hidden.` : `${domain.name} is back in the list.`);

  const check = (registrar: string, name: string) =>
    run(() => checkExistingDomain(session.csrfToken, registrar, name, fetchImpl), `We are looking for ${name} at ${registrarName(registrar)}. The answer shows here, usually within a minute.`);

  const saved = (text: string) => {
    setAsking(null);
    setMessage({ tone: 'success', text });
    setVersion((v) => v + 1);
  };

  if (data === 'loading' || data === 'failed') {
    return (
      <>
        <Heading />
        {data === 'loading' ? <Card title="Registrars" icon={<GlobeIcon />}>Loading existing domains…</Card> : <Alert tone="danger">The existing domains could not be loaded. Refresh to try again.</Alert>}
      </>
    );
  }

  const filtered = filter.search !== '' || filter.registrar !== '';
  const nothing = filtered ? 'No domain matches your search.' : { waiting: 'No domains are waiting for an owner.', assigned: 'No domains have been given to a customer yet.', hidden: 'No hidden domains.', gone: 'No domains have left our registrar accounts.' }[filter.state];

  const assigned = filter.state === 'assigned';

  return (
    <>
      <Heading>
        {data.canManage && (
          <Button onClick={() => void sync(null)} disabled={busy}>
            Sync all registrars
          </Button>
        )}
      </Heading>
      {data.simulated && <Alert tone="info">This is a test site, so the domains below are made up. The real registrar lists are read only on the live site.</Alert>}
      {message && <Alert tone={message.tone}>{message.text}</Alert>}
      {data.canLink && data.proposals.length > 0 && <ProposalsCard proposals={data.proposals} csrfToken={session.csrfToken} fetchImpl={fetchImpl} onSaved={saved} />}
      <Card title="Registrars" icon={<GlobeIcon />}>
        <p className="pc-muted">Each registrar is synced once a day by itself. Syncing only reads; it never changes anything at the registrar.</p>
        <div className="pc-table-scroll pc-table-scroll--stack">
          <table className="pc-table" role="table" aria-label="Registrars">
            <thead role="rowgroup">
              <tr role="row">
                {['Registrar', 'State', 'Domains found', 'Last sync'].map((h) => (
                  <th key={h} role="columnheader" scope="col">
                    {h}
                  </th>
                ))}
                {data.canManage && (
                  <th role="columnheader" scope="col">
                    <span className="pc-visually-hidden">Actions</span>
                  </th>
                )}
              </tr>
            </thead>
            <tbody role="rowgroup">
              {data.registrars.map((r) => (
                <tr role="row" key={r.registrar}>
                  <td role="cell">{registrarName(r.registrar)}</td>
                  <td role="cell" data-label="State">
                    <SyncState sync={r} />
                    {r.supported && r.lastCode !== null && <p className="pc-small">{PROBLEMS[r.lastCode] ?? 'The last sync did not work.'}</p>}
                    {!r.supported && <p className="pc-small">This registrar gives us no list. Add its domains one at a time below.</p>}
                    {r.unreadable > 0 && <p className="pc-small">{r.unreadable} could not be read and {r.unreadable === 1 ? 'is' : 'are'} not in the list below.</p>}
                  </td>
                  <td role="cell" data-label="Domains found">
                    {r.completedAt === null ? '—' : r.found}
                  </td>
                  <td role="cell" data-label="Last sync">
                    {r.completedAt === null ? '—' : formatWhen(r.completedAt)}
                  </td>
                  {data.canManage && (
                    <td role="cell">
                      {r.supported && (
                        <Button variant="secondary" size="sm" onClick={() => void sync(r.registrar)} disabled={busy || r.waiting} aria-label={`Sync ${registrarName(r.registrar)} now`}>
                          Sync now
                        </Button>
                      )}
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
      <RegistrarRenewalsCard
        data={data}
        csrfToken={session.csrfToken}
        fetchImpl={fetchImpl}
        busy={busy}
        onSaved={saved}
        onClose={(u) => void run(() => closeUnpaidRenewal(session.csrfToken, u.id, fetchImpl), `${u.name} is off this list.`)}
        onChecked={(name) => void run(() => recordRenewalCheck(session.csrfToken, name, fetchImpl), `Recorded for ${registrarName(name)}. We ask again in 90 days.`)}
      />
      {data.canManage && <AddDomain registrars={data.registrars.map((r) => r.registrar)} checks={data.checks} busy={busy} onAdd={(registrar, name) => void check(registrar, name)} />}
      {data.canLink && <SharedEmailsCard emails={data.sharedEmails} csrfToken={session.csrfToken} fetchImpl={fetchImpl} onSaved={saved} />}
      <Card title="Domains" icon={<GlobeIcon />}>
        <dl className="pc-facts">
          <div>
            <dt>Waiting for an owner</dt>
            <dd>{data.counts.waiting}</dd>
          </div>
          <div>
            <dt>With an owner email</dt>
            <dd>{data.counts.withEmail}</dd>
          </div>
          <div>
            <dt>Matching a customer&apos;s email</dt>
            <dd>{data.counts.matched}</dd>
          </div>
          <div>
            <dt>Already with a customer here</dt>
            <dd>{data.counts.alreadyHere}</dd>
          </div>
          <div>
            <dt>Given to a customer</dt>
            <dd>{data.counts.assigned}</dd>
          </div>
          <div>
            <dt>Hidden</dt>
            <dd>{data.counts.hidden}</dd>
          </div>
        </dl>
        <form
          className="pc-admin__filters"
          onSubmit={(e: FormEvent) => {
            e.preventDefault();
            setFilter({ ...filter, search: typed.trim().toLowerCase() });
          }}
        >
          <TextField label="Domain contains" value={typed} onChange={(e) => setTyped(e.target.value)} autoCapitalize="none" autoComplete="off" spellCheck={false} maxLength={253} />
          <div className="pc-field">
            <label className="pc-field__label" htmlFor={stateId}>
              Show
            </label>
            <select id={stateId} className="pc-input" value={filter.state} onChange={(e) => setFilter({ ...filter, state: e.target.value as State })}>
              {Object.entries(STATES).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </select>
          </div>
          <div className="pc-field">
            <label className="pc-field__label" htmlFor={registrarId}>
              Registrar
            </label>
            <select id={registrarId} className="pc-input" value={filter.registrar} onChange={(e) => setFilter({ ...filter, registrar: e.target.value })}>
              <option value="">All registrars</option>
              {data.registrars.map((r) => (
                <option key={r.registrar} value={r.registrar}>
                  {registrarName(r.registrar)}
                </option>
              ))}
            </select>
          </div>
          <Button type="submit" variant="secondary">
            Search
          </Button>
        </form>
        {data.domains.length === 0 ? (
          <p>{nothing}</p>
        ) : (
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table className="pc-table" role="table" aria-label="Domains">
              <thead role="rowgroup">
                <tr role="row">
                  {['Domain', 'Registrar', 'Expires', assigned ? 'Customer' : 'Owner email'].map((h) => (
                    <th key={h} role="columnheader" scope="col">
                      {h}
                    </th>
                  ))}
                  {(data.canManage || data.canLink) && (
                    <th role="columnheader" scope="col">
                      <span className="pc-visually-hidden">Actions</span>
                    </th>
                  )}
                </tr>
              </thead>
              <tbody role="rowgroup">
                {data.domains.map((d) => (
                  <tr role="row" key={d.id}>
                    <td role="cell">{d.name}</td>
                    <td role="cell" data-label="Registrar">
                      {registrarName(d.registrar)}
                    </td>
                    <td role="cell" data-label="Expires">
                      {d.expiresAt === null ? 'Not given' : dateText(d.expiresAt)} {!d.active && <Badge tone="warning">Not active</Badge>} {d.renewsItself === true && <Badge tone="warning">Renews at the registrar</Badge>}
                    </td>
                    <td role="cell" data-label={assigned ? 'Customer' : 'Owner email'}>
                      {assigned ? <Customer domain={d} /> : <Owner domain={d} />}
                    </td>
                    {(data.canManage || data.canLink) && (
                      <td role="cell">
                        <div className="pc-row">
                          {data.canLink && filter.state === 'waiting' && d.active && (
                            <Button size="sm" onClick={() => setAsking({ kind: 'assign', domain: d })} aria-label={`Assign ${d.name}`}>
                              Assign
                            </Button>
                          )}
                          {data.canLink && assigned && (
                            <Button variant="secondary" size="sm" onClick={() => setAsking({ kind: 'unassign', domain: d })} aria-label={`Take out ${d.name}`}>
                              Take out
                            </Button>
                          )}
                          {data.canManage && !assigned && (
                            <Button variant="secondary" size="sm" disabled={busy} onClick={() => void check(d.registrar, d.name)} aria-label={`Sync ${d.name} now`}>
                              Sync now
                            </Button>
                          )}
                          {data.canManage && (filter.state === 'waiting' || filter.state === 'hidden') && (
                            <Button
                              variant="secondary"
                              size="sm"
                              disabled={busy}
                              onClick={() => void hide(d, filter.state === 'waiting')}
                              aria-label={`${filter.state === 'waiting' ? 'Hide' : 'Show'} ${d.name}`}
                            >
                              {filter.state === 'waiting' ? 'Hide' : 'Show again'}
                            </Button>
                          )}
                        </div>
                      </td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {data.domains.length >= data.limit && <p className="pc-small pc-muted">Only the first {data.limit} are shown. Search to find others.</p>}
        {data.canManage && filter.state === 'waiting' && <p className="pc-small pc-muted">Hide the domains that belong to Paxofi itself, so they are never given to a customer.</p>}
      </Card>
      {asking?.kind === 'assign' && <AssignDialog domain={asking.domain} csrfToken={session.csrfToken} fetchImpl={fetchImpl} onClose={() => setAsking(null)} onSaved={saved} />}
      {asking?.kind === 'unassign' && <UnassignDialog domain={asking.domain} csrfToken={session.csrfToken} fetchImpl={fetchImpl} onClose={() => setAsking(null)} onSaved={saved} />}
    </>
  );
}

function Heading({ children }: { children?: ReactNode }) {
  return (
    <div className="pc-page-header">
      <div>
        <h1>Existing domains</h1>
        <p className="pc-muted">Domains already in our registrar accounts. Assign each one to its customer, who then renews and manages it in PaxofiCloud.</p>
      </div>
      {children}
    </div>
  );
}
