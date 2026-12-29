import { useEffect, useId, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, Modal, TextField } from '../components';
import { ReceiptIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { formatWhen } from '../lib/activity';
import { describeWait, type ApiResult } from '../lib/api';
import { formatMoney } from '../lib/money';
import { cancelRefund, decideRefund, fetchAdminRefunds, requestRefund, settleRefund, type AdminRefund, type AdminRefunds, type AdminRefundsResult, type StaffSession } from './adminApi';
import { amountToMinor } from './DomainExtensions';
import { isStepUpCode, STEP_UP_CODE_MISSING, STEP_UP_CODE_WRONG, StepUpCodeField } from './StepUpCode';

export const REFUND_STATE_LABELS: Record<string, string> = {
  pending_approval: 'Waiting for approval',
  approved: 'Approved',
  submitted: 'Sent to gateway',
  completed: 'Completed',
  failed: 'Failed',
  rejected: 'Rejected',
  cancelled: 'Cancelled',
};

const REFUND_STATE_TONES: Record<string, Tone> = {
  pending_approval: 'warning',
  approved: 'info',
  submitted: 'info',
  completed: 'success',
  failed: 'danger',
};

export const REFUND_FAILURE_LABELS: Record<string, string> = {
  gateway_refused: 'The gateway refused the refund for a reason we could not read. Check the payment in the gateway dashboard before retrying.',
  refused_already_refunded: 'The gateway refused the refund: it says this payment was already refunded or reversed. Check the gateway dashboard; do not retry.',
  refused_low_balance: 'The gateway refused the refund: the merchant balance is too low to pay it. Top up the gateway balance, then retry.',
  refused_not_settled: 'The gateway refused the refund: the payment is not refundable yet (not settled). Retry later.',
  refused_currency: 'The gateway refused the refund because of its currency. Check the payment in the gateway dashboard.',
  refused_amount: 'The gateway refused the refund amount (for example, more than it will refund on this payment). Check the payment in the gateway dashboard.',
  refused_unknown_payment: 'The gateway says it cannot find this payment. Check the payment and its mode (test or live) in the gateway dashboard.',
  refused_not_allowed: 'The gateway refused the refund: refunds are not allowed on this account or mode. Check the gateway account settings.',
  gateway_failed: 'The gateway reported the refund as failed.',
  gateway_mismatch: 'The gateway’s answer did not match this refund (amount or payment), so it was not treated as paid.',
  unconfirmed: 'The gateway never confirmed the refund. Check the gateway dashboard before retrying: it may have been paid.',
  staff_not_paid: 'The gateway gave no answer, and two staff members confirmed in its dashboard that the refund was not paid.',
  credential: 'The gateway connection is missing or its key was refused. Nothing was sent.',
  key_permission: 'The gateway key is not allowed to make refunds. Nothing was sent. Give the key that permission, then retry.',
  no_transaction: 'The payment has no gateway transaction ID, so there was nothing to refund against.',
};

export const REFUND_DESTINATION_LABELS: Record<string, string> = { gateway: 'Back to the card or bank', credit: 'Account credit' };

const MAX_PAYOUT_TRIES_NOTE = 'A failed payout can be sent again at most 3 times in all.';

export function RefundState({ state }: { state: string }) {
  return <Badge tone={REFUND_STATE_TONES[state] ?? 'neutral'}>{REFUND_STATE_LABELS[state] ?? state}</Badge>;
}

/** The message for a refused refund write; every code the API returns has one. */
export function refundFailure(result: ApiResult): string {
  if (result.kind === 'throttled') return `Too many attempts. Try again in ${describeWait(result.retryAfterSeconds)}.`;
  if (result.kind !== 'rejected') return 'The refund could not be saved. Try again shortly.';
  switch (result.code) {
    case 'step_up_failed':
      return STEP_UP_CODE_WRONG;
    case 'own_refund':
      return 'You requested this refund, so another staff member must approve or reject it.';
    case 'not_yours':
      return 'Only the member who requested this refund, or someone who may approve refunds, can cancel it.';
    case 'not_found':
      return 'No payment or refund matches. Check the payment reference.';
    case 'not_pending':
      return 'This refund has already been decided. Refresh the list.';
    case 'not_retryable':
      return 'Only a failed refund back to the card or bank can be sent again. Refresh the list.';
    case 'not_settleable':
      return 'This refund is not waiting for a decision any more. Refresh the list.';
    case 'own_answer':
      return 'You already gave this answer, so another staff member must confirm it.';
    case 'tries_exhausted':
      return 'This payout has failed 3 times and cannot be sent again. It stays as the customer’s credit; settle it in the gateway dashboard.';
    case 'not_refundable':
      return 'This payment cannot be refunded: it did not succeed, or it has been refunded in full.';
    case 'exceeds_refundable':
      return 'The amount is more than is left to refund on this payment (failed payouts still count).';
    case 'exceeds_credit':
      return 'This payment went to account credit, and some of that credit has been spent, for example on an automatic renewal. Refund no more than the credit left.';
    case 'credit_on_hold':
      return 'This customer’s credit is on hold, so money from it cannot be refunded. Lift the hold on the Customer credit page first.';
    case 'credit_not_allowed':
      return 'This payment went to account credit, not to its invoice, so it can only be refunded back to the card or bank.';
    case 'not_recordable':
      return 'Only an outside refund the gateway reports as completed, and not yet recorded, can be recorded. Reload the order.';
    case 'invalid':
      return 'Some values are not valid. Check them and try again.';
    case 'permission_denied':
      return 'Your roles do not allow this.';
    default:
      return 'The refund could not be saved. Try again shortly.';
  }
}

type Decision = { refund: AdminRefund; action: 'approve' | 'reject' | 'retry' | 'settle' };

/**
 * Staff refunds (THREAT-MODEL-PAYMENTS.md PY-22 to PY-31). Members with
 * `billing.refund.issue` see the list and request refunds; members with
 * `billing.refund.approve` also approve or reject other members' requests and
 * send a failed payout again. Every request, decision and retry needs the
 * member's own fresh code; the server checks the money and the rules again.
 * The internal note is shown here and nowhere else.
 */
export function RefundsPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const [state, setState] = useState('');
  const [version, setVersion] = useState(0);
  const [result, setResult] = useState<AdminRefundsResult | 'loading'>('loading');
  const [requesting, setRequesting] = useState(false);
  const [decision, setDecision] = useState<Decision | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [cancelError, setCancelError] = useState<string | null>(null);
  const stateId = useId();

  useEffect(() => {
    let live = true;
    void fetchAdminRefunds(state, fetchImpl).then((next) => {
      if (live) setResult(next);
    });
    return () => {
      live = false;
    };
  }, [fetchImpl, state, version]);

  function reload(message: string) {
    setNotice(message);
    setResult('loading');
    setVersion((v) => v + 1);
  }

  async function cancel(refund: AdminRefund) {
    setCancelError(null);
    const outcome = await cancelRefund(session.csrfToken, refund.id, fetchImpl);
    if (outcome.kind === 'ok') reload(`The refund of ${formatMoney({ minor: refund.amountMinor, currency: refund.currency })} on ${subject(refund)} was cancelled.`);
    else setCancelError(refundFailure(outcome));
  }

  const data = result !== 'loading' && result.kind === 'loaded' ? result.data : null;

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Refunds</h1>
          <p className="pc-muted">
            Refund requests and payouts, newest first. A refund above {data ? `${formatMoney({ minor: data.thresholdMinor.NGN, currency: 'NGN' })} or ${formatMoney({ minor: data.thresholdMinor.USD, currency: 'USD' })}` : 'the limit'}{' '}
            on one payment (counting earlier refunds) needs a second staff member to approve it. Every step asks for your own code and is recorded in the audit log.
          </p>
        </div>
        <Button onClick={() => setRequesting(true)} disabled={data === null}>
          Request a refund
        </Button>
      </div>
      {notice && <Alert tone="success">{notice}</Alert>}
      {cancelError && <Alert tone="danger">{cancelError}</Alert>}
      <Card title="Refunds" icon={<ReceiptIcon />}>
        <div className="pc-admin__filters">
          <div className="pc-field">
            <label className="pc-field__label" htmlFor={stateId}>
              State
            </label>
            <select
              id={stateId}
              className="pc-input"
              value={state}
              onChange={(e) => {
                setResult('loading');
                setState(e.target.value);
              }}
            >
              <option value="">Any state</option>
              {Object.entries(REFUND_STATE_LABELS).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </select>
          </div>
        </div>
        {result === 'loading' && <p className="pc-muted">Loading refunds…</p>}
        {result !== 'loading' && result.kind === 'forbidden' && <Alert tone="danger">Your roles do not include refunds.</Alert>}
        {result !== 'loading' && result.kind === 'throttled' && <Alert tone="warning">Too many requests. Wait a minute and try again.</Alert>}
        {result !== 'loading' && result.kind === 'failed' && <Alert tone="danger">The refunds could not be loaded. Try again shortly.</Alert>}
        {data &&
          (data.refunds.length === 0 ? (
            <p className="pc-muted">No refunds{state === '' ? ' yet' : ' in this state'}.</p>
          ) : (
            <div className="pc-table-scroll pc-table-scroll--stack">
              <table role="table" className="pc-table">
                <caption className="pc-visually-hidden">Refunds, newest first</caption>
                <thead role="rowgroup">
                  <tr role="row">
                    <th role="columnheader" scope="col">Requested</th>
                    <th role="columnheader" scope="col">Order</th>
                    <th role="columnheader" scope="col">Amount</th>
                    <th role="columnheader" scope="col">Reason</th>
                    <th role="columnheader" scope="col">State</th>
                    <th role="columnheader" scope="col">
                      <span className="pc-visually-hidden">Actions</span>
                    </th>
                  </tr>
                </thead>
                <tbody role="rowgroup">
                  {data.refunds.map((refund) => (
                    <RefundRow
                      key={refund.id}
                      refund={refund}
                      data={data}
                      onDecide={(action) => {
                        setNotice(null);
                        setDecision({ refund, action });
                      }}
                      onCancel={() => void cancel(refund)}
                    />
                  ))}
                </tbody>
              </table>
            </div>
          ))}
      </Card>
      {data && (
        <Modal open={requesting} title="Request a refund" description="The server checks the payment, the amount left to refund and the approval rule again." onClose={() => setRequesting(false)}>
          {requesting && (
            <RequestForm
              data={data}
              session={session}
              fetchImpl={fetchImpl}
              onCancel={() => setRequesting(false)}
              onDone={(message) => {
                setRequesting(false);
                reload(message);
              }}
            />
          )}
        </Modal>
      )}
      <Modal open={decision !== null} title={decision ? DECISION_TITLES[decision.action] : 'Refund'} onClose={() => setDecision(null)}>
        {decision !== null && (
          <DecisionForm
            key={`${decision.refund.id}-${decision.action}`}
            decision={decision}
            session={session}
            fetchImpl={fetchImpl}
            onCancel={() => setDecision(null)}
            onDone={(message) => {
              setDecision(null);
              reload(message);
            }}
          />
        )}
      </Modal>
    </>
  );
}

const DECISION_TITLES: Record<Decision['action'], string> = { approve: 'Approve refund', reject: 'Reject refund', retry: 'Send the payout again', settle: 'Was this refund paid?' };

const ANSWER_LABELS = { paid: 'It was paid', not_paid: 'It was not paid' } as const;

/** What the refund is for: an order, or a top-up of account credit. */
const subject = (refund: AdminRefund): string => refund.orderNumber ?? refund.topUpNumber ?? '';

function RefundRow({ refund, data, onDecide, onCancel }: { refund: AdminRefund; data: AdminRefunds; onDecide: (action: Decision['action']) => void; onCancel: () => void }) {
  const reason = data.reasons.find((r) => r.code === refund.reason)?.label ?? (refund.reason === 'plan_change' ? 'Smaller hosting plan' : refund.reason);
  const pending = refund.state === 'pending_approval';
  const canDecide = pending && data.canApprove && !refund.mine;
  const canCancel = pending && (refund.mine || data.canApprove);
  const canRetry = refund.state === 'failed' && refund.destination === 'gateway' && data.canApprove;
  const canSettle = refund.needsDecision && data.canApprove;
  const label = `${formatMoney({ minor: refund.amountMinor, currency: refund.currency })} on ${subject(refund)}`;

  return (
    <tr role="row">
      <td role="cell">
        {formatWhen(refund.requestedAt)}
        <br />
        <span className="pc-muted">by {refund.mine ? 'you' : refund.requestedByName}</span>
      </td>
      <td role="cell" data-label="Order">
        <span className="pc-table__primary">{subject(refund)}</span>
        <br />
        <span className="pc-muted">
          {refund.invoiceNumber ?? 'Account credit top-up'} · {refund.paymentReference === null ? 'Paid from account credit' : <code>{refund.paymentReference}</code>}
        </span>
      </td>
      <td role="cell" data-label="Amount">
        {formatMoney({ minor: refund.amountMinor, currency: refund.currency })}
        <br />
        <span className="pc-muted">{REFUND_DESTINATION_LABELS[refund.destination] ?? refund.destination}</span>
      </td>
      <td role="cell" data-label="Reason">
        {reason}
        {refund.note !== null && (
          <>
            <br />
            <span className="pc-muted pc-small">Internal note: {refund.note}</span>
          </>
        )}
      </td>
      <td role="cell" data-label="State">
        <RefundState state={refund.state} />
        {refund.needsApproval && pending && (
          <>
            <br />
            <span className="pc-muted pc-small">Needs a second approver</span>
          </>
        )}
        {refund.outside && (
          <>
            <br />
            <Badge tone="info">Made in the gateway dashboard</Badge>
          </>
        )}
        {refund.needsDecision && (
          <>
            <br />
            <Badge tone="warning">Needs a decision</Badge>
            <span className="pc-small pc-block">
              {refund.settleAnswer === null
                ? 'No answer from the gateway in 30 days. The amount is held back until two staff members say whether it was paid.'
                : `${refund.settleMine ? 'You' : (refund.settleByName ?? 'A staff member')} said: ${ANSWER_LABELS[refund.settleAnswer].toLowerCase()}. ${refund.settleMine ? 'Another staff member' : 'A different staff member'} must confirm it.`}
            </span>
          </>
        )}
        {refund.settledByName !== null && (
          <span className="pc-muted pc-small pc-block">
            Decided by {refund.settleByName} and {refund.settledByName}
          </span>
        )}
        {refund.creditOnHold && refund.state === 'approved' && refund.destination === 'gateway' && !refund.outside && (
          <span className="pc-small pc-block">Not sent: the customer’s credit is on hold.</span>
        )}
        {refund.approvedByName !== null && (
          <>
            <br />
            <span className="pc-muted pc-small">Approved by {refund.approvedByName}</span>
          </>
        )}
        {refund.closedByName !== null && (
          <>
            <br />
            <span className="pc-muted pc-small">
              {refund.state === 'rejected' ? 'Rejected' : 'Closed'} by {refund.closedByName}
            </span>
          </>
        )}
        {refund.creditNoteNumber !== null && (
          <>
            <br />
            <span className="pc-muted pc-small">Credit note {refund.creditNoteNumber}</span>
          </>
        )}
        {refund.failureReason !== null && (
          <>
            <br />
            <span className="pc-small">{REFUND_FAILURE_LABELS[refund.failureReason] ?? refund.failureReason}</span>
          </>
        )}
      </td>
      <td role="cell">
        <div className="pc-row">
          {canDecide && (
            <>
              <Button onClick={() => onDecide('approve')} aria-label={`Approve the refund of ${label}`}>
                Approve
              </Button>
              <Button variant="secondary" onClick={() => onDecide('reject')} aria-label={`Reject the refund of ${label}`}>
                Reject
              </Button>
            </>
          )}
          {canCancel && (
            <Button variant="secondary" onClick={onCancel} aria-label={`Cancel the refund of ${label}`}>
              Cancel
            </Button>
          )}
          {canRetry && (
            <Button variant="secondary" onClick={() => onDecide('retry')} aria-label={`Send the payout of ${label} again`}>
              Send again
            </Button>
          )}
          {canSettle && (
            <Button onClick={() => onDecide('settle')} aria-label={`Say whether the refund of ${label} was paid`}>
              Decide
            </Button>
          )}
        </div>
      </td>
    </tr>
  );
}

/** A payment the form starts from (the order detail's "Refund this payment"): its reference is fixed and the amount starts at what is left. */
export interface RefundStart {
  reference: string;
  refundableMinor: number;
  currency: 'NGN' | 'USD';
  /** A top-up's number (payments TF-10): it is credit already, so the money can only go back where it came from. */
  topUp?: string;
}

const minorToText = (minor: number): string => `${Math.trunc(minor / 100)}${minor % 100 === 0 ? '' : `.${String(minor % 100).padStart(2, '0')}`}`;

export function RequestForm({
  data,
  session,
  fetchImpl,
  start,
  onCancel,
  onDone,
}: {
  data: AdminRefunds;
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  start?: RefundStart | undefined;
  onCancel: () => void;
  onDone: (message: string) => void;
}) {
  const [reference, setReference] = useState(start?.reference ?? '');
  const [amount, setAmount] = useState(start ? minorToText(start.refundableMinor) : '');
  const [destination, setDestination] = useState<'gateway' | 'credit'>('gateway');
  const [reason, setReason] = useState(data.reasons[0]?.code ?? '');
  const [note, setNote] = useState('');
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const reasonId = useId();
  const noteId = useId();
  const destinationId = useId();

  async function submit(event: FormEvent) {
    event.preventDefault();
    const ref = reference.trim().toUpperCase();
    if (!/^PXC-[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(ref)) {
      setError('Enter the payment reference from the order, like PXC-01J… (26 characters after PXC-).');
      return;
    }
    const minor = amountToMinor(amount);
    if (minor === null || minor === 0) {
      setError('Enter the amount to refund, like 10750 or 10750.50, in the payment’s currency.');
      return;
    }
    if (start && minor > start.refundableMinor) {
      setError(`Enter at most ${formatMoney({ minor: start.refundableMinor, currency: start.currency })}, what is left to refund on this payment.`);
      return;
    }
    if (note.trim().length > 500) {
      setError('Keep the internal note to 500 characters.');
      return;
    }
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await requestRefund(
      session.csrfToken,
      { payment_reference: ref, amount_minor: minor, destination, reason, note: note.trim() === '' ? null : note.trim(), code },
      fetchImpl,
    );
    setSaving(false);
    setCode('');
    if (result.kind !== 'ok') {
      setError(refundFailure(result));
      return;
    }
    const state = (result.data as { state?: unknown } | null)?.state;
    onDone(
      state === 'pending_approval'
        ? 'Refund requested. It is above the approval limit, so another staff member with refund approval must approve it.'
        : destination === 'gateway'
          ? 'Refund approved. The payments worker sends it to the gateway within a few minutes.'
          : 'Refund approved and added to the customer’s account credit.',
    );
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label="Request a refund">
      <fieldset className="pc-form-section">
        <legend>Refund</legend>
        <TextField
          label="Payment reference"
          hint={start ? (start.topUp ? `The payment for top-up ${start.topUp}.` : 'The payment you chose on the order.') : 'From the order’s payment attempts, like PXC-01J…'}
          value={reference}
          onChange={(e) => setReference(e.target.value)}
          readOnly={start !== undefined}
          autoComplete="off"
          spellCheck={false}
          maxLength={30}
        />
        <TextField
          label={start ? `Amount (${start.currency})` : 'Amount'}
          hint={
            start
              ? `At most ${formatMoney({ minor: start.refundableMinor, currency: start.currency })}, ${start.topUp ? 'what is still unspent' : 'what is left to refund on this payment'}. Lower it for a part refund.`
              : 'In the payment’s currency. At most what is left to refund on the payment.'
          }
          inputMode="decimal"
          value={amount}
          onChange={(e) => setAmount(e.target.value)}
        />
        <div className="pc-field" role="radiogroup" aria-label="Refund to">
          <span className="pc-field__label">Refund to</span>
          {(start?.topUp ? (['gateway'] as const) : (['gateway', 'credit'] as const)).map((d) => (
            <div key={d} className="pc-check">
              <input id={`${destinationId}-${d}`} type="radio" className="pc-check__input" name={destinationId} value={d} checked={destination === d} onChange={() => setDestination(d)} />
              <label className="pc-check__label" htmlFor={`${destinationId}-${d}`}>
                {REFUND_DESTINATION_LABELS[d]}
              </label>
            </div>
          ))}
          <span className="pc-field__hint">
            {destination === 'gateway'
              ? 'Paid back through the gateway the customer used. Card and bank refunds can take some days to arrive.'
              : 'Kept as credit on the customer’s account. It pays their invoices and renewals.'}
          </span>
        </div>
        <div className="pc-field">
          <label className="pc-field__label" htmlFor={reasonId}>
            Reason
          </label>
          <select id={reasonId} className="pc-input" value={reason} onChange={(e) => setReason(e.target.value)}>
            {data.reasons.map((r) => (
              <option key={r.code} value={r.code}>
                {r.label}
              </option>
            ))}
          </select>
        </div>
        <div className="pc-field">
          <label className="pc-field__label" htmlFor={noteId}>
            Internal note (optional)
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
          Request refund
        </Button>
      </div>
    </form>
  );
}

function DecisionForm({
  decision,
  session,
  fetchImpl,
  onCancel,
  onDone,
}: {
  decision: Decision;
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onDone: (message: string) => void;
}) {
  const { refund, action } = decision;
  const [code, setCode] = useState('');
  const [answer, setAnswer] = useState<'paid' | 'not_paid' | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const answerId = useId();
  const amount = formatMoney({ minor: refund.amountMinor, currency: refund.currency });

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (action === 'settle' && answer === null) {
      setError('Choose what the gateway dashboard shows.');
      return;
    }
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result =
      action === 'settle' ? await settleRefund(session.csrfToken, refund.id, answer === 'paid', code, fetchImpl) : await decideRefund(session.csrfToken, action, refund.id, code, fetchImpl);
    setSaving(false);
    setCode('');
    if (result.kind !== 'ok') {
      setError(refundFailure(result));
      return;
    }
    if (action === 'settle') {
      const state = (result.data as { state?: unknown } | null)?.state;
      onDone(
        state === 'completed'
          ? `The refund of ${amount} on ${subject(refund)} is recorded as paid.`
          : state === 'failed'
            ? `The refund of ${amount} on ${subject(refund)} is recorded as not paid, and the amount is the customer’s credit again.`
            : 'Your answer is saved. Another staff member must check the gateway dashboard and confirm it.',
      );
      return;
    }
    onDone(
      action === 'approve' && refund.outside
        ? `The outside refund of ${amount} on ${subject(refund)} is recorded${refund.orderNumber === null ? '' : ' with its credit note'}.`
        : action === 'approve'
        ? `The refund of ${amount} on ${subject(refund)} is approved.`
        : action === 'reject'
          ? `The refund of ${amount} on ${subject(refund)} was rejected.`
          : `The payout of ${amount} on ${subject(refund)} goes to the gateway again within a few minutes.`,
    );
  }

  return (
    <form className="pc-stack pc-stack--sm" onSubmit={(e) => void submit(e)} aria-label={DECISION_TITLES[action]}>
      <dl className="pc-facts">
        <div>
          <dt>{refund.orderNumber === null ? 'Top-up' : 'Order'}</dt>
          <dd>{subject(refund)}</dd>
        </div>
        <div>
          <dt>Amount</dt>
          <dd className="pc-table__primary">{amount}</dd>
        </div>
        <div>
          <dt>Refund to</dt>
          <dd>{REFUND_DESTINATION_LABELS[refund.destination] ?? refund.destination}</dd>
        </div>
        <div>
          <dt>Requested by</dt>
          <dd>{refund.requestedByName}</dd>
        </div>
      </dl>
      {action === 'approve' && refund.outside && <p>This refund was already made in the gateway’s dashboard. Approving records it: it {refund.orderNumber === null ? 'takes the money out of the customer’s credit in our books' : 'issues the credit note and updates the ledger'}. Nothing is sent to the gateway and the customer is not emailed.</p>}
      {action === 'approve' && !refund.outside && <p>{refund.orderNumber === null ? 'Approving sends the money back through the gateway.' : 'Approving issues the credit note and, for a card or bank refund, sends the money back through the gateway.'}</p>}
      {action === 'settle' && (
        <>
          <p>
            The gateway gave no final answer, so the amount is held back. Look up {refund.paymentReference === null ? 'the payment' : <code>{refund.paymentReference}</code>} in the gateway dashboard first. It takes effect when two staff members give the same answer.
          </p>
          {refund.settleAnswer !== null && (
            <Alert tone="info">
              {refund.settleMine ? 'You' : (refund.settleByName ?? 'A staff member')} said: {ANSWER_LABELS[refund.settleAnswer].toLowerCase()}. {refund.settleMine ? 'You can change your answer, but not confirm it.' : 'A different answer replaces it and needs its own confirmation.'}
            </Alert>
          )}
          <div className="pc-field" role="radiogroup" aria-label="What the gateway dashboard shows">
            <span className="pc-field__label">What the gateway dashboard shows</span>
            {(['paid', 'not_paid'] as const).map((value) => (
              <div key={value} className="pc-check">
                <input id={`${answerId}-${value}`} type="radio" className="pc-check__input" name={answerId} value={value} checked={answer === value} onChange={() => setAnswer(value)} />
                <label className="pc-check__label" htmlFor={`${answerId}-${value}`}>
                  {ANSWER_LABELS[value]}
                </label>
              </div>
            ))}
            <span className="pc-field__hint">Paid: the refund is booked as completed. Not paid: the amount becomes the customer’s credit again.</span>
          </div>
        </>
      )}
      {action === 'reject' && <p>Rejecting closes the request. Nothing is paid and the amount can be requested again.</p>}
      {action === 'retry' && (
        <>
          {(refund.failureReason === 'unconfirmed' || refund.failureReason === 'staff_not_paid') && (
            <Alert tone="warning">The gateway never confirmed the last payout. Check the gateway dashboard first: if it was paid, do not send it again.</Alert>
          )}
          <p>The same amount{refund.orderNumber === null ? ' goes' : ' and credit note go'} to the gateway again. {MAX_PAYOUT_TRIES_NOTE}</p>
        </>
      )}
      <fieldset className="pc-form-section">
        <legend>Confirm</legend>
        <StepUpCodeField value={code} onChange={setCode} />
      </fieldset>
      {error && <Alert tone="danger">{error}</Alert>}
      <div className="pc-modal__actions">
        <Button variant="secondary" onClick={onCancel}>
          Back
        </Button>
        <Button type="submit" variant={action === 'reject' ? 'secondary' : 'primary'} loading={saving}>
          {action === 'approve' ? 'Approve' : action === 'reject' ? 'Reject' : action === 'settle' ? 'Save answer' : 'Send again'}
        </Button>
      </div>
    </form>
  );
}
