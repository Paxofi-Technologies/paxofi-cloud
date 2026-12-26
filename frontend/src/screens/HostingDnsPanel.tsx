import { useEffect, useState } from 'react';
import { Alert, Button, Checkbox } from '../components';
import { describeWait, type ApiResult } from '../lib/api';
import { HOSTING_DNS_ERRORS, parseHostingPlan, previewHostingDns, setUpHostingDns, type HostingDnsPlan } from '../lib/hostingSite';
import { RecordList } from './EmailSetupPanel';

export interface HostingDnsPanelProps {
  domain: { id: string; name: string };
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onDone: () => void;
}

/** Points a domain that uses our name servers to its hosting: see the changes, then apply (THREAT-MODEL-HOSTING.md HO-38, HO-79). */
export function HostingDnsPanel({ domain, csrfToken, fetchImpl, onCancel, onDone }: HostingDnsPanelProps) {
  const [plan, setPlan] = useState<HostingDnsPlan | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const [agreed, setAgreed] = useState(false);
  const [busy, setBusy] = useState(true);

  function show(result: ApiResult, message: string | null): void {
    setBusy(false);
    setAgreed(false);
    if (result.kind !== 'ok') {
      setProblem(refusal(result));
      return;
    }
    const next = parseHostingPlan(result.data);
    setPlan(next);
    setProblem(next ? message : 'We could not load the changes. Please try again.');
  }

  useEffect(() => {
    let live = true;
    void previewHostingDns(domain.id, null, csrfToken, fetchImpl).then((r) => {
      if (live) show(r, null);
    });
    return () => {
      live = false;
    };
  }, [domain.id, csrfToken, fetchImpl]);

  async function changeMail(mail: boolean) {
    setBusy(true);
    show(await previewHostingDns(domain.id, mail, csrfToken, fetchImpl), null);
  }

  async function apply() {
    if (!plan) return;
    setBusy(true);
    setProblem(null);
    const result = await setUpHostingDns(domain.id, plan, agreed, csrfToken, fetchImpl);
    if (result.kind === 'ok') {
      onDone();
    } else if (result.kind === 'rejected' && result.code === 'dns_email_plan_changed') {
      show(await previewHostingDns(domain.id, plan.mail, csrfToken, fetchImpl), HOSTING_DNS_ERRORS.dns_email_plan_changed ?? null);
    } else {
      setBusy(false);
      setProblem(refusal(result));
    }
  }

  const movesSite = plan?.removed.some((r) => r.type !== 'MX' && r.type !== 'TXT') ?? false;
  const movesMail = plan?.removed.some((r) => r.type === 'MX') ?? false;
  return (
    <section className="pc-stack pc-dns-setup" aria-label={`Point ${domain.name} to this hosting`}>
      <h3>Point {domain.name} to this hosting</h3>
      {problem && <Alert tone="danger">{problem}</Alert>}
      {!plan && busy && <p role="status">Loading the changes…</p>}
      {plan && (
        <>
          <Checkbox label="Use the mailboxes of this hosting for email" checked={plan.mail} onChange={(e) => void changeMail(e.target.checked)} disabled={busy} />
          {plan.mailElsewhere && !plan.mail && <p className="pc-small pc-muted">Your email is set up somewhere else and stays there. Only the website moves.</p>}
          {plan.upToDate ? (
            <Alert tone="success">The records are already in place. It can take a few hours before everyone sees the change.</Alert>
          ) : (
            <p className="pc-small pc-muted">Nothing has been changed yet. Records not listed here stay as they are.</p>
          )}
          <RecordList title="Will be added" records={plan.added} domain={domain.name} />
          {plan.changed && (
            <>
              <RecordList title="SPF record now" records={[plan.changed.before]} domain={domain.name} />
              <RecordList title="SPF record after" records={[plan.changed.after]} domain={domain.name} />
              <p className="pc-small pc-muted">This record lists who may send email for you. Your current senders stay on it.</p>
            </>
          )}
          <RecordList title="Will be removed" records={plan.removed} domain={domain.name} />
          {plan.removed.length > 0 && (
            <>
              <Alert tone="warning">
                {movesSite && 'Visitors will see the website on this hosting instead of the one they see now. '}
                {movesMail && 'New email will stop arriving at your old email service, so create your mailboxes here first. '}
                {!movesSite && !movesMail && 'Only remove a record if no other service still needs it.'}
              </Alert>
              <Checkbox label="I understand. Remove these records." checked={agreed} onChange={(e) => setAgreed(e.target.checked)} disabled={busy} />
            </>
          )}
        </>
      )}
      <div className="pc-row pc-form-actions">
        <Button type="button" variant="secondary" onClick={onCancel} disabled={busy && plan !== null}>
          {plan?.upToDate ? 'Close' : 'Cancel'}
        </Button>
        {plan && !plan.upToDate && (
          <Button type="button" onClick={() => void apply()} loading={busy} disabled={plan.removed.length > 0 && !agreed}>
            Apply changes
          </Button>
        )}
      </div>
    </section>
  );
}

function refusal(result: Exclude<ApiResult, { kind: 'ok' }>): string {
  if (result.kind === 'throttled') return `You have made many DNS changes in the last hour. Please try again in ${describeWait(result.retryAfterSeconds)}.`;
  if (result.kind === 'rejected') {
    if (result.code === 'not_signed_in' || result.code === 'csrf_token_invalid') return 'Your session has ended. Please sign in again.';
    return HOSTING_DNS_ERRORS[result.code] ?? 'We could not change the records. Nothing was changed. Please try again.';
  }
  return result.kind === 'unavailable' ? 'We could not reach PaxofiCloud. Check your connection and try again.' : 'We could not change the records. Nothing was changed. Please try again.';
}
