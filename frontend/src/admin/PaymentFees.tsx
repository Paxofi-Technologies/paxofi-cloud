import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, Checkbox, Modal, TextField } from '../components';
import { ReceiptIcon, SlidersIcon } from '../components/icons';
import { isStepUpCode, STEP_UP_CODE_MISSING, STEP_UP_CODE_WRONG, StepUpCodeField } from './StepUpCode';
import { describeWait, type ApiResult } from '../lib/api';
import { formatWhen } from '../lib/activity';
import { formatMoney } from '../lib/money';
import { fetchPaymentFees, savePaymentFee, type PaymentFees, type PaymentFeeSetting, type StaffSession } from './adminApi';
import { amountToMinor, percentToBp } from './DomainExtensions';
import { formatRate } from './TaxRates';

function failure(result: ApiResult): string {
  if (result.kind === 'throttled') return `Too many attempts. Try again ${describeWait(result.retryAfterSeconds)}.`;
  if (result.kind === 'rejected' && result.code === 'step_up_failed') return STEP_UP_CODE_WRONG;
  if (result.kind === 'rejected' && result.code === 'invalid') return 'Some values are out of range. Check them and try again.';
  return 'The setting could not be saved. Try again.';
}

/** "1.5% + ₦100" style summary of one setting. */
function describe(s: PaymentFeeSetting): string {
  if (!s.enabled) return 'Off: customers pay the invoice amount';
  const parts = [formatRate(s.percentBp)];
  if (s.flatMinor > 0) {
    let flat = formatMoney({ minor: s.flatMinor, currency: s.currency });
    if (s.flatWaivedBelowMinor !== null) flat += ` (not below ${formatMoney({ minor: s.flatWaivedBelowMinor, currency: s.currency })})`;
    parts.push(flat);
  }
  const text = parts.join(' + ');
  return s.capMinor !== null ? `${text}, at most ${formatMoney({ minor: s.capMinor, currency: s.currency })}` : text;
}

/**
 * Payment fees (THREAT-MODEL-PAYMENTS.md PY-20): whether customers pay the
 * gateway's processing fee, per gateway. The gateways' own "charge the
 * customer the fee" options must stay off; this page is the one switch. A
 * change needs a fresh authenticator code and is audited.
 */
export function PaymentFeesPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const [data, setData] = useState<PaymentFees | 'loading' | 'failed'>('loading');
  const [version, setVersion] = useState(0);
  const [editing, setEditing] = useState<PaymentFeeSetting | null>(null);

  useEffect(() => {
    let live = true;
    void fetchPaymentFees(fetchImpl).then((result) => {
      if (live) setData(result.kind === 'ok' ? result.data : 'failed');
    });
    return () => {
      live = false;
    };
  }, [fetchImpl, version]);

  if (data === 'loading') return <Card title="Payment fees" icon={<ReceiptIcon />}>Loading payment fees…</Card>;
  if (data === 'failed') return <Card title="Payment fees" icon={<ReceiptIcon />}><Alert tone="danger">The payment fees could not be loaded. Refresh to try again.</Alert></Card>;

  const amounts = data.settings[0]?.examples.map((e) => e.amount) ?? [];

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Payment fees</h1>
          <p className="pc-muted">
            Choose whether customers pay the payment gateway's processing fee. When it is on, the fee is added on top of the invoice and shown to the customer
            before they choose how to pay. The invoice itself does not change.
          </p>
        </div>
      </div>
      <Alert tone="warning">
        Keep each gateway's own "charge the customer the fee" option turned off in its dashboard. If both are on, the customer pays twice and the payment is
        held as a mismatch.
      </Alert>
      <Card title="Settings" icon={<SlidersIcon />}>
        <div className="pc-table-scroll pc-table-scroll--stack">
          <table role="table" className="pc-table" aria-label="Payment fee settings">
            <thead role="rowgroup">
              <tr role="row">
                <th role="columnheader" scope="col">Gateway</th>
                <th role="columnheader" scope="col">Fee</th>
                {amounts.map((a) => (
                  <th role="columnheader" scope="col" key={a} className="pc-num">
                    On {formatMoney({ minor: a, currency: 'NGN' })}
                  </th>
                ))}
                <th role="columnheader" scope="col">Last changed</th>
                {data.canManage && <th role="columnheader" scope="col"><span className="pc-visually-hidden">Change</span></th>}
              </tr>
            </thead>
            <tbody role="rowgroup">
              {data.settings.map((s) => (
                <tr role="row" key={`${s.gateway}-${s.currency}`}>
                  <th role="rowheader" scope="row">
                    {s.gatewayLabel} <span className="pc-muted">({s.currency})</span>
                  </th>
                  <td data-label="Fee" role="cell">
                    <Badge tone={s.enabled ? 'success' : 'neutral'}>{s.enabled ? 'On' : 'Off'}</Badge> {describe(s)}
                  </td>
                  {s.examples.map((e) => (
                    <td role="cell" data-label={`On ${formatMoney({ minor: e.amount, currency: 'NGN' })}`} key={e.amount} className="pc-num">
                      {formatMoney({ minor: e.fee, currency: s.currency })}
                    </td>
                  ))}
                  <td data-label="Last changed" role="cell">{s.updatedAt ? formatWhen(s.updatedAt) : 'Never'}</td>
                  {data.canManage && (
                    <td role="cell">
                      <Button variant="secondary" onClick={() => setEditing(s)} aria-label={`Change the fee for ${s.gatewayLabel}`}>
                        Change
                      </Button>
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <p className="pc-muted pc-small">
          The columns show the fee a customer would pay on an invoice of that amount. Fees are rounded up so the full invoice amount reaches us after the
          gateway's charge.
        </p>
      </Card>
      {data.canManage && (
        <Modal
          open={editing !== null}
          title={editing ? `Payment fee for ${editing.gatewayLabel}` : 'Payment fee'}
          description="Applies to payments started after you save. Payments already started keep their amount."
          onClose={() => setEditing(null)}
        >
          {editing !== null && (
            <FeeForm
              key={`${editing.gateway}-${editing.currency}`}
              setting={editing}
              limits={data.limits}
              session={session}
              fetchImpl={fetchImpl}
              onCancel={() => setEditing(null)}
              onSaved={() => {
                setEditing(null);
                setVersion((v) => v + 1);
              }}
            />
          )}
        </Modal>
      )}
    </>
  );
}

const majorText = (minor: number | null): string => (minor === null ? '' : `${Math.trunc(minor / 100)}${minor % 100 === 0 ? '' : `.${String(minor % 100).padStart(2, '0')}`}`);

function FeeForm({
  setting,
  limits,
  session,
  fetchImpl,
  onCancel,
  onSaved,
}: {
  setting: PaymentFeeSetting;
  limits: PaymentFees['limits'];
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onSaved: () => void;
}) {
  const money = (minor: number) => formatMoney({ minor, currency: setting.currency });
  const [enabled, setEnabled] = useState(setting.enabled);
  const [percent, setPercent] = useState(formatRate(setting.percentBp).replace('%', ''));
  const [flat, setFlat] = useState(majorText(setting.flatMinor));
  const [waived, setWaived] = useState(majorText(setting.flatWaivedBelowMinor));
  const [cap, setCap] = useState(majorText(setting.capMinor));
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    const percentBp = percentToBp(percent);
    if (percentBp === null || percentBp > limits.maxPercentBp) {
      setError(`Enter the percentage from 0 to ${formatRate(limits.maxPercentBp)}, like 1.5.`);
      return;
    }
    const flatMinor = flat.trim() === '' ? 0 : amountToMinor(flat);
    if (flatMinor === null || flatMinor > limits.maxFlatMinor) {
      setError(`Enter the flat part from 0 to ${money(limits.maxFlatMinor)}.`);
      return;
    }
    const waivedMinor = waived.trim() === '' ? null : amountToMinor(waived);
    if (waived.trim() !== '' && (waivedMinor === null || waivedMinor > limits.maxWaivedBelowMinor)) {
      setError(`Enter the amount from 0 to ${money(limits.maxWaivedBelowMinor)}, or leave it empty.`);
      return;
    }
    const capMinor = cap.trim() === '' ? null : amountToMinor(cap);
    if (cap.trim() !== '' && (capMinor === null || capMinor === 0 || capMinor > limits.maxCapMinor)) {
      setError(`Enter a cap above 0 and at most ${money(limits.maxCapMinor)}, or leave it empty.`);
      return;
    }
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await savePaymentFee(
      session.csrfToken,
      {
        gateway: setting.gateway,
        currency: setting.currency,
        enabled,
        percent_bp: percentBp,
        flat_minor: flatMinor,
        flat_waived_below_minor: waivedMinor,
        cap_minor: capMinor,
        code,
      },
      fetchImpl,
    );
    setSaving(false);
    setCode('');
    if (result.kind === 'ok') onSaved();
    else setError(failure(result));
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label="Payment fee">
      <fieldset className="pc-form-section">
        <legend>Fee</legend>
        <Checkbox label="Customers pay the processing fee" checked={enabled} onChange={() => setEnabled((v) => !v)} />
        <div className="pc-form-grid">
          <TextField label="Percentage (%)" hint={`For example 1.5. At most ${formatRate(limits.maxPercentBp)}.`} inputMode="decimal" value={percent} onChange={(e) => setPercent(e.target.value)} />
          <TextField label={`Flat part (${setting.currency})`} hint={`For example 100. At most ${money(limits.maxFlatMinor)}.`} inputMode="decimal" value={flat} onChange={(e) => setFlat(e.target.value)} />
          <TextField
            label={`No flat part below (${setting.currency})`}
            hint="Optional. Invoices under this amount pay the percentage only."
            inputMode="decimal"
            value={waived}
            onChange={(e) => setWaived(e.target.value)}
          />
          <TextField label={`Cap (${setting.currency})`} hint={`Optional. The most a customer pays. At most ${money(limits.maxCapMinor)}.`} inputMode="decimal" value={cap} onChange={(e) => setCap(e.target.value)} />
        </div>
        <p className="pc-muted">Match the gateway's own pricing so the fee covers what it charges us.</p>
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
          Save
        </Button>
      </div>
    </form>
  );
}
