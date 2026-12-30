import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, Modal, TextField } from '../components';
import { ClockIcon, GlobeIcon, ListIcon, SearchIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { formatWhen } from '../lib/activity';
import { describeWait, type ApiResult } from '../lib/api';
import { fullName, valueText } from '../lib/dns';
import { CodeForm } from './ExistingDomainAssignments';
import { changeOutsideDns, fetchCustomerDns, resendDnsChange, type CustomerDns, type CustomerDnsChange, type CustomerDnsResult, type StaffSession } from './adminApi';
import { isStepUpCode, STEP_UP_CODE_MISSING, STEP_UP_CODE_WRONG, StepUpCodeField } from './StepUpCode';

const STATES: Record<string, { label: string; tone: Tone }> = {
  queued: { label: 'Waiting', tone: 'info' },
  running: { label: 'Sending', tone: 'info' },
  retry_wait: { label: 'Will try again', tone: 'warning' },
  succeeded: { label: 'Sent', tone: 'success' },
  failed: { label: 'Refused', tone: 'danger' },
  needs_staff: { label: 'Needs staff', tone: 'danger' },
};

/** The fixed codes a change can carry, in words; the code is always shown too. */
const CODES: Record<string, string> = {
  writes_disabled: 'DNS writes are off',
  credential_missing: 'No PowerDNS key is saved',
  credential_invalid: 'Our DNS servers refused the PowerDNS key',
  transport: 'Our DNS servers could not be reached',
  provider_error: 'Our DNS servers had an error',
  rate_limited: 'Our DNS servers asked us to slow down',
  zone_missing: 'The domain is not on our DNS servers yet',
  dns_refused: 'Our DNS servers refused the record. The customer must correct it',
  worker_lost: 'The worker stopped while sending it',
  handler_error: 'Something went wrong on our side',
};

const UNAVAILABLE: Record<string, string> = {
  domain_expired: 'This domain has expired. The customer must renew it before its DNS can change.',
  outside_unverified: 'The customer has not confirmed this domain yet.',
  outside_suspended: 'Staff switched this domain off, so nothing is sent for it.',
  outside_registered_here: 'This domain is now registered with us, so its earlier outside records cannot be changed.',
  dns_elsewhere: 'This domain does not use our name servers, so its DNS is kept elsewhere and nothing can be sent for it.',
};

const RESEND_ERRORS: Record<string, string> = {
  step_up_failed: STEP_UP_CODE_WRONG,
  permission_denied: 'Your roles do not include sending DNS changes again.',
  dns_change_not_found: 'That change was not found. Search for the domain again.',
  dns_change_not_waiting: 'That change is no longer stuck. Search for the domain again to see where it is.',
  dns_change_superseded: 'The customer has made a newer change to the same record, so this one is no longer needed.',
  dns_unavailable: 'The DNS of this domain cannot be changed now: it has expired, left us, or uses other name servers.',
  domain_suspended: 'This domain is on abuse hold, so nothing is sent for it.',
};

const LOAD_ERRORS: Record<Exclude<CustomerDnsResult['kind'], 'loaded'>, string> = {
  not_held: 'That domain is not held with us. Check the spelling.',
  invalid: 'Enter a full domain name, for example example.com.',
  forbidden: 'Your roles do not include customer DNS.',
  throttled: 'Too many searches. Wait a minute and try again.',
  failed: 'The DNS could not be loaded. Try again shortly.',
};

/**
 * Admin, Customer DNS (THREAT-MODEL-PROVISIONING §4.43, PV-359 to PV-365): one
 * customer domain's records by exact name, read-only, with "Send again" for a
 * change that is stuck. Values are plain text, never links (PV-361).
 */
export function CustomerDnsPage({
  session,
  fetchImpl,
  initialName = '',
  onOpenOrder,
}: {
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  /** Set when the page is opened from a domain on an order. */
  initialName?: string | undefined;
  onOpenOrder?: ((orderId: string) => void) | undefined;
}) {
  const [name, setName] = useState(initialName);
  const [search, setSearch] = useState<{ name: string; version: number } | null>(initialName === '' ? null : { name: initialName, version: 0 });
  const [result, setResult] = useState<CustomerDnsResult | 'loading' | null>(initialName === '' ? null : 'loading');
  const [sending, setSending] = useState<CustomerDnsChange | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [switching, setSwitching] = useState(false);
  const [reason, setReason] = useState('');

  useEffect(() => {
    if (search === null) return;
    let active = true;
    void fetchCustomerDns(search.name, fetchImpl).then((next) => {
      if (active) setResult(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, search]);

  function load(next: string) {
    setResult('loading');
    setSearch((s) => ({ name: next, version: (s?.version ?? 0) + 1 }));
  }

  function find(event: FormEvent) {
    event.preventDefault();
    setNotice(null);
    const wanted = name.trim();
    if (wanted === '') {
      setSearch(null);
      setResult({ kind: 'invalid' });
      return;
    }
    load(wanted);
  }

  const loaded = result !== null && result !== 'loading' && result.kind === 'loaded' ? result.dns : null;

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Customer DNS</h1>
          <p className="pc-muted">See the DNS records a customer has set, and whether their changes reached our DNS servers. Staff cannot change a customer&apos;s records.</p>
        </div>
      </div>
      <Card title="Find a domain" icon={<SearchIcon />}>
        <form className="pc-stack" onSubmit={find}>
          <TextField
            label="Domain name"
            hint="Enter the full name. Searches are recorded in the audit log."
            value={name}
            onChange={(e) => setName(e.target.value)}
            autoComplete="off"
            autoCapitalize="none"
            spellCheck={false}
            maxLength={254}
          />
          <div className="pc-row">
            <Button type="submit">Find</Button>
          </div>
        </form>
      </Card>
      {notice !== null && <Alert tone="success">{notice}</Alert>}
      {result === 'loading' && <p className="pc-muted">Loading the DNS…</p>}
      {result !== null && result !== 'loading' && result.kind !== 'loaded' && (
        <Alert tone={result.kind === 'not_held' ? 'info' : 'danger'}>{LOAD_ERRORS[result.kind]}</Alert>
      )}
      {loaded !== null && (
        <DnsView
          dns={loaded}
          onOpenOrder={onOpenOrder}
          onResend={
            session.permissions.includes('provisioning.job.manage')
              ? (change) => {
                  setNotice(null);
                  setSending(change);
                }
              : undefined
          }
        />
      )}
      {loaded !== null && loaded.domain.outside && session.permissions.includes('service.suspend.abuse') && (
        <Card title={loaded.domain.abuseHold ? 'Switch its DNS on again' : 'Used for abuse?'} icon={<GlobeIcon />}>
          <p className="pc-muted">
            {loaded.domain.abuseHold
              ? 'A second member of staff switches it on, not the one who switched it off.'
              : 'Switch its DNS off for phishing, malware or fraud. Its website and email stop, and nobody can add the name again until it is switched on.'}
          </p>
          <div className="pc-row">
            <Button
              variant={loaded.domain.abuseHold ? 'secondary' : 'danger'}
              onClick={() => {
                setNotice(null);
                setReason('');
                setSwitching(true);
              }}
            >
              {loaded.domain.abuseHold ? 'Switch DNS on' : 'Switch DNS off'}
            </Button>
          </div>
        </Card>
      )}
      <Modal open={switching && loaded !== null} title={loaded?.domain.abuseHold ? 'Switch DNS on' : 'Switch DNS off'} description={loaded?.domain.name ?? ''} onClose={() => setSwitching(false)}>
        {switching && loaded !== null && (
          <CodeForm
            label={loaded.domain.abuseHold ? 'Switch DNS on' : 'Switch DNS off'}
            danger={!loaded.domain.abuseHold}
            ready={() => (reason.trim() === '' ? 'Write a reason.' : null)}
            send={async (code) => {
              const suspend = !loaded.domain.abuseHold;
              const answer = await changeOutsideDns(session.csrfToken, { domain_id: loaded.domain.id, suspend, reason: reason.trim(), code }, fetchImpl);
              if (answer.kind === 'ok') {
                setSwitching(false);
                setNotice(suspend ? 'Its DNS is being switched off.' : 'Its DNS is being switched on again. All its records are sent within a few minutes.');
                load(loaded.domain.name);
              }
              return answer;
            }}
            explain={outsideRefusal}
            onClose={() => setSwitching(false)}
          >
            <TextField label="Reason" hint="Kept with the domain. The customer does not see it." value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} autoComplete="off" />
          </CodeForm>
        )}
      </Modal>
      <Modal
        open={sending !== null}
        title="Send this change again"
        description="Our DNS servers get the customer's own records for this name as they stand now. No record is changed."
        onClose={() => setSending(null)}
      >
        {sending !== null && loaded !== null && (
          <ResendForm
            key={sending.id}
            label={`${sending.type} for ${fullName(sending.name, loaded.domain.name)}`}
            submit={(code) => resendDnsChange(session.csrfToken, { change_id: sending.id, code }, fetchImpl)}
            onCancel={() => setSending(null)}
            onDone={() => {
              setSending(null);
              setNotice('The change is waiting to be sent again. Search for the domain in a minute to see the result.');
              load(loaded.domain.name);
            }}
          />
        )}
      </Modal>
    </>
  );
}

function DnsView({
  dns,
  onOpenOrder,
  onResend,
}: {
  dns: CustomerDns;
  onOpenOrder?: ((orderId: string) => void) | undefined;
  onResend?: ((change: CustomerDnsChange) => void) | undefined;
}) {
  const { domain, records, changes } = dns;
  const stuck = changes.filter((c) => c.state === 'needs_staff' && !c.superseded).length;
  const offer = onResend !== undefined && changes.some((c) => c.resendable);

  return (
    <>
      <Card title={domain.name} icon={<GlobeIcon />}>
        <div className="pc-table-scroll pc-table-scroll--stack">
          <table role="table" className="pc-table">
            <caption className="pc-visually-hidden">The domain, its customer and its name servers</caption>
            <thead role="rowgroup">
              <tr role="row">
                <th role="columnheader" scope="col">Customer</th>
                <th role="columnheader" scope="col">Order</th>
                <th role="columnheader" scope="col">Expires</th>
                <th role="columnheader" scope="col">Name servers</th>
                <th role="columnheader" scope="col">Uses our DNS</th>
              </tr>
            </thead>
            <tbody role="rowgroup">
              <tr role="row">
                <td role="cell">
                  {domain.ownerName ?? <span className="pc-muted">Unknown</span>}
                  {domain.ownerEmail !== null && <div className="pc-small pc-muted">{domain.ownerEmail}</div>}
                </td>
                <td data-label="Order" role="cell">
                  {domain.orderId === null ? (
                    <span className="pc-muted">{domain.outside ? 'None, registered elsewhere' : 'None, assigned by staff'}</span>
                  ) : onOpenOrder === undefined ? (
                    domain.orderNumber
                  ) : (
                    <button type="button" className="pc-link-button" onClick={() => domain.orderId !== null && onOpenOrder(domain.orderId)}>
                      {domain.orderNumber}
                    </button>
                  )}
                </td>
                <td data-label="Expires" role="cell">{domain.expiresAt === null ? <span className="pc-muted">Not known</span> : formatWhen(domain.expiresAt)}</td>
                <td data-label="Name servers" role="cell">{domain.nameServers === null ? <span className="pc-muted">{domain.outside ? 'Set at its registrar' : 'Set at registration'}</span> : domain.nameServers.map((host) => <div key={host}>{host}</div>)}</td>
                <td data-label="Uses our DNS" role="cell">
                  <UsesOurs value={domain.usesOurs} />
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        {domain.simulated && (
          <p className="pc-small">
            <Badge tone="warning">Simulated</Badge> A test domain: nothing real is registered.
          </p>
        )}
      </Card>
      {domain.abuseHold && !domain.outside && <Alert tone="warning">This domain is on abuse hold. Open its order to see why.</Alert>}
      {domain.unavailableReason !== null && <Alert tone="info">{UNAVAILABLE[domain.unavailableReason] ?? 'The DNS of this domain cannot be changed now.'}</Alert>}
      {stuck > 0 && <Alert tone="warning">{stuck === 1 ? '1 change has' : `${stuck} changes have`} not reached our DNS servers.</Alert>}
      <Card title={`Records (${records.length})`} icon={<ListIcon />}>
        {records.length === 0 ? (
          <p className="pc-muted">This customer has not added any DNS records.</p>
        ) : (
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table role="table" className="pc-table">
              <caption className="pc-visually-hidden">The customer&apos;s DNS records</caption>
              <thead role="rowgroup">
                <tr role="row">
                  <th role="columnheader" scope="col">Name</th>
                  <th role="columnheader" scope="col">Type</th>
                  <th role="columnheader" scope="col">Value</th>
                  <th role="columnheader" scope="col">TTL</th>
                  <th role="columnheader" scope="col">Last changed</th>
                </tr>
              </thead>
              <tbody role="rowgroup">
                {records.map((r) => (
                  <tr role="row" key={r.id}>
                    <td role="cell">{fullName(r.name, domain.name)}</td>
                    <td data-label="Type" role="cell">{r.type}</td>
                    <td data-label="Value" role="cell">
                      <span className="pc-dns-value">{valueText(r)}</span>
                      {r.flagged === true && (
                        <div className="pc-small">
                          <Badge tone="warning">Check this</Badge> Points at a PaxofiCloud name that is not in use.
                        </div>
                      )}
                    </td>
                    <td data-label="TTL" role="cell">{r.ttl}</td>
                    <td data-label="Last changed" role="cell">{r.updatedAt === null ? '—' : formatWhen(r.updatedAt)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <p className="pc-small pc-muted">These are the records we hold. This page does not ask the DNS servers; whether they answer is on Service status.</p>
      </Card>
      <Card title="Latest changes" icon={<ClockIcon />}>
        {changes.length === 0 ? (
          <p className="pc-muted">No changes yet.</p>
        ) : (
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table role="table" className="pc-table">
              <caption className="pc-visually-hidden">The latest DNS changes, newest first</caption>
              <thead role="rowgroup">
                <tr role="row">
                  <th role="columnheader" scope="col">When</th>
                  <th role="columnheader" scope="col">Name</th>
                  <th role="columnheader" scope="col">Type</th>
                  <th role="columnheader" scope="col">Result</th>
                  {offer && <th role="columnheader" scope="col">Action</th>}
                </tr>
              </thead>
              <tbody role="rowgroup">
                {changes.map((c) => (
                  <tr role="row" key={c.id}>
                    <td role="cell">{formatWhen(c.requestedAt)}</td>
                    <td data-label="Name" role="cell">{fullName(c.name, domain.name)}</td>
                    <td data-label="Type" role="cell">{c.type}</td>
                    <td data-label="Result" role="cell">
                      <ChangeState change={c} />
                    </td>
                    {offer && (
                      <td data-label="Action" role="cell">
                        {c.resendable && (
                          <Button variant="secondary" size="sm" aria-label={`Send again: ${c.type} for ${fullName(c.name, domain.name)}`} onClick={() => onResend(c)}>
                            Send again
                          </Button>
                        )}
                      </td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </>
  );
}

function UsesOurs({ value }: { value: CustomerDns['domain']['usesOurs'] }) {
  if (value === 'all') return <Badge tone="success">Yes</Badge>;
  if (value === 'some') return <Badge tone="warning">Partly</Badge>;
  if (value === 'none') {
    return (
      <>
        <Badge tone="neutral">No</Badge>
        <div className="pc-small pc-muted">These records are not in use.</div>
      </>
    );
  }
  return <span className="pc-muted">Not recorded</span>;
}

function ChangeState({ change }: { change: CustomerDnsChange }) {
  if (change.state === 'needs_staff' && change.superseded) return <Badge tone="neutral">Replaced by a newer change</Badge>;
  const state = STATES[change.state];
  return (
    <>
      <Badge tone={state?.tone ?? 'neutral'}>{state?.label ?? 'Unknown'}</Badge>
      {change.code !== null && change.state !== 'succeeded' && (
        <div className="pc-small pc-muted">
          {CODES[change.code] !== undefined && `${CODES[change.code]} · `}
          <code>{change.code}</code>
        </div>
      )}
    </>
  );
}

const OUTSIDE_ERRORS: Record<string, string> = {
  step_up_failed: STEP_UP_CODE_WRONG,
  permission_denied: 'Your roles do not include abuse actions.',
  domain_not_found: 'That domain is no longer here. Search for it again.',
  outside_not_changed: 'It was not changed. It may be done already, or you are the one who switched it off: another member must switch it on.',
};

function outsideRefusal(result: ApiResult): string {
  if (result.kind === 'throttled') return `Too many tries. Try again in ${describeWait(result.retryAfterSeconds)}.`;
  return (result.kind === 'rejected' ? OUTSIDE_ERRORS[result.code] : undefined) ?? 'It could not be changed. Try again shortly.';
}

function resendRefusal(result: ApiResult): string {
  if (result.kind === 'throttled') return `Too many tries. Try again in ${describeWait(result.retryAfterSeconds)}.`;
  return (result.kind === 'rejected' ? RESEND_ERRORS[result.code] : undefined) ?? 'The change could not be sent again. Try again shortly.';
}

function ResendForm({ label, submit: send, onCancel, onDone }: { label: string; submit: (code: string) => Promise<ApiResult>; onCancel: () => void; onDone: () => void }) {
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await send(code);
    setSaving(false);
    setCode('');
    if (result.kind === 'ok') onDone();
    else setError(resendRefusal(result));
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label={`Send again: ${label}`}>
      <fieldset className="pc-form-section">
        <legend>{label}</legend>
        <StepUpCodeField value={code} onChange={setCode} />
      </fieldset>
      {error !== null && <Alert tone="danger">{error}</Alert>}
      <div className="pc-modal__actions">
        <Button variant="secondary" onClick={onCancel}>
          Cancel
        </Button>
        <Button type="submit" loading={saving}>
          Send again
        </Button>
      </div>
    </form>
  );
}
