import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, Checkbox, Modal, TextField } from '../components';
import { ClockIcon, ShieldIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { formatWhen } from '../lib/activity';
import { describeWait, type ApiResult } from '../lib/api';
import { approveMfaReset, cancelStaffMfaReset, fetchMfaResets, MFA_RESET_CHECKS, scheduleMfaReset, type MfaResetRow, type MfaResetsResult, type StaffSession } from './adminApi';
import { isStepUpCode, STEP_UP_CODE_MISSING, STEP_UP_CODE_WRONG, StepUpCodeField } from './StepUpCode';

const STATE_LABELS: Record<MfaResetRow['state'], { label: string; tone: Tone }> = {
  awaiting_approval: { label: 'Needs a second person', tone: 'info' },
  lapsed: { label: 'Not approved in time', tone: 'neutral' },
  pending: { label: 'Waiting 24 hours', tone: 'warning' },
  cancelled: { label: 'Cancelled', tone: 'neutral' },
  done: { label: 'Done', tone: 'success' },
};

const CHECK_LABELS: Record<string, string> = Object.fromEntries(MFA_RESET_CHECKS.map((c) => [c.code, c.label]));

/** Plain-language text for a refused schedule or cancel. */
export function mfaResetRefusal(result: ApiResult): string {
  switch (result.kind) {
    case 'throttled':
      return `Too many attempts. Try again in ${describeWait(result.retryAfterSeconds)}.`;
    case 'invalid':
      return 'Check the form: the exact email address, at least two checks and a ticket reference of letters, digits and dashes.';
    case 'rejected':
      switch (result.code) {
        case 'step_up_required':
          return STEP_UP_CODE_WRONG;
        case 'customer_not_found':
          return 'No active customer with two-step verification on uses that exact sign-in email.';
        case 'mfa_reset_pending':
          return 'This customer already has a reset waiting. Cancel it first if it is wrong.';
        case 'mfa_reset_not_found':
          return 'That reset is no longer waiting: it was cancelled, not approved within a day, already done, or the customer no longer uses two-step verification.';
        case 'second_person_required':
          return 'You asked for this reset, so a different member of staff must approve it.';
        case 'permission_denied':
          return 'Your roles do not include two-step resets.';
        default:
          return 'Something went wrong. Please try again.';
      }
    default:
      return 'We could not reach PaxofiCloud. Check your connection and try again.';
  }
}

/**
 * Support-led two-step reset (SRS IAM-013; THREAT-MODEL-IDENTITY §6.35). For a
 * customer who lost both the authenticator and the recovery codes. One member
 * asks and a different member approves (T-81). From approval nothing happens for
 * 24 hours: the customer is emailed a cancel link, and the reset is applied only
 * at their next password sign-in after that.
 */
export function MfaResetsPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const [result, setResult] = useState<MfaResetsResult | 'loading'>('loading');
  const [reload, setReload] = useState(0);
  const [cancelling, setCancelling] = useState<MfaResetRow | null>(null);
  const [approving, setApproving] = useState<MfaResetRow | null>(null);

  useEffect(() => {
    let active = true;
    void fetchMfaResets(fetchImpl).then((next) => {
      if (active) setResult(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, reload]);

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Two-step resets</h1>
          <p className="pc-muted">
            For a customer who lost both their authenticator app and their recovery codes. Record how you checked who they are. A different member of staff must then approve
            it within a day. Only then is the customer emailed; they have 24 hours to cancel, and the reset happens only at their next sign-in with their password after that.
          </p>
        </div>
      </div>
      <ScheduleForm session={session} fetchImpl={fetchImpl} onScheduled={() => setReload((n) => n + 1)} />
      <Card title="Last 30 days" icon={<ClockIcon />}>
        {result === 'loading' && <p className="pc-muted">Loading resets…</p>}
        {result !== 'loading' && result.kind === 'forbidden' && <Alert tone="danger">Your roles do not include two-step resets.</Alert>}
        {result !== 'loading' && result.kind === 'failed' && <Alert tone="danger">The resets could not be loaded. Try again shortly.</Alert>}
        {result !== 'loading' && result.kind === 'loaded' && result.resets.length === 0 && <p className="pc-muted">No resets in the last 30 days.</p>}
        {result !== 'loading' && result.kind === 'loaded' && result.resets.length > 0 && (
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table role="table" className="pc-table">
              <caption className="pc-visually-hidden">Two-step resets, newest first</caption>
              <thead role="rowgroup">
                <tr role="row">
                  <th role="columnheader" scope="col">Customer</th>
                  <th role="columnheader" scope="col">Checks</th>
                  <th role="columnheader" scope="col">Asked</th>
                  <th role="columnheader" scope="col">Takes effect</th>
                  <th role="columnheader" scope="col">State</th>
                </tr>
              </thead>
              <tbody role="rowgroup">
                {result.resets.map((r) => (
                  <tr role="row" key={r.id}>
                    <td role="cell">
                      <span className="pc-table__primary">{r.email}</span>
                      <br />
                      <span className="pc-small pc-muted">Ticket {r.reference}</span>
                    </td>
                    <td data-label="Checks" role="cell" className="pc-small">{r.checks.map((c) => CHECK_LABELS[c] ?? c).join('; ')}</td>
                    <td data-label="Asked" role="cell">{formatWhen(r.createdAt)}</td>
                    <td data-label="Takes effect" role="cell">{r.effectiveAt === null ? <span className="pc-muted">After approval</span> : formatWhen(r.effectiveAt)}</td>
                    <td data-label="State" role="cell">
                      <Badge tone={STATE_LABELS[r.state].tone}>{STATE_LABELS[r.state].label}</Badge>
                      {r.state === 'awaiting_approval' && r.mine && <div className="pc-small pc-muted">You asked: another member must approve.</div>}
                      {(r.state === 'pending' || r.state === 'awaiting_approval') && (
                        <div>
                          {r.state === 'awaiting_approval' && !r.mine && (
                            <>
                              <button type="button" className="pc-link-button" onClick={() => setApproving(r)}>
                                Approve
                              </button>{' '}
                            </>
                          )}
                          <button type="button" className="pc-link-button" onClick={() => setCancelling(r)}>
                            Cancel
                          </button>
                        </div>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
      <Modal
        open={approving !== null}
        title="Approve this reset"
        description="The customer is emailed now and has 24 hours to cancel. Approve only if the checks recorded are enough for you too."
        onClose={() => setApproving(null)}
      >
        {approving && (
          <ApproveForm
            reset={approving}
            session={session}
            fetchImpl={fetchImpl}
            onDone={() => {
              setApproving(null);
              setReload((n) => n + 1);
            }}
          />
        )}
      </Modal>
      <Modal open={cancelling !== null} title="Cancel this reset" description="Two-step verification stays on for the customer." onClose={() => setCancelling(null)}>
        {cancelling && (
          <CancelForm
            reset={cancelling}
            session={session}
            fetchImpl={fetchImpl}
            onDone={() => {
              setCancelling(null);
              setReload((n) => n + 1);
            }}
          />
        )}
      </Modal>
    </>
  );
}

function ScheduleForm({ session, fetchImpl, onScheduled }: { session: StaffSession; fetchImpl?: typeof fetch | undefined; onScheduled: () => void }) {
  const [email, setEmail] = useState('');
  const [checks, setChecks] = useState<string[]>([]);
  const [reference, setReference] = useState('');
  const [code, setCode] = useState('');
  const [errors, setErrors] = useState<{ checks?: string; code?: string }>({});
  const [problem, setProblem] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    const next: { checks?: string; code?: string } = {};
    if (checks.length < 2) next.checks = 'Record at least two checks.';
    if (!isStepUpCode(code)) next.code = STEP_UP_CODE_MISSING;
    setErrors(next);
    setDone(null);
    if (Object.keys(next).length > 0) return;
    setLoading(true);
    setProblem(null);
    const result = await scheduleMfaReset(session.csrfToken, { email: email.trim(), checks, reference: reference.trim(), code }, fetchImpl);
    setLoading(false);
    setCode('');
    if (result.kind === 'ok') {
      setDone('asked');
      setEmail('');
      setChecks([]);
      setReference('');
      onScheduled();
    } else {
      setProblem(mfaResetRefusal(result));
    }
  }

  return (
    <Card title="Ask for a reset" icon={<ShieldIcon />}>
      <form className="pc-stack" onSubmit={(e) => void submit(e)} noValidate>
        {done && <Alert tone="success">Asked. A different member of staff must approve it within a day; until then nothing is sent to the customer.</Alert>}
        {problem && <Alert tone="danger">{problem}</Alert>}
        <TextField
          label="Customer sign-in email"
          hint="The exact address the customer signs in with."
          type="email"
          value={email}
          onChange={(e) => setEmail(e.target.value)}
          autoComplete="off"
          spellCheck={false}
          maxLength={254}
          required
        />
        <fieldset className="pc-stack">
          <legend className="pc-field__label">How you checked who they are (at least two)</legend>
          {MFA_RESET_CHECKS.map((c) => (
            <Checkbox
              key={c.code}
              label={c.label}
              checked={checks.includes(c.code)}
              onChange={(e) => setChecks(e.target.checked ? [...checks, c.code] : checks.filter((x) => x !== c.code))}
            />
          ))}
          {errors.checks && <p className="pc-field__error">{errors.checks}</p>}
        </fieldset>
        <TextField label="Ticket reference" hint="Letters, digits and dashes, up to 32." value={reference} onChange={(e) => setReference(e.target.value)} maxLength={32} required />
        <StepUpCodeField value={code} onChange={setCode} error={errors.code} />
        <div>
          <Button type="submit" loading={loading}>
            Ask for reset
          </Button>
        </div>
      </form>
    </Card>
  );
}

function ApproveForm({ reset, session, fetchImpl, onDone }: { reset: MfaResetRow; session: StaffSession; fetchImpl?: typeof fetch | undefined; onDone: () => void }) {
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | undefined>(undefined);
  const [problem, setProblem] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setError(undefined);
    setLoading(true);
    setProblem(null);
    const result = await approveMfaReset(session.csrfToken, { id: reset.id, code }, fetchImpl);
    setLoading(false);
    setCode('');
    if (result.kind === 'ok') onDone();
    else setProblem(mfaResetRefusal(result));
  }

  return (
    <form className="pc-stack" onSubmit={(e) => void submit(e)} noValidate>
      <p>
        Reset for <strong>{reset.email}</strong>, ticket {reset.reference}. Checks recorded: {reset.checks.map((c) => CHECK_LABELS[c] ?? c).join('; ')}.
      </p>
      {problem && <Alert tone="danger">{problem}</Alert>}
      <StepUpCodeField value={code} onChange={setCode} error={error} />
      <div>
        <Button type="submit" loading={loading}>
          Approve reset
        </Button>
      </div>
    </form>
  );
}

function CancelForm({ reset, session, fetchImpl, onDone }: { reset: MfaResetRow; session: StaffSession; fetchImpl?: typeof fetch | undefined; onDone: () => void }) {
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | undefined>(undefined);
  const [problem, setProblem] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setError(undefined);
    setLoading(true);
    setProblem(null);
    const result = await cancelStaffMfaReset(session.csrfToken, { id: reset.id, code }, fetchImpl);
    setLoading(false);
    setCode('');
    if (result.kind === 'ok') onDone();
    else setProblem(mfaResetRefusal(result));
  }

  return (
    <form className="pc-stack" onSubmit={(e) => void submit(e)} noValidate>
      <p>
        Reset for <strong>{reset.email}</strong>, ticket {reset.reference}.
      </p>
      {problem && <Alert tone="danger">{problem}</Alert>}
      <StepUpCodeField value={code} onChange={setCode} error={error} />
      <div>
        <Button type="submit" variant="danger" loading={loading}>
          Cancel reset
        </Button>
      </div>
    </form>
  );
}
