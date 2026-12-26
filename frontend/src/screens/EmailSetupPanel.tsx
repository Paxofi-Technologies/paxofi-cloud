import { useId, useState, type FormEvent } from 'react';
import { Alert, Button, Checkbox, TextField } from '../components';
import { describeWait, type ApiResult } from '../lib/api';
import { fullName, valueText } from '../lib/dns';
import {
  EMAIL_ERRORS,
  emailBody,
  emailFieldErrors,
  parseEmailPlan,
  previewEmail,
  PROVIDERS,
  setUpEmail,
  type EmailField,
  type EmailPlan,
  type EmailProvider,
  type EmailValues,
  type PlannedRecord,
} from '../lib/emailSetup';

export interface EmailSetupPanelProps {
  domain: { id: string; name: string };
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  onBusy: (busy: boolean) => void;
  onCancel: () => void;
  /** The server's answer, with the updated zone, and the words to show. */
  onDone: (data: unknown, message: string) => void;
}

const PROVIDER_IDS = Object.keys(PROVIDERS) as EmailProvider[];

export function RecordList({ title, records, domain }: { title: string; records: PlannedRecord[]; domain: string }) {
  const id = useId();
  if (records.length === 0) return null;
  return (
    <div>
      <h4 id={id}>{title}</h4>
      <ul className="pc-dns-plan" aria-labelledby={id}>
        {records.map((r) => (
          <li key={`${r.name}|${r.type}|${valueText({ ...r, id: '' })}`}>
            <strong>{r.type}</strong> {fullName(r.name, domain)}
            <span className="pc-dns-value">{valueText({ ...r, id: '' })}</span>
          </li>
        ))}
      </ul>
    </div>
  );
}

/** Set up Google Workspace, Microsoft 365 or Zoho Mail in one step: fill in, see the changes, apply (PV-366 to PV-373). */
export function EmailSetupPanel({ domain, csrfToken, fetchImpl, onBusy, onCancel, onDone }: EmailSetupPanelProps) {
  const providerId = useId();
  const regionId = useId();
  const [provider, setProvider] = useState<EmailProvider>('google');
  const [values, setValues] = useState<EmailValues>({});
  const [errors, setErrors] = useState<Partial<Record<EmailField, string>>>({});
  const [problem, setProblem] = useState<string | null>(null);
  const [plan, setPlan] = useState<EmailPlan | null>(null);
  const [agreed, setAgreed] = useState(false);
  const [busy, setBusyState] = useState(false);
  const label = PROVIDERS[provider].label;

  function setBusy(value: boolean) {
    setBusyState(value);
    onBusy(value);
  }

  function refused(result: Exclude<ApiResult, { kind: 'ok' }>): void {
    if (result.kind === 'invalid') {
      setPlan(null);
      setErrors(emailFieldErrors(result.errors, provider));
      setProblem('Check the highlighted fields.');
    } else if (result.kind === 'throttled') setProblem(`You have made many DNS changes in the last hour. Please try again in ${describeWait(result.retryAfterSeconds)}.`);
    else if (result.kind === 'rejected') {
      if (result.code === 'not_signed_in' || result.code === 'csrf_token_invalid') setProblem('Your session has ended. Please sign in again.');
      else setProblem(EMAIL_ERRORS[result.code] ?? 'We could not set up email. Nothing was changed. Please try again.');
    } else setProblem('We could not reach PaxofiCloud. Check your connection and try again.');
  }

  async function preview(message: string | null = null): Promise<void> {
    setProblem(message);
    setErrors({});
    setAgreed(false);
    const result = await previewEmail(domain.id, emailBody(provider, values), csrfToken, fetchImpl);
    if (result.kind !== 'ok') {
      setPlan(null);
      refused(result);
      return;
    }
    const shown = parseEmailPlan(result.data);
    setPlan(shown);
    if (!shown) setProblem('We could not load the changes. Please try again.');
  }

  async function check(event: FormEvent) {
    event.preventDefault();
    setBusy(true);
    await preview();
    setBusy(false);
  }

  async function apply() {
    if (!plan) return;
    setProblem(null);
    setBusy(true);
    const result = await setUpEmail(domain.id, emailBody(provider, values), plan.plan, agreed, csrfToken, fetchImpl);
    if (result.kind === 'ok') {
      setBusy(false);
      onDone(result.data, `${label} is set up on ${domain.name}. The records reach our DNS servers within a few minutes. Your email provider may need up to a day to notice them.`);
      return;
    }
    if (result.kind === 'rejected' && result.code === 'dns_email_plan_changed') await preview(EMAIL_ERRORS.dns_email_plan_changed);
    else refused(result);
    setBusy(false);
  }

  if (plan) {
    return (
      <section className="pc-stack pc-dns-setup" aria-label="Check the email changes">
        <h3>Check the changes for {label}</h3>
        {problem && <Alert tone="danger">{problem}</Alert>}
        {plan.upToDate ? (
          <Alert tone="success">{label} is already set up on this domain. There is nothing to change.</Alert>
        ) : (
          <p className="pc-small pc-muted">Nothing has been changed yet. Your website records are not touched.</p>
        )}
        <RecordList title="Will be added" records={plan.added} domain={domain.name} />
        {plan.changed && (
          <div className="pc-stack">
            <RecordList title="SPF record now" records={[plan.changed.before]} domain={domain.name} />
            <RecordList title="SPF record after" records={[plan.changed.after]} domain={domain.name} />
            <p className="pc-small pc-muted">This record lists who may send email for you. Your current senders stay on it.</p>
          </div>
        )}
        <RecordList title="Will be removed" records={plan.removed} domain={domain.name} />
        {plan.removed.length > 0 && (
          <>
            <Alert tone="warning">
              New email will stop arriving at your old email service. Create your mailboxes at {label} first, and save any old emails you want to keep.
            </Alert>
            <Checkbox label="I understand. Remove these records." checked={agreed} onChange={(e) => setAgreed(e.target.checked)} disabled={busy} />
          </>
        )}
        <div className="pc-row pc-form-actions">
          <Button
            type="button"
            variant="secondary"
            onClick={() => {
              setPlan(null);
              setProblem(null);
            }}
            disabled={busy}
          >
            Back
          </Button>
          {!plan.upToDate && (
            <Button type="button" onClick={() => void apply()} loading={busy} disabled={plan.removed.length > 0 && !agreed}>
              Apply changes
            </Button>
          )}
        </div>
      </section>
    );
  }

  return (
    <form className="pc-stack pc-dns-setup" onSubmit={(e) => void check(e)} noValidate aria-label="Set up email">
      <h3>Set up email</h3>
      <p className="pc-small pc-muted">Choose the company that hosts your email. We add its records for you, and you see every change before it is made.</p>
      {problem && <Alert tone="danger">{problem}</Alert>}
      <div className="pc-field">
        <label className="pc-field__label" htmlFor={providerId}>
          Email service
        </label>
        <select
          id={providerId}
          className="pc-input"
          value={provider}
          onChange={(e) => {
            setProvider(PROVIDER_IDS.find((p) => p === e.target.value) ?? 'google');
            setValues({});
            setErrors({});
            setProblem(null);
          }}
        >
          {PROVIDER_IDS.map((p) => (
            <option key={p} value={p}>
              {PROVIDERS[p].label}
            </option>
          ))}
        </select>
      </div>
      {PROVIDERS[provider].fields.map((f) =>
        f.options ? (
          <div className="pc-field" key={f.field}>
            <label className="pc-field__label" htmlFor={regionId}>
              {f.label}
            </label>
            <select
              id={regionId}
              className="pc-input"
              aria-describedby={`${regionId}-hint`}
              aria-invalid={errors[f.field] ? true : undefined}
              value={values[f.field] ?? ''}
              onChange={(e) => setValues((v) => ({ ...v, [f.field]: e.target.value }))}
            >
              <option value="">Choose</option>
              {f.options.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </select>
            <p id={`${regionId}-hint`} className={errors[f.field] ? 'pc-field__error' : 'pc-small pc-muted'}>
              {errors[f.field] ?? f.hint}
            </p>
          </div>
        ) : (
          <TextField
            key={f.field}
            label={f.label}
            hint={f.hint}
            autoComplete="off"
            spellCheck={false}
            maxLength={2048}
            required={f.required}
            value={values[f.field] ?? ''}
            onChange={(e) => setValues((v) => ({ ...v, [f.field]: e.target.value }))}
            error={errors[f.field]}
          />
        ),
      )}
      <div className="pc-row pc-form-actions">
        <Button type="button" variant="secondary" onClick={onCancel} disabled={busy}>
          Cancel
        </Button>
        <Button type="submit" loading={busy}>
          See the changes
        </Button>
      </div>
    </form>
  );
}
