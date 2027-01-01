import { useEffect, useId, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, Checkbox, SelectField, TextField } from '../components';
import { ReceiptIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { formatWhen } from '../lib/activity';
import { describeWait, type ApiResult } from '../lib/api';
import { formatMoney } from '../lib/money';
import {
  cancelManualCredit,
  decideManualCredit,
  fetchManualCredits,
  requestManualCredit,
  reverseManualCredit,
  type CustomerCredit,
  type ManualCredit,
  type ManualCreditList,
  type StaffSession,
} from './adminApi';
import { isStepUpCode, STEP_UP_CODE_MISSING, STEP_UP_CODE_WRONG, StepUpCodeField } from './StepUpCode';

/**
 * Staff, manual bank credit (THREAT-MODEL-PAYMENTS.md §22): money a customer
 * paid by hand into a Paxofi bank account. One member records it, another
 * adds it after finding it in our own bank statement. Taking it back also
 * needs two members. The server decides every rule again.
 */

const STATES: Record<ManualCredit['state'], { label: string; tone: Tone }> = {
  pending_approval: { label: 'Waiting for approval', tone: 'warning' },
  rejected: { label: 'Rejected', tone: 'neutral' },
  cancelled: { label: 'Cancelled', tone: 'neutral' },
  credited: { label: 'Added to credit', tone: 'success' },
  reversal_pending: { label: 'Take-back waiting', tone: 'warning' },
  reversed: { label: 'Taken back', tone: 'neutral' },
};

export const REVERSAL_REASONS = [
  ['recorded_in_error', 'Recorded in error'],
  ['returned_to_customer', 'Returned to the customer'],
  ['bank_recalled', 'Recalled by the bank'],
] as const;

type Reason = (typeof REVERSAL_REASONS)[number][0];

export type ManualTask =
  | { kind: 'record'; customer: CustomerCredit }
  | { kind: 'approve' | 'reject' | 'cancel'; credit: ManualCredit; stage: 'credit' | 'reversal' }
  | { kind: 'reverse'; credit: ManualCredit };

export function manualTitle(task: ManualTask): string {
  switch (task.kind) {
    case 'record':
      return 'Record a bank payment';
    case 'reverse':
      return 'Take the credit back';
    case 'cancel':
      return task.stage === 'credit' ? 'Cancel your request' : 'Cancel the take-back';
    case 'approve':
      return task.stage === 'credit' ? 'Add the bank payment to credit' : 'Take the credit back';
    case 'reject':
      return task.stage === 'credit' ? 'Reject the bank payment' : 'Reject the take-back';
  }
}

export function manualFailure(result: ApiResult): string {
  if (result.kind === 'throttled') return `Too many attempts. Try again ${describeWait(result.retryAfterSeconds)}.`;
  const code = result.kind === 'rejected' ? result.code : null;
  switch (code) {
    case 'step_up_failed':
      return STEP_UP_CODE_WRONG;
    case 'manual_credit_off':
      return 'Manual bank credit is switched off. Ask an operator to turn it on under Operating switches.';
    case 'bank_reference_used':
      return 'That bank reference is already on another manual credit. Check the list below; if it is a different payment, add the date to the reference and say so in the note.';
    case 'too_many_waiting':
      return 'Ten manual credits are already waiting for approval. Ask an approver to clear them first.';
    case 'manual_credit_currency':
      return 'This customer is not billed in naira, so naira cannot be added to their credit.';
    case 'own_request':
      return 'You asked for this, so another staff member must decide it.';
    case 'not_yours':
      return 'Only the staff member who asked can cancel this.';
    case 'wrong_stage':
      return 'Someone else has already acted on this. The list has been refreshed.';
    case 'not_enough_credit':
      return 'The customer has already spent part of this credit, so it cannot be taken back here. Settle the rest with the customer and record it in the note.';
    case 'not_found':
      return 'That manual credit no longer exists. The list has been refreshed.';
    case 'permission_denied':
      return 'Your roles do not allow this.';
    case 'invalid':
      return 'Check every field: the amount, a date in the last 90 days, the reference, the sender, the last 4 digits and the note.';
    default:
      return 'This could not be saved. Try again shortly.';
  }
}

/** "25,000" or "25000.50" in naira to kobo; null when it is not a plain amount. */
export function parseNaira(text: string): number | null {
  const clean = text.replace(/[,\s₦]/g, '');
  if (!/^\d{1,9}(\.\d{1,2})?$/.test(clean)) return null;
  const [whole = '0', fraction = ''] = clean.split('.');
  return Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
}

const naira = (minor: number) => formatMoney({ minor, currency: 'NGN' });

export function ManualCreditsCard({
  session,
  fetchImpl,
  version,
  onTask,
}: {
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  /** Bumped by the page after a change, so the list is read again. */
  version: number;
  onTask: (task: ManualTask) => void;
}) {
  const [list, setList] = useState<ManualCreditList | null>(null);
  const canApprove = session.permissions.includes('billing.refund.approve');

  useEffect(() => {
    let active = true;
    void fetchManualCredits(fetchImpl).then((next) => {
      if (active) setList(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, version]);

  return (
    <Card title="Bank payments recorded by staff" icon={<ReceiptIcon />} subtitle="Money customers paid by hand into a Paxofi bank account. Another staff member adds it after finding it in our own bank statement.">
      {list === null && <p className="pc-muted">Loading…</p>}
      {list !== null && list.kind !== 'loaded' && (
        <Alert tone="danger">{list.kind === 'forbidden' ? 'Your roles do not include refunds.' : list.kind === 'throttled' ? 'Too many requests. Wait a while and try again.' : 'The list could not be loaded. Try again shortly.'}</Alert>
      )}
      {list?.kind === 'loaded' && !list.enabled && (
        <Alert tone="info">Manual bank credit is switched off, so no new bank payment can be recorded or added. Requests that wait stay waiting, and a credit can still be taken back.</Alert>
      )}
      {list?.kind === 'loaded' && list.credits.length === 0 && <p className="pc-muted">No bank payments have been recorded. To record one, find the customer above.</p>}
      {list?.kind === 'loaded' && list.credits.length > 0 && (
        <div className="pc-table-scroll pc-table-scroll--stack">
          <table className="pc-table" role="table" aria-label="Bank payments recorded by staff, waiting first">
            <thead role="rowgroup">
              <tr role="row">
                {['Number', 'Customer', 'Bank payment', 'Status', 'Amount'].map((h, i) => (
                  <th key={h} scope="col" role="columnheader" className={i === 4 ? 'pc-num' : undefined}>
                    {h}
                  </th>
                ))}
                <th scope="col" role="columnheader">
                  <span className="pc-visually-hidden">Actions</span>
                </th>
              </tr>
            </thead>
            <tbody role="rowgroup">
              {list.credits.map((c) => (
                <tr role="row" key={c.id}>
                  <td role="cell">
                    <span className="pc-table__primary pc-nowrap">{c.number}</span>
                    <span className="pc-muted pc-small pc-block">
                      {formatWhen(c.requestedAt)} by {c.mine ? 'you' : (c.requestedByName ?? 'a former member')}
                    </span>
                  </td>
                  <td role="cell" data-label="Customer">
                    {c.ownerName ?? c.accountName ?? 'Unknown'}
                    <span className="pc-muted pc-small pc-block">{c.ownerEmail ?? c.accountId}</span>
                  </td>
                  <td role="cell" data-label="Bank payment">
                    <code>{c.bankReference}</code>
                    <span className="pc-muted pc-small pc-block">
                      {c.receivedOn}, from {c.senderName}, into the account ending {c.receivingLast4}
                    </span>
                    <span className="pc-small pc-block">{c.note}</span>
                  </td>
                  <td role="cell" data-label="Status">
                    <Badge tone={STATES[c.state].tone}>{STATES[c.state].label}</Badge>
                    {c.decidedByName !== null && <span className="pc-muted pc-small pc-block">Decided by {c.decidedByName}</span>}
                    {c.state === 'reversal_pending' && (
                      <span className="pc-small pc-block">
                        Asked by {c.reversalMine ? 'you' : (c.reversalRequestedByName ?? 'a former member')}: {reasonLabel(c.reversalReason)}. {c.reversalNote}
                      </span>
                    )}
                    {c.state === 'reversed' && c.reversalDecidedByName !== null && <span className="pc-muted pc-small pc-block">Taken back with {c.reversalDecidedByName}</span>}
                  </td>
                  <td role="cell" className="pc-num" data-label="Amount">
                    {naira(c.amountMinor)}
                  </td>
                  <td role="cell">
                    <RowActions credit={c} canApprove={canApprove} onTask={onTask} />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Card>
  );
}

const reasonLabel = (code: string | null): string => REVERSAL_REASONS.find(([c]) => c === code)?.[1] ?? 'No reason';

function RowActions({ credit, canApprove, onTask }: { credit: ManualCredit; canApprove: boolean; onTask: (task: ManualTask) => void }) {
  const stage = credit.state === 'reversal_pending' ? 'reversal' : 'credit';
  const mine = stage === 'credit' ? credit.mine : credit.reversalMine;
  if (credit.state === 'credited') {
    return (
      <Button variant="secondary" onClick={() => onTask({ kind: 'reverse', credit })} aria-label={`Take back ${credit.number}`}>
        Take back
      </Button>
    );
  }
  if (credit.state !== 'pending_approval' && credit.state !== 'reversal_pending') return null;
  if (mine) {
    return (
      <Button variant="secondary" onClick={() => onTask({ kind: 'cancel', credit, stage })} aria-label={`Cancel ${credit.number}`}>
        Cancel
      </Button>
    );
  }
  if (!canApprove) return <span className="pc-muted pc-small">Waits for an approver</span>;
  return (
    <span className="pc-nowrap">
      <Button onClick={() => onTask({ kind: 'approve', credit, stage })} aria-label={`Approve ${credit.number}`}>
        Approve
      </Button>{' '}
      <Button variant="secondary" onClick={() => onTask({ kind: 'reject', credit, stage })} aria-label={`Reject ${credit.number}`}>
        Reject
      </Button>
    </span>
  );
}

interface FormProps {
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onDone: (message: string) => void;
}

/** MC-1, MC-4: what the member saw on our bank statement. */
export function RecordBankPaymentForm({ customer, session, fetchImpl, onCancel, onDone }: FormProps & { customer: CustomerCredit }) {
  const [amount, setAmount] = useState('');
  const [receivedOn, setReceivedOn] = useState('');
  const [reference, setReference] = useState('');
  const [sender, setSender] = useState('');
  const [last4, setLast4] = useState('');
  const [note, setNote] = useState('');
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const noteId = useId();
  const who = customer.ownerName ?? customer.accountName;

  async function submit(event: FormEvent) {
    event.preventDefault();
    const minor = parseNaira(amount);
    if (minor === null || minor < 10_000 || minor > 500_000_000) return setError('Enter the amount in naira, from ₦100 to ₦5,000,000.');
    if (!/^\d{4}-\d{2}-\d{2}$/.test(receivedOn)) return setError('Enter the day the money arrived in our account.');
    if (reference.replace(/\s/g, '').length < 4) return setError('Enter the reference exactly as our bank statement shows it.');
    if (sender.trim().length < 2) return setError('Enter the sender’s name as our bank statement shows it.');
    if (!/^\d{4}$/.test(last4)) return setError('Enter the last 4 digits of the Paxofi account the money went into.');
    if (note.trim() === '') return setError('Say how the customer told us, so the approver can check it.');
    if (!isStepUpCode(code)) return setError(STEP_UP_CODE_MISSING);
    setSaving(true);
    setError(null);
    const result = await requestManualCredit(
      session.csrfToken,
      { account_id: customer.accountId, amount_minor: minor, received_on: receivedOn, reference, sender_name: sender.trim(), receiving_last4: last4, note: note.trim(), code },
      fetchImpl,
    );
    setSaving(false);
    setCode('');
    if (result.kind !== 'ok') return setError(manualFailure(result));
    const number = typeof (result.data as { number?: unknown } | null)?.number === 'string' ? (result.data as { number: string }).number : 'The request';
    onDone(`${number} for ${naira(minor)} to ${who} waits for another staff member to approve it.`);
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label="Record a bank payment">
      <fieldset className="pc-form-section">
        <legend>{who}</legend>
        <p>Nothing is added yet. Another staff member with refund approval must find this payment in our own bank statement first. Never go by the customer’s screenshot or receipt.</p>
        <TextField label="Amount received (₦)" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} autoComplete="off" maxLength={14} />
        <TextField label="Day it arrived" type="date" value={receivedOn} onChange={(e) => setReceivedOn(e.target.value)} hint="In the last 90 days." />
        <TextField label="Bank reference" hint="Exactly as our bank statement shows it." value={reference} onChange={(e) => setReference(e.target.value)} autoComplete="off" autoCapitalize="characters" spellCheck={false} maxLength={80} />
        <TextField label="Sender’s name" hint="As our bank statement shows it." value={sender} onChange={(e) => setSender(e.target.value)} autoComplete="off" maxLength={120} />
        <TextField label="Last 4 digits of our account it went into" inputMode="numeric" value={last4} onChange={(e) => setLast4(e.target.value.replace(/\D/g, '').slice(0, 4))} autoComplete="off" />
        <div className="pc-field">
          <label className="pc-field__label" htmlFor={noteId}>
            Note
          </label>
          <textarea id={noteId} className="pc-input" rows={3} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />
          <span className="pc-field__hint">Seen by staff on this page only. Never sent to the customer.</span>
        </div>
      </fieldset>
      <fieldset className="pc-form-section">
        <legend>Confirm</legend>
        <StepUpCodeField value={code} onChange={setCode} />
      </fieldset>
      {error && <Alert tone="danger">{error}</Alert>}
      <div className="pc-modal__actions">
        <Button variant="secondary" onClick={onCancel}>
          Cancel
        </Button>
        <Button type="submit" loading={saving}>
          Ask for approval
        </Button>
      </div>
    </form>
  );
}

/** Approve, reject, cancel or take back one manual credit. */
export function ManualDecisionForm({ task, session, fetchImpl, onCancel, onDone }: FormProps & { task: Exclude<ManualTask, { kind: 'record' }> }) {
  const [note, setNote] = useState('');
  const [reason, setReason] = useState<Reason>('recorded_in_error');
  const [checked, setChecked] = useState(false);
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const noteId = useId();
  const { credit } = task;
  const who = credit.ownerName ?? credit.accountName ?? credit.accountId;
  const approvingCredit = task.kind === 'approve' && task.stage === 'credit';
  const needsNote = task.kind !== 'cancel';

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (needsNote && note.trim() === '') return setError('Add a note, so the next person understands.');
    if (approvingCredit && !checked) return setError('Tick the box once you have found this payment in our own bank statement.');
    if (!isStepUpCode(code)) return setError(STEP_UP_CODE_MISSING);
    setSaving(true);
    setError(null);
    let result: ApiResult;
    if (task.kind === 'cancel') result = await cancelManualCredit(session.csrfToken, { id: credit.id, stage: task.stage, code }, fetchImpl);
    else if (task.kind === 'reverse') result = await reverseManualCredit(session.csrfToken, { id: credit.id, reason, note: note.trim(), code }, fetchImpl);
    else
      result = await decideManualCredit(
        session.csrfToken,
        task.kind,
        approvingCredit ? { id: credit.id, stage: task.stage, note: note.trim(), code, statement_checked: true } : { id: credit.id, stage: task.stage, note: note.trim(), code },
        fetchImpl,
      );
    setSaving(false);
    setCode('');
    if (result.kind !== 'ok') return setError(manualFailure(result));
    onDone(doneMessage(task, naira(credit.amountMinor), who));
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label={manualTitle(task)}>
      <fieldset className="pc-form-section">
        <legend>
          {credit.number}: {naira(credit.amountMinor)} to {who}
        </legend>
        <dl className="pc-facts">
          <div>
            <dt>Bank reference</dt>
            <dd>
              <code>{credit.bankReference}</code>
            </dd>
          </div>
          <div>
            <dt>Arrived</dt>
            <dd>
              {credit.receivedOn}, into the account ending {credit.receivingLast4}
            </dd>
          </div>
          <div>
            <dt>Sender</dt>
            <dd>{credit.senderName}</dd>
          </div>
          <div>
            <dt>Account ID</dt>
            <dd>
              <code>{credit.accountId}</code>
            </dd>
          </div>
        </dl>
        <p>{explain(task)}</p>
        {task.kind === 'reverse' && <SelectField label="Why" value={reason} onChange={(v) => setReason(v as Reason)} options={REVERSAL_REASONS} />}
        {approvingCredit && <Checkbox label="I found this payment in our own bank statement" checked={checked} onChange={(e) => setChecked(e.target.checked)} />}
        {needsNote && (
          <div className="pc-field">
            <label className="pc-field__label" htmlFor={noteId}>
              Note
            </label>
            <textarea id={noteId} className="pc-input" rows={3} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />
            <span className="pc-field__hint">Seen by staff on this page only. Never sent to the customer.</span>
          </div>
        )}
      </fieldset>
      <fieldset className="pc-form-section">
        <legend>Confirm</legend>
        <StepUpCodeField value={code} onChange={setCode} />
      </fieldset>
      {error && <Alert tone="danger">{error}</Alert>}
      <div className="pc-modal__actions">
        <Button variant="secondary" onClick={onCancel}>
          Back
        </Button>
        <Button type="submit" variant={task.kind === 'approve' && task.stage === 'credit' ? 'primary' : 'secondary'} loading={saving}>
          {manualTitle(task)}
        </Button>
      </div>
    </form>
  );
}

function explain(task: Exclude<ManualTask, { kind: 'record' }>): string {
  if (task.kind === 'reverse') return 'The whole amount comes off the customer’s credit once another staff member approves. If you paid the money back, do it from our bank first.';
  if (task.kind === 'cancel') return 'Your request is withdrawn. Nothing changes in the customer’s credit.';
  if (task.stage === 'credit') {
    return task.kind === 'approve'
      ? 'Open our own bank statement or internet banking and find this payment: same amount, day, reference and sender. Do not go by anything the customer sent. Check that the customer has no top-up for the same transfer.'
      : 'Nothing is added to the customer’s credit. Say why in the note.';
  }
  return task.kind === 'approve' ? 'The whole amount comes off the customer’s credit now, and the owner is told by email.' : 'The credit stays added.';
}

function doneMessage(task: Exclude<ManualTask, { kind: 'record' }>, amount: string, who: string): string {
  if (task.kind === 'reverse') return `Taking back ${amount} from ${who} waits for another staff member to approve it.`;
  if (task.kind === 'cancel') return task.stage === 'credit' ? 'Your request was cancelled.' : 'The take-back was cancelled. The credit stays added.';
  if (task.stage === 'credit') return task.kind === 'approve' ? `${amount} was added to the credit of ${who}. The owner gets a receipt.` : 'The bank payment was rejected. Nothing was added.';
  return task.kind === 'approve' ? `${amount} was taken back from ${who}. The owner is told by email.` : 'The take-back was rejected. The credit stays added.';
}
