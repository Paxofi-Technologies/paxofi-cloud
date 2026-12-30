import { useId, useState, type FormEvent, type ReactNode } from 'react';
import { Alert, Badge, Button, Card, Modal, TextField } from '../components';
import { ClockIcon, GlobeIcon } from '../components/icons';
import { formatWhen } from '../lib/activity';
import { describeWait, type ApiResult } from '../lib/api';
import { STEP_UP_CODE_MISSING, STEP_UP_CODE_WRONG, StepUpCodeField, isStepUpCode } from './StepUpCode';
import { assignExistingDomain, decideExistingDomain, findDomainCustomers, unassignExistingDomain, type DomainCheck, type DomainCustomer, type DomainProposal, type ExistingDomain } from './adminApi';
import { registrarName } from './registrarNames';

const PROOF_MIN = 10;
const PROOF_MAX = 500;

const REFUSED: Record<string, string> = {
  step_up_failed: STEP_UP_CODE_WRONG,
  permission_denied: 'Your role cannot do this.',
  same_staff: 'Another staff member must approve this. You can only take it back.',
  already_here: 'A customer has this domain here already.',
  proposal_pending: 'This domain already waits for approval.',
  customer_not_ready: 'This customer has not confirmed their email yet, so they cannot be given a domain.',
  domain_unavailable: 'This domain cannot be used now: it is hidden, not active, or no longer where it was. Refresh the page.',
  domain_busy: 'Something is still open for this domain: an unpaid or running renewal, a change on its way to the registrar, or an abuse hold. Finish that first.',
  already_shared: 'This email is on the list already.',
  not_found: 'Someone else already decided this. Refresh the page.',
  invalid: 'Some values are not accepted. Check them and try again.',
};

const CHECKS: Record<string, string> = {
  found: 'Found. It is in the list below.',
  not_at_registrar: 'Not in our account at this registrar.',
  credential_missing: 'No API key is saved for this registrar.',
  registrar_unauthorised: 'The registrar refused our API key.',
  rate_limited: 'The registrar asked us to slow down. Try again later.',
  registrar_error: 'The registrar did not give a usable answer. Try again later.',
};

const FAILED: Record<string, string> = {
  ...CHECKS,
  not_at_registrar: 'the registrar no longer has it',
  domain_expired: 'it has expired at the registrar',
  owner_changed: 'the owner email at the registrar is not the one you saw',
  already_here: 'a customer has it here already',
  customer_not_ready: 'the customer account is not active any more',
  domain_unavailable: 'it is hidden or no longer active',
};

/** Registrars whose owner email we can read; for the others the proof is all there is. */
const OWNER_READ = ['domainnameapi', 'namecheap', 'spaceship'];

const dateText = (iso: string | null): string => (iso === null ? 'Not given' : new Date(iso).toLocaleDateString('en-NG', { dateStyle: 'medium', timeZone: 'Africa/Lagos' }));

function refusal(result: ApiResult): string {
  if (result.kind === 'throttled') return `Too many attempts. Try again ${describeWait(result.retryAfterSeconds)}.`;
  return (result.kind === 'rejected' ? REFUSED[result.code] : undefined) ?? 'That did not work. Try again.';
}

export interface Common {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  onSaved: (text: string) => void;
}

/** ED-22: one domain at any registrar, by its name. */
export function AddDomain({ registrars, checks, busy, onAdd }: { registrars: string[]; checks: DomainCheck[]; busy: boolean; onAdd: (registrar: string, name: string) => void }) {
  const registrarId = useId();
  const [registrar, setRegistrar] = useState(registrars[0] ?? '');
  const [name, setName] = useState('');
  return (
    <Card title="Add a domain" icon={<GlobeIcon />}>
      <p className="pc-muted">For a domain that is missing from the list, at any of our registrars. We ask the registrar if it is in our account, and change nothing there.</p>
      <form
        className="pc-admin__filters"
        aria-label="Add a domain"
        onSubmit={(e: FormEvent) => {
          e.preventDefault();
          if (name.trim() !== '') onAdd(registrar, name.trim().toLowerCase());
          setName('');
        }}
      >
        <div className="pc-field">
          <label className="pc-field__label" htmlFor={registrarId}>
            Held at
          </label>
          <select id={registrarId} className="pc-input" value={registrar} onChange={(e) => setRegistrar(e.target.value)}>
            {registrars.map((r) => (
              <option key={r} value={r}>
                {registrarName(r)}
              </option>
            ))}
          </select>
        </div>
        <TextField label="Domain name" value={name} onChange={(e) => setName(e.target.value)} placeholder="example.com" autoCapitalize="none" autoComplete="off" spellCheck={false} maxLength={253} />
        <Button type="submit" variant="secondary" disabled={busy}>
          Find it
        </Button>
      </form>
      {checks.length > 0 && (
        <ul className="pc-small" aria-label="Latest answers">
          {checks.map((c) => (
            <li key={`${c.registrar} ${c.name}`}>
              <strong>{c.name}</strong> at {registrarName(c.registrar)}: {c.result === null ? 'Looking…' : (CHECKS[c.result] ?? 'No usable answer.')}
            </li>
          ))}
        </ul>
      )}
    </Card>
  );
}

export function CodeForm({ label, danger = false, ready, send, onClose, explain = refusal, children }: { label: string; danger?: boolean; ready: () => string | null; send: (code: string) => Promise<ApiResult>; onClose: () => void; explain?: (result: ApiResult) => string; children?: ReactNode }) {
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    const missing = ready() ?? (isStepUpCode(code) ? null : STEP_UP_CODE_MISSING);
    setError(missing);
    if (missing !== null) return;
    setSaving(true);
    const result = await send(code);
    setSaving(false);
    setCode('');
    if (result.kind !== 'ok') setError(explain(result));
  }

  return (
    <form className="pc-stack" onSubmit={(e) => void submit(e)} aria-label={label}>
      {children}
      <StepUpCodeField value={code} onChange={setCode} />
      {error && <Alert tone="danger">{error}</Alert>}
      <div className="pc-modal__actions">
        <Button variant="secondary" onClick={onClose}>
          Cancel
        </Button>
        <Button type="submit" variant={danger ? 'danger' : 'primary'} loading={saving}>
          {label}
        </Button>
      </div>
    </form>
  );
}

function ProofField({ label, hint, value, onChange }: { label: string; hint: string; value: string; onChange: (value: string) => void }) {
  return <TextField label={label} hint={hint} value={value} onChange={(e) => onChange(e.target.value)} maxLength={PROOF_MAX} autoComplete="off" />;
}

/** The old owner beside the customer, so a wrong match stands out. */
function Compare({ registrar, ownerHint, expiresAt, customer }: { registrar: string; ownerHint: string | null; expiresAt: string | null; customer: { name: string | null; email: string | null } | null }) {
  return (
    <div className="pc-stack">
      <dl className="pc-facts">
        <div>
          <dt>Owner email at {registrarName(registrar)}</dt>
          <dd>{ownerHint ?? 'Not known'}</dd>
        </div>
        {customer && (
          <div>
            <dt>Customer</dt>
            <dd>
              {customer.name ?? 'Unknown'}
              {customer.email !== null && <div className="pc-small">{customer.email}</div>}
            </dd>
          </div>
        )}
        <div>
          <dt>Expires</dt>
          <dd>{dateText(expiresAt)}</dd>
        </div>
      </dl>
      {!OWNER_READ.includes(registrar) && <Alert tone="warning">{registrarName(registrar)} does not give us the owner’s email, so we cannot warn the old owner. Check the proof with extra care.</Alert>}
    </div>
  );
}

export function AssignDialog({ domain, csrfToken, fetchImpl, onClose, onSaved }: Common & { domain: ExistingDomain; onClose: () => void }) {
  const [search, setSearch] = useState('');
  const [found, setFound] = useState<DomainCustomer[] | 'failed' | null>(null);
  const [customer, setCustomer] = useState<DomainCustomer | null>(null);
  const [proof, setProof] = useState('');

  async function find(event: FormEvent) {
    event.preventDefault();
    if (search.trim().length < 3) return;
    setFound((await findDomainCustomers(csrfToken, search.trim(), fetchImpl)) ?? 'failed');
  }

  async function send(code: string): Promise<ApiResult> {
    const result = await assignExistingDomain(csrfToken, { domain_id: domain.id, account_id: customer?.accountId ?? '', proof: proof.trim(), code }, fetchImpl);
    if (result.kind === 'ok') onSaved(`${domain.name} waits for another staff member to approve it.`);
    return result;
  }

  return (
    <Modal open title={`Assign ${domain.name}`} description="Give this domain to the customer it belongs to. Another staff member must approve it." onClose={onClose}>
      <div className="pc-stack">
      <Compare registrar={domain.registrar} ownerHint={domain.ownerHint} expiresAt={domain.expiresAt} customer={customer && { name: customer.ownerName, email: customer.ownerEmail }} />
      {customer === null ? (
        <>
          <form className="pc-admin__filters" aria-label="Find the customer" onSubmit={(e) => void find(e)}>
            <TextField label="Customer’s email or name" value={search} onChange={(e) => setSearch(e.target.value)} hint="At least 3 characters" autoCapitalize="none" autoComplete="off" spellCheck={false} maxLength={100} />
            <Button type="submit" variant="secondary">
              Find
            </Button>
          </form>
          {found === 'failed' && <Alert tone="danger">The customers could not be searched. Try again.</Alert>}
          {Array.isArray(found) && found.length === 0 && <p>No customer matches. They need a PaxofiCloud account first.</p>}
          {Array.isArray(found) && found.length > 0 && (
            <ul className="pc-stack" aria-label="Customers found">
              {found.map((c) => (
                <li key={c.accountId}>
                  {c.ownerName} <span className="pc-muted">{c.ownerEmail}</span>{' '}
                  {c.ready ? (
                    <Button variant="secondary" size="sm" onClick={() => setCustomer(c)} aria-label={`Choose ${c.ownerEmail}`}>
                      Choose
                    </Button>
                  ) : (
                    <Badge tone="warning">Email not confirmed</Badge>
                  )}
                </li>
              ))}
            </ul>
          )}
        </>
      ) : (
        <CodeForm label="Send for approval" ready={() => (proof.trim().length < PROOF_MIN ? 'Write what proof you saw, in at least 10 characters.' : null)} send={send} onClose={onClose}>
          <p>
            <Button variant="secondary" size="sm" onClick={() => setCustomer(null)}>
              Choose another customer
            </Button>
          </p>
          <ProofField label="Proof you saw" hint="For example the date of their bank transfer. Never write card numbers or passwords." value={proof} onChange={setProof} />
        </CodeForm>
      )}
      </div>
    </Modal>
  );
}

export function UnassignDialog({ domain, csrfToken, fetchImpl, onClose, onSaved }: Common & { domain: ExistingDomain; onClose: () => void }) {
  const [reason, setReason] = useState('');

  async function send(code: string): Promise<ApiResult> {
    const result = await unassignExistingDomain(csrfToken, { domain_id: domain.id, proof: reason.trim(), code }, fetchImpl);
    if (result.kind === 'ok') onSaved(`Taking out ${domain.name} waits for another staff member to approve it.`);
    return result;
  }

  return (
    <Modal open title={`Take out ${domain.name}`} description={`It leaves the account of ${domain.customerEmail ?? 'this customer'} once another staff member approves. Nothing changes at the registrar.`} onClose={onClose}>
      <CodeForm label="Send for approval" danger ready={() => (reason.trim().length < PROOF_MIN ? 'Write why, in at least 10 characters.' : null)} send={send} onClose={onClose}>
        <ProofField label="Why" hint="Shown to the staff member who approves it, not to the customer." value={reason} onChange={setReason} />
      </CodeForm>
    </Modal>
  );
}

function ProposalState({ proposal: p }: { proposal: DomainProposal }) {
  if (p.state === 'proposed') return <Badge tone="warning">Waiting for approval</Badge>;
  if (p.state === 'approved') return <Badge tone="info">Approved, being checked at the registrar</Badge>;
  return (
    <>
      <Badge tone="danger">Did not work</Badge>
      <p className="pc-small">Not assigned: {(p.code !== null ? FAILED[p.code] : undefined) ?? 'something went wrong'}. You can assign it again.</p>
    </>
  );
}

/** ED-11, ED-18: what waits for a second staff member, and what failed in the last week. */
export function ProposalsCard({ proposals, csrfToken, fetchImpl, onSaved }: Common & { proposals: DomainProposal[] }) {
  const [asking, setAsking] = useState<{ proposal: DomainProposal; approve: boolean } | null>(null);

  async function send(code: string): Promise<ApiResult> {
    if (!asking) return { kind: 'unavailable' };
    const { proposal, approve } = asking;
    const result = await decideExistingDomain(csrfToken, { id: proposal.id, approve, code }, fetchImpl);
    if (result.kind === 'ok') {
      setAsking(null);
      if (!approve) onSaved(`${proposal.domain}: ${proposal.mine ? 'taken back' : 'declined'}. Nothing changed.`);
      else onSaved(proposal.kind === 'link' ? `${proposal.domain} is approved. We check it at the registrar, then it shows in the customer’s account.` : `${proposal.domain} is no longer in the customer’s account.`);
    }
    return result;
  }

  const p = asking?.proposal;
  return (
    <Card title="Approvals" icon={<ClockIcon />}>
      <p className="pc-muted">Two staff members decide together: one asks, another approves.</p>
      <div className="pc-table-scroll pc-table-scroll--stack">
        <table className="pc-table" role="table" aria-label="Approvals">
          <thead role="rowgroup">
            <tr role="row">
              {['Domain', 'Customer', 'Asked by', 'State'].map((h) => (
                <th key={h} role="columnheader" scope="col">
                  {h}
                </th>
              ))}
              <th role="columnheader" scope="col">
                <span className="pc-visually-hidden">Actions</span>
              </th>
            </tr>
          </thead>
          <tbody role="rowgroup">
            {proposals.map((item) => (
              <tr role="row" key={item.id}>
                <td role="cell">
                  {item.domain}
                  <div className="pc-small pc-muted">{item.kind === 'link' ? 'Assign to customer' : 'Take out of account'}</div>
                </td>
                <td role="cell" data-label="Customer">
                  {item.customerName ?? 'Unknown'}
                  {item.customerEmail !== null && <div className="pc-small pc-muted">{item.customerEmail}</div>}
                </td>
                <td role="cell" data-label="Asked by">
                  {item.mine ? 'You' : (item.proposedByName ?? 'A former staff member')}
                  <div className="pc-small pc-muted">{formatWhen(item.proposedAt)}</div>
                </td>
                <td role="cell" data-label="State">
                  <ProposalState proposal={item} />
                </td>
                <td role="cell">
                  {item.state === 'proposed' && (
                    <div className="pc-row">
                      {!item.mine && (
                        <Button size="sm" onClick={() => setAsking({ proposal: item, approve: true })} aria-label={`Review ${item.domain}`}>
                          Review
                        </Button>
                      )}
                      <Button variant="secondary" size="sm" onClick={() => setAsking({ proposal: item, approve: false })} aria-label={`${item.mine ? 'Take back' : 'Decline'} ${item.domain}`}>
                        {item.mine ? 'Take back' : 'Decline'}
                      </Button>
                    </div>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {asking && p && (
        <Modal
          open
          title={asking.approve ? (p.kind === 'link' ? `Give ${p.domain} to this customer?` : `Take ${p.domain} out of this account?`) : `${p.mine ? 'Take back' : 'Decline'} the request for ${p.domain}?`}
          description={asking.approve ? (p.kind === 'link' ? 'The customer can then renew and manage it. We email them.' : 'The customer no longer sees it. We email them.') : 'Nothing changes for the domain or the customer.'}
          onClose={() => setAsking(null)}
        >
          <div className="pc-stack">
          <Compare registrar={p.registrar} ownerHint={p.ownerHint} expiresAt={p.expiresAt} customer={{ name: p.customerName, email: p.customerEmail }} />
          <p>
            <strong>{p.kind === 'link' ? 'Proof seen:' : 'Why:'}</strong> {p.proof}
          </p>
          <CodeForm label={asking.approve ? 'Approve' : p.mine ? 'Take back' : 'Decline'} danger={asking.approve && p.kind === 'unlink'} ready={() => null} send={send} onClose={() => setAsking(null)} />
          </div>
        </Modal>
      )}
    </Card>
  );
}
