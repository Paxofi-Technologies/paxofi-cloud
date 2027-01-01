import { useId, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, Modal, TextField } from '../components';
import { SearchIcon, WalletIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { formatWhen } from '../lib/activity';
import { describeWait, type ApiResult } from '../lib/api';
import { formatMoney } from '../lib/money';
import { GATEWAY_LABELS, isGateway } from '../lib/payments';
import { changeCreditHold, searchCustomerCredit, type AdminOutsideRefund, type CustomerCredit, type CustomerCreditResult, type CustomerCreditTopUp, type StaffSession } from './adminApi';
import { RecordOutsideRefund, RefundFromOrder } from './Orders';
import type { RefundStart } from './Refunds';
import { ManualCreditsCard, ManualDecisionForm, manualTitle, RecordBankPaymentForm, type ManualTask } from './ManualCredits';
import { isStepUpCode, STEP_UP_CODE_MISSING, STEP_UP_CODE_WRONG, StepUpCodeField } from './StepUpCode';

const LOAD_ERRORS: Record<Exclude<CustomerCreditResult['kind'], 'loaded'>, string> = {
  invalid: 'Enter the full email address, account ID, top-up number or payment reference.',
  forbidden: 'Your roles do not include refunds.',
  throttled: 'Too many searches. Wait a while and try again.',
  failed: 'The credit could not be loaded. Try again shortly.',
};

const TOP_UP_STATES: Record<string, { label: string; tone: Tone }> = {
  added: { label: 'Added', tone: 'success' },
  open: { label: 'Waiting for payment', tone: 'neutral' },
  review: { label: 'Being checked', tone: 'warning' },
};

function holdFailure(result: ApiResult): string {
  if (result.kind === 'throttled') return `Too many attempts. Try again ${describeWait(result.retryAfterSeconds)}.`;
  const code = result.kind === 'rejected' ? result.code : null;
  switch (code) {
    case 'step_up_failed':
      return STEP_UP_CODE_WRONG;
    case 'own_hold':
      return 'You placed this hold, so another staff member must lift it.';
    case 'already_held':
      return 'This credit is already on hold. Search again to see it.';
    case 'not_held':
      return 'This credit is no longer on hold. Search again to see it.';
    case 'permission_denied':
      return 'Your roles do not allow this.';
    default:
      return 'This could not be saved. Try again shortly.';
  }
}

type Task =
  | { kind: 'hold' | 'lift'; customer: CustomerCredit }
  | { kind: 'refund'; start: RefundStart }
  | { kind: 'record'; outside: AdminOutsideRefund }
  | { kind: 'manual'; manual: ManualTask };

const TITLES: Record<Exclude<Task['kind'], 'manual'>, string> = { hold: 'Put credit on hold', lift: 'Lift the hold', refund: 'Refund a top-up', record: 'Record an outside refund' };
const title = (task: Task): string => (task.kind === 'manual' ? manualTitle(task.manual) : TITLES[task.kind]);

/**
 * Staff, Customer credit (THREAT-MODEL-PAYMENTS.md TF-10, TF-11): one
 * customer's balance and top-ups by exact match, refunding what is unspent to
 * where it came from, and holding credit after a bank dispute. A hold is
 * lifted by another member. Bank payments recorded by staff (§22) are listed
 * below. The server decides every amount and rule again.
 */
export function CustomerCreditPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const [text, setText] = useState('');
  const [searched, setSearched] = useState('');
  const [result, setResult] = useState<CustomerCreditResult | 'loading' | null>(null);
  const [task, setTask] = useState<Task | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [manualVersion, setManualVersion] = useState(0);

  async function load(search: string) {
    setResult('loading');
    setSearched(search);
    setResult(search.length < 3 ? { kind: 'invalid' } : await searchCustomerCredit(session.csrfToken, search, fetchImpl));
  }

  function find(event: FormEvent) {
    event.preventDefault();
    if (result === 'loading') return;
    setNotice(null);
    void load(text.trim());
  }

  function done(message: string) {
    setTask(null);
    setNotice(message);
    setManualVersion((v) => v + 1);
    if (searched !== '') void load(searched);
  }

  function manual(next: ManualTask) {
    setNotice(null);
    setTask({ kind: 'manual', manual: next });
  }

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Customer credit</h1>
          <p className="pc-muted">A customer’s account credit and what they topped up.</p>
        </div>
      </div>
      <Card title="Find a customer" icon={<SearchIcon />}>
        <form onSubmit={find}>
          <TextField
            label="Email, account ID, top-up number or payment reference"
            hint="Enter it in full. Searches are recorded in the audit log."
            value={text}
            onChange={(e) => setText(e.target.value)}
            autoCapitalize="none"
            autoComplete="off"
            spellCheck={false}
            maxLength={254}
            trailing={
              <Button type="submit" variant="secondary">
                Search
              </Button>
            }
          />
        </form>
      </Card>
      {notice !== null && <Alert tone="success">{notice}</Alert>}
      {result === 'loading' && <p className="pc-muted">Loading the credit…</p>}
      {result !== null && result !== 'loading' && result.kind !== 'loaded' && <Alert tone="danger">{LOAD_ERRORS[result.kind]}</Alert>}
      {result !== null && result !== 'loading' && result.kind === 'loaded' && result.customers.length === 0 && <Alert tone="info">No customer matches that exactly. Check the spelling.</Alert>}
      {result !== null &&
        result !== 'loading' &&
        result.kind === 'loaded' &&
        result.customers.map((customer) => (
          <CustomerCard
            key={customer.accountId}
            customer={customer}
            onTask={(next) => {
              setNotice(null);
              setTask(next);
            }}
          />
        ))}
      <ManualCreditsCard session={session} fetchImpl={fetchImpl} version={manualVersion} onTask={manual} />
      <Modal open={task !== null} title={task ? title(task) : 'Customer credit'} onClose={() => setTask(null)}>
        {task !== null && (task.kind === 'hold' || task.kind === 'lift') && <HoldForm action={task.kind} customer={task.customer} session={session} fetchImpl={fetchImpl} onCancel={() => setTask(null)} onDone={done} />}
        {task?.kind === 'refund' && <RefundFromOrder start={task.start} session={session} fetchImpl={fetchImpl} onCancel={() => setTask(null)} onDone={done} />}
        {task?.kind === 'record' && <RecordOutsideRefund topUp outside={task.outside} session={session} fetchImpl={fetchImpl} onCancel={() => setTask(null)} onDone={done} />}
        {task?.kind === 'manual' && task.manual.kind === 'record' && <RecordBankPaymentForm customer={task.manual.customer} session={session} fetchImpl={fetchImpl} onCancel={() => setTask(null)} onDone={done} />}
        {task?.kind === 'manual' && task.manual.kind !== 'record' && <ManualDecisionForm task={task.manual} session={session} fetchImpl={fetchImpl} onCancel={() => setTask(null)} onDone={done} />}
      </Modal>
    </>
  );
}

function CustomerCard({ customer, onTask }: { customer: CustomerCredit; onTask: (task: Task) => void }) {
  const { hold } = customer;
  const outside = customer.topUps.flatMap((t) => t.outside.map((refund) => ({ topUp: t, refund })));
  return (
    <Card
      title={customer.ownerName ?? customer.accountName}
      icon={<WalletIcon />}
      subtitle={customer.ownerEmail ?? undefined}
      actions={
        <>
          {customer.currency === 'NGN' && (
            <Button variant="secondary" onClick={() => onTask({ kind: 'manual', manual: { kind: 'record', customer } })}>
              Record a bank payment
            </Button>
          )}{' '}
          {hold === null ? (
            <Button variant="secondary" onClick={() => onTask({ kind: 'hold', customer })}>
              Put credit on hold
            </Button>
          ) : (
            !hold.mine && <Button onClick={() => onTask({ kind: 'lift', customer })}>Lift the hold</Button>
          )}
        </>
      }
    >
      <dl className="pc-facts">
        <div>
          <dt>Account credit</dt>
          <dd>
            <strong>{customer.currency === null ? 'None yet' : formatMoney({ minor: customer.credit, currency: customer.currency })}</strong> {hold !== null && <Badge tone="warning">On hold</Badge>}
          </dd>
        </div>
        <div>
          <dt>Account</dt>
          <dd>{customer.accountName}</dd>
        </div>
        <div>
          <dt>Account ID</dt>
          <dd>
            <code>{customer.accountId}</code>
          </dd>
        </div>
      </dl>
      {hold !== null && (
        <Alert tone="warning">
          On hold since {formatWhen(hold.heldAt)} by {hold.mine ? 'you' : hold.heldByName}: {hold.note} The customer cannot spend, top up or be refunded.
          {hold.mine && ' Another staff member must lift it.'}
        </Alert>
      )}
      {outside.map(({ topUp, refund }) => (
        <Alert
          key={`${refund.gateway}-${refund.gatewayRefundId}`}
          tone="warning"
          action={
            !refund.awaitingApproval &&
            refund.status === 'completed' && (
              <Button variant="secondary" onClick={() => onTask({ kind: 'record', outside: refund })}>
                Record it
              </Button>
            )
          }
        >
          {formatMoney({ minor: refund.amountMinor, currency: refund.currency })} of {topUp.number} was refunded in the {gatewayName(refund.gateway)} dashboard and is not in our books.
          {refund.awaitingApproval ? ' It is waiting for a second staff member on the Refunds page.' : refund.status !== 'completed' && ' It can be recorded once the gateway says it is completed.'}
        </Alert>
      ))}
      {customer.topUps.length === 0 ? (
        <p className="pc-muted">This customer has not topped up.</p>
      ) : (
        <TopUpsTable topUps={customer.topUps} held={hold !== null} onRefund={(t) => onTask({ kind: 'refund', start: { reference: t.reference, refundableMinor: t.refundable, currency: t.currency, topUp: t.number } })} />
      )}
    </Card>
  );
}

const gatewayName = (gateway: string): string => (isGateway(gateway) ? GATEWAY_LABELS[gateway] : gateway);

function TopUpsTable({ topUps, held, onRefund }: { topUps: CustomerCreditTopUp[]; held: boolean; onRefund: (topUp: CustomerCreditTopUp) => void }) {
  return (
    <div className="pc-table-scroll pc-table-scroll--stack">
      <table className="pc-table" role="table" aria-label="Top-ups, newest first">
        <thead role="rowgroup">
          <tr role="row">
            {['Top-up', 'Paid with', 'Status', 'Added', 'Refunded', 'Can be refunded'].map((h, i) => (
              <th key={h} scope="col" role="columnheader" className={i > 2 ? 'pc-num' : undefined}>
                {h}
              </th>
            ))}
            <th scope="col" role="columnheader">
              <span className="pc-visually-hidden">Actions</span>
            </th>
          </tr>
        </thead>
        <tbody role="rowgroup">
          {topUps.map((t) => {
            const state = TOP_UP_STATES[t.state] ?? { label: t.state, tone: 'neutral' as const };
            return (
              <tr role="row" key={t.number}>
                <td role="cell">
                  <span className="pc-table__primary pc-nowrap">{t.number}</span>
                  <span className="pc-muted pc-small pc-block">{formatWhen(t.paidAt ?? t.createdAt)}</span>
                </td>
                <td role="cell" data-label="Paid with">
                  {gatewayName(t.gateway)}
                  <span className="pc-small pc-block">
                    <code>{t.reference}</code>
                  </span>
                </td>
                <td role="cell" data-label="Status">
                  <Badge tone={state.tone}>{state.label}</Badge>
                </td>
                <td role="cell" className="pc-num" data-label="Added">
                  {t.state === 'added' ? formatMoney({ minor: t.credit, currency: t.currency }) : '–'}
                  {t.fee > 0 && <span className="pc-muted pc-small pc-block">plus {formatMoney({ minor: t.fee, currency: t.currency })} fee</span>}
                </td>
                <td role="cell" className="pc-num" data-label="Refunded">
                  {t.refunded > 0 ? formatMoney({ minor: t.refunded, currency: t.currency }) : '–'}
                </td>
                <td role="cell" className="pc-num" data-label="Can be refunded">
                  {t.refundable > 0 ? formatMoney({ minor: t.refundable, currency: t.currency }) : '–'}
                </td>
                <td role="cell">
                  {t.refundable > 0 && !held && (
                    <Button variant="secondary" onClick={() => onRefund(t)} aria-label={`Refund top-up ${t.number}`}>
                      Refund
                    </Button>
                  )}
                </td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

function HoldForm({
  action,
  customer,
  session,
  fetchImpl,
  onCancel,
  onDone,
}: {
  action: 'hold' | 'lift';
  customer: CustomerCredit;
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onDone: (message: string) => void;
}) {
  const [note, setNote] = useState('');
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const noteId = useId();
  const who = customer.ownerName ?? customer.accountName;

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (note.trim() === '') {
      setError('Say why, so the next person understands.');
      return;
    }
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await changeCreditHold(session.csrfToken, action, { account_id: customer.accountId, note: note.trim(), code }, fetchImpl);
    setSaving(false);
    setCode('');
    if (result.kind !== 'ok') {
      setError(holdFailure(result));
      return;
    }
    onDone(action === 'hold' ? `The credit of ${who} is on hold.` : `The credit of ${who} can be used again.`);
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label={TITLES[action]}>
      <fieldset className="pc-form-section">
        <legend>{who}</legend>
        <p>
          {action === 'hold'
            ? 'The customer keeps their balance but cannot spend it or top up, nothing renews from it, and refunds of it wait. They see that it is on hold, not why. Another staff member must lift the hold.'
            : 'The customer can spend and top up again, and refunds that were waiting are sent.'}
        </p>
        <div className="pc-field">
          <label className="pc-field__label" htmlFor={noteId}>
            Reason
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
          {TITLES[action]}
        </Button>
      </div>
    </form>
  );
}
