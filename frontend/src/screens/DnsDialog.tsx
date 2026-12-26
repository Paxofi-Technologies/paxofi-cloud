import { useEffect, useId, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Modal, TextField } from '../components';
import { describeWait } from '../lib/api';
import {
  blankDraft,
  CAA_TAGS,
  deleteRecord,
  DNS_ERRORS,
  draftOf,
  fetchZone,
  fieldErrors,
  fullName,
  parseZone,
  RECORD_TYPES,
  recordBody,
  saveRecord,
  TYPE_FIELDS,
  UNAVAILABLE_TEXT,
  valueText,
  zoneProblem,
  type DnsRecord,
  type DnsZone,
  type RecordDraft,
  type RecordType,
} from '../lib/dns';
import { EmailSetupPanel } from './EmailSetupPanel';

export interface DnsDialogProps {
  domain: { id: string; name: string } | null;
  csrfToken: string;
  /** Whether the role may change records (domains.manage); the server refuses otherwise. */
  canManage: boolean;
  fetchImpl?: typeof fetch | undefined;
  onClose: () => void;
}

const VALUE_LABELS: Readonly<Record<RecordType, string>> = {
  A: 'IPv4 address',
  AAAA: 'IPv6 address',
  CNAME: 'Points to (host name)',
  MX: 'Mail server',
  TXT: 'Text',
  SRV: 'Target host',
  CAA: 'Value',
};

const VALUE_HINTS: Readonly<Record<RecordType, string>> = {
  A: 'For example 192.0.2.10',
  AAAA: 'For example 2001:db8::10',
  CNAME: 'For example shops.myhost.net',
  MX: 'For example mail.myhost.net, or a single dot for "this domain takes no email"',
  TXT: 'Up to 2048 characters, such as a verification code or an SPF rule',
  SRV: 'For example sip.myhost.net',
  CAA: 'For issue: the certificate authority, such as letsencrypt.org. For iodef: a mailto: or https:// address',
};

type Errors = Partial<Record<keyof RecordDraft, string>>;

/**
 * The DNS records of one domain (domain management threat model DM-2,
 * DM-14, DM-15). Each change is saved here at once and reaches our DNS
 * servers a moment later; records only answer for the domain while it uses
 * PaxofiCloud name servers.
 */
export function DnsDialog({ domain, csrfToken, canManage, fetchImpl, onClose }: DnsDialogProps) {
  const typeId = useId();
  const tagId = useId();
  const flagsId = useId();
  const [zone, setZone] = useState<DnsZone | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [editing, setEditing] = useState<string | null>(null);
  const [draft, setDraft] = useState<RecordDraft>(() => blankDraft());
  const [errors, setErrors] = useState<Errors>({});
  const [problem, setProblem] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [deleting, setDeleting] = useState<DnsRecord | null>(null);
  const [busy, setBusy] = useState(false);
  const [emailOpen, setEmailOpen] = useState(false);
  const domainId = domain?.id ?? null;

  useEffect(() => {
    if (domainId === null) return;
    let active = true;
    void fetchZone(domainId, fetchImpl).then((result) => {
      if (!active) return;
      if (result.kind === 'ok') setZone(result.zone);
      else setLoadError(result.message);
    });
    return () => {
      active = false;
    };
  }, [domainId, fetchImpl]);

  const [shownFor, setShownFor] = useState<string | null>(null);
  // A new domain opens a fresh dialog (state adjusted during render, not in an effect).
  if (domainId !== shownFor) {
    setShownFor(domainId);
    setZone(null);
    setLoadError(null);
    setEditing(null);
    setDraft(blankDraft());
    setErrors({});
    setProblem(null);
    setNotice(null);
    setDeleting(null);
    setEmailOpen(false);
  }

  const editable = canManage && zone !== null && zone.editable;

  function refused(result: Exclude<Awaited<ReturnType<typeof saveRecord>>, { kind: 'ok' }>): void {
    if (result.kind === 'invalid') {
      setErrors(fieldErrors(result.errors));
      setProblem('Check the highlighted fields.');
    } else if (result.kind === 'throttled') setProblem(`You have made many DNS changes in the last hour. Please try again in ${describeWait(result.retryAfterSeconds)}.`);
    else if (result.kind === 'rejected') {
      if (result.code === 'not_signed_in' || result.code === 'csrf_token_invalid') setProblem('Your session has ended. Please sign in again.');
      else setProblem(DNS_ERRORS[result.code] ?? 'We could not save this change. Please try again.');
      if (result.code === 'dns_record_not_found' && domainId !== null) {
        void fetchZone(domainId, fetchImpl).then((fresh) => fresh.kind === 'ok' && setZone(fresh.zone));
      }
    } else setProblem('We could not reach PaxofiCloud. Check your connection and try again.');
  }

  function accepted(data: unknown, message: string): void {
    const updated = parseZone((data as { zone?: unknown } | null)?.zone);
    if (updated) setZone(updated);
    setNotice(message);
    setEditing(null);
    setDraft(blankDraft(draft.type));
    setErrors({});
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!domain || !editable) return;
    setProblem(null);
    setNotice(null);
    const checked = recordBody(draft);
    if ('errors' in checked) {
      setErrors(checked.errors);
      return;
    }
    setErrors({});
    setBusy(true);
    const result = await saveRecord(domain.id, editing, checked.body, csrfToken, fetchImpl);
    setBusy(false);
    if (result.kind === 'ok') accepted(result.data, editing === null ? 'Record added. It reaches our DNS servers within a few minutes.' : 'Record saved. The change reaches our DNS servers within a few minutes.');
    else refused(result);
  }

  async function confirmDelete() {
    if (!domain || !deleting) return;
    setProblem(null);
    setNotice(null);
    setBusy(true);
    const result = await deleteRecord(domain.id, deleting.id, csrfToken, fetchImpl);
    setBusy(false);
    const name = fullName(deleting.name, domain.name);
    setDeleting(null);
    if (result.kind === 'ok') accepted(result.data, `The ${deleting.type} record for ${name} was removed.`);
    else refused(result);
  }

  function setType(type: RecordType) {
    setDraft((d) => ({ ...blankDraft(type), name: d.name, value: d.value, ttl: d.ttl }));
    setErrors({});
  }

  const fields = TYPE_FIELDS[draft.type];
  const full = zone !== null && zone.records.length >= zone.maxRecords;

  return (
    <Modal
      open={domain !== null}
      size="lg"
      title={`DNS records for ${domain?.name ?? ''}`}
      description="These records decide where this domain's website, email and other services point. They only take effect while the domain uses PaxofiCloud name servers."
      onClose={() => {
        if (!busy) onClose();
      }}
    >
      <div className="pc-stack">
        {loadError && <Alert tone="danger">{loadError}</Alert>}
        {domain && zone === null && !loadError && (
          <p className="pc-muted" role="status">
            Loading…
          </p>
        )}
        {notice && <Alert tone="success">{notice}</Alert>}
        {problem && <Alert tone="danger">{problem}</Alert>}
        {zone && zone.unavailableReason && <Alert tone="warning">{UNAVAILABLE_TEXT[zone.unavailableReason] ?? DNS_ERRORS.dns_unavailable}</Alert>}
        {zone && zoneProblem(zone) && <Alert tone="warning">{zoneProblem(zone)}</Alert>}
        {zone && zone.records.some((r) => r.flagged) && (
          <Alert tone="warning">
            A record marked “Check this” points at a PaxofiCloud name that is not in use. Change or remove it, or
            someone else could receive that traffic later.
          </Alert>
        )}
        {zone?.pending && (
          <p className="pc-small pc-muted" role="status">
            Sending your latest changes to our DNS servers…
          </p>
        )}

        {zone && zone.records.length === 0 && <p className="pc-muted">This domain has no DNS records yet.</p>}
        {zone && zone.records.length > 0 && domain && (
          <div className="pc-table-scroll pc-table-scroll--stack pc-table-scroll--stack-narrow">
            <table className="pc-table" role="table">
              <thead role="rowgroup">
                <tr role="row">
                  <th scope="col" role="columnheader">Name</th>
                  <th scope="col" role="columnheader">Type</th>
                  <th scope="col" role="columnheader">Value</th>
                  <th scope="col" role="columnheader">TTL</th>
                  {editable && (
                    <th scope="col" role="columnheader">
                      <span className="pc-visually-hidden">Change</span>
                    </th>
                  )}
                </tr>
              </thead>
              <tbody role="rowgroup">
                {zone.records.map((r) => (
                  <tr role="row" key={r.id}>
                    <td role="cell">{fullName(r.name, domain.name)}</td>
                    <td role="cell" data-label="Type">{r.type}</td>
                    <td role="cell" className="pc-dns-value" data-label="Value">
                      {valueText(r)}
                      {r.flagged && (
                        <>
                          {' '}
                          <Badge tone="warning">Check this</Badge>
                        </>
                      )}
                    </td>
                    <td role="cell" data-label="TTL">{r.ttl}</td>
                    {editable && (
                      <td role="cell">
                        <div className="pc-row pc-row--tight">
                          <Button
                            variant="ghost"
                            size="sm"
                            aria-label={`Edit ${r.type} record for ${fullName(r.name, domain.name)}`}
                            disabled={busy}
                            onClick={() => {
                              setEditing(r.id);
                              setEmailOpen(false);
                              setDraft(draftOf(r));
                              setErrors({});
                              setProblem(null);
                              setNotice(null);
                            }}
                          >
                            Edit
                          </Button>
                          <Button
                            variant="ghost"
                            size="sm"
                            aria-label={`Delete ${r.type} record for ${fullName(r.name, domain.name)}`}
                            disabled={busy}
                            onClick={() => setDeleting(r)}
                          >
                            Delete
                          </Button>
                        </div>
                      </td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        {deleting && domain && (
          <Alert tone="warning">
            <div className="pc-stack">
              <p>
                Delete the {deleting.type} record for {fullName(deleting.name, domain.name)} ({valueText(deleting)})?
              </p>
              <div className="pc-row">
                <Button variant="secondary" size="sm" onClick={() => setDeleting(null)} disabled={busy}>
                  Keep it
                </Button>
                <Button size="sm" onClick={() => void confirmDelete()} loading={busy}>
                  Delete record
                </Button>
              </div>
            </div>
          </Alert>
        )}

        {zone && !canManage && <p className="pc-small pc-muted">Your role can view these records. An owner, admin or technical member can change them.</p>}

        {editable && domain && emailOpen && (
          <EmailSetupPanel
            key={domain.id}
            domain={domain}
            csrfToken={csrfToken}
            fetchImpl={fetchImpl}
            onBusy={setBusy}
            onCancel={() => setEmailOpen(false)}
            onDone={(data, message) => {
              setEmailOpen(false);
              setProblem(null);
              accepted(data, message);
            }}
          />
        )}
        {editable && !emailOpen && editing === null && (
          <div className="pc-row">
            <Button
              type="button"
              variant="secondary"
              disabled={busy}
              onClick={() => {
                setEmailOpen(true);
                setDeleting(null);
                setNotice(null);
                setProblem(null);
              }}
            >
              Set up email
            </Button>
            <span className="pc-small pc-muted">Google Workspace, Microsoft 365 or Zoho Mail, in one step.</span>
          </div>
        )}

        {editable && domain && !emailOpen && (editing !== null || !full) && (
          <form className="pc-stack" onSubmit={(e) => void submit(e)} noValidate aria-label={editing === null ? 'Add a DNS record' : 'Edit DNS record'}>
            <h3>{editing === null ? 'Add a record' : 'Edit record'}</h3>
            <div className="pc-field">
              <label className="pc-field__label" htmlFor={typeId}>
                Type
              </label>
              <select id={typeId} className="pc-input" value={draft.type} onChange={(e) => setType(RECORD_TYPES.find((t) => t === e.target.value) ?? 'A')}>
                {RECORD_TYPES.map((t) => (
                  <option key={t} value={t}>
                    {t}
                  </option>
                ))}
              </select>
            </div>
            <TextField
              label="Name"
              hint={`Leave empty for ${domain.name} itself, or enter a name such as www for www.${domain.name}`}
              autoComplete="off"
              spellCheck={false}
              maxLength={253}
              value={draft.name}
              onChange={(e) => setDraft((d) => ({ ...d, name: e.target.value }))}
              error={errors.name}
            />
            {fields.includes('flags') && (
              <div className="pc-field">
                <label className="pc-field__label" htmlFor={flagsId}>
                  Critical
                </label>
                <select id={flagsId} className="pc-input" value={draft.flags} onChange={(e) => setDraft((d) => ({ ...d, flags: e.target.value === '128' ? '128' : '0' }))}>
                  <option value="0">No (0)</option>
                  <option value="128">Yes (128)</option>
                </select>
              </div>
            )}
            {fields.includes('tag') && (
              <div className="pc-field">
                <label className="pc-field__label" htmlFor={tagId}>
                  Tag
                </label>
                <select id={tagId} className="pc-input" value={draft.tag} onChange={(e) => setDraft((d) => ({ ...d, tag: e.target.value }))}>
                  {CAA_TAGS.map((t) => (
                    <option key={t} value={t}>
                      {t}
                    </option>
                  ))}
                </select>
              </div>
            )}
            {fields.includes('priority') && (
              <TextField label="Priority" inputMode="numeric" value={draft.priority} onChange={(e) => setDraft((d) => ({ ...d, priority: e.target.value }))} error={errors.priority} />
            )}
            {fields.includes('weight') && (
              <TextField label="Weight" inputMode="numeric" value={draft.weight} onChange={(e) => setDraft((d) => ({ ...d, weight: e.target.value }))} error={errors.weight} />
            )}
            {fields.includes('port') && <TextField label="Port" inputMode="numeric" value={draft.port} onChange={(e) => setDraft((d) => ({ ...d, port: e.target.value }))} error={errors.port} />}
            <TextField
              label={VALUE_LABELS[draft.type]}
              hint={VALUE_HINTS[draft.type]}
              autoComplete="off"
              spellCheck={false}
              maxLength={2048}
              value={draft.value}
              onChange={(e) => setDraft((d) => ({ ...d, value: e.target.value }))}
              error={errors.value}
            />
            <TextField
              label="TTL (seconds)"
              hint="How long other servers may keep the answer. One hour (3600) suits most records."
              inputMode="numeric"
              value={draft.ttl}
              onChange={(e) => setDraft((d) => ({ ...d, ttl: e.target.value }))}
              error={errors.ttl}
            />
            <div className="pc-row pc-form-actions">
              {editing !== null && (
                <Button
                  type="button"
                  variant="secondary"
                  onClick={() => {
                    setEditing(null);
                    setDraft(blankDraft());
                    setErrors({});
                  }}
                  disabled={busy}
                >
                  Cancel edit
                </Button>
              )}
              <Button type="submit" loading={busy}>
                {editing === null ? 'Add record' : 'Save record'}
              </Button>
            </div>
          </form>
        )}
        {editable && full && !emailOpen && editing === null && <p className="pc-small pc-muted">{DNS_ERRORS.dns_zone_full}</p>}

        <div className="pc-row pc-form-actions">
          <Button type="button" variant="secondary" onClick={onClose} disabled={busy}>
            Close
          </Button>
        </div>
      </div>
    </Modal>
  );
}
