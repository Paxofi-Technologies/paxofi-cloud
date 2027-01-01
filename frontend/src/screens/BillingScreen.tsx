import { useEffect, useId, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, CreditCard, Modal, OrderItems, SettingList, SettingRow, TextField } from '../components';
import { ReceiptIcon, UserIcon, WalletIcon } from '../components/icons';
import { cancelOrder, fetchOrders, isHostingRenewal, orderItem, ORDER_STATUS_LABELS, type Order } from '../lib/checkout';
import { formatMoney } from '../lib/money';
import { TopUpButton } from './TopUpButton';
import { TransferAccountButton } from './TransferAccountButton';
import { InvoiceView } from './InvoiceView';
import { TopUpsCard } from './TopUpsCard';
import { BILLING_FIELDS, billingPhone, EMPTY_DETAILS, fetchBilling, formatRate, saveBilling, type BillingDetails, type BillingField, type BillingState } from '../lib/billing';

export interface BillingScreenProps {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  /** The name given at sign-up, offered until billing details are saved. */
  fullName?: string;
  /** What the role allows (THREAT-MODEL-IDENTITY §6.33). The server refuses the rest; these only hide it. */
  canPay?: boolean;
  canCancel?: boolean;
  canEditDetails?: boolean;
}

const LABELS: Record<BillingField, string> = {
  full_name: 'Full name',
  company: 'Company (optional)',
  address_line1: 'Address',
  address_line2: 'Address line 2 (optional)',
  city: 'City',
  region: 'State or region',
  postcode: 'Postcode',
  country: 'Country',
  phone: 'Phone',
  tin: 'Tax ID (TIN, optional)',
};

/** Billing details (SRS ACC-004): the name and address printed on invoices, and the account's billing currency. */
export function BillingScreen({ csrfToken, fetchImpl, fullName = '', canPay = true, canCancel = true, canEditDetails = true }: BillingScreenProps) {
  const [billing, setBilling] = useState<BillingState | null>(null);
  const [form, setForm] = useState<BillingDetails>(EMPTY_DETAILS);
  const [errors, setErrors] = useState<Partial<Record<BillingField | 'form', string>>>({});
  const [message, setMessage] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null);
  const [saving, setSaving] = useState(false);
  const countryId = useId();

  useEffect(() => {
    let active = true;
    void fetchBilling(fetchImpl).then((result) => {
      if (!active) return;
      if (result.kind === 'ok') {
        setBilling(result.billing);
        setForm(result.billing.details ?? { ...EMPTY_DETAILS, full_name: fullName });
      } else if (result.kind === 'error') {
        setMessage({ tone: 'danger', text: result.message });
      }
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, fullName]);

  // Credit paid an invoice (TF-9): the new balance, without touching a form being filled in.
  async function refreshCredit() {
    const result = await fetchBilling(fetchImpl);
    if (result.kind === 'ok') setBilling(result.billing);
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    setMessage(null);
    const result = await saveBilling({ ...form, phone: billingPhone(form.phone, form.country) }, csrfToken, fetchImpl);
    setSaving(false);
    if (result.kind === 'ok') {
      setBilling(result.billing);
      setForm(result.billing.details ?? form);
      setErrors({});
      setMessage({ tone: 'success', text: 'Billing details saved.' });
    } else if (result.kind === 'invalid') {
      setErrors(result.errors);
      setMessage({ tone: 'danger', text: 'Please correct the highlighted fields.' });
    } else {
      setMessage({ tone: 'danger', text: result.message });
    }
  }

  const set = (field: BillingField) => (value: string) => setForm((f) => ({ ...f, [field]: value }));

  return (
    <div className="pc-stack">
      <div className="pc-page-header">
        <div>
          <h1>Billing</h1>
          <p className="pc-muted">The name and address on your invoices, and the currency you pay in.</p>
        </div>
      </div>

      {message && <Alert tone={message.tone}>{message.text}</Alert>}

      {billing?.currency && (
        <div className="pc-records">
          {billing.credit !== null && <CreditCard credit={{ minor: billing.credit, currency: billing.currency }} onHold={billing.creditOnHold} action={canPay && (
                <>
                  <TopUpButton csrfToken={csrfToken} fetchImpl={fetchImpl} />
                  <TransferAccountButton csrfToken={csrfToken} fetchImpl={fetchImpl} />
                </>
              )} />}
        <Card title="How you pay" icon={<WalletIcon />} subtitle="The currency and tax on your orders.">
          <SettingList>
            <SettingRow
              label="Billing currency"
              note={
                billing.currencyLocked
                  ? 'Your currency is fixed by your first invoice. Contact support if you need to change it.'
                  : 'Accounts in Nigeria pay in naira; everyone else pays in US dollars. Your first invoice fixes the currency.'
              }
            >
              <strong>{billing.currency === 'NGN' ? 'Nigerian naira (NGN)' : 'US dollar (USD)'}</strong> {billing.currencyLocked ? <Badge tone="neutral">Fixed</Badge> : null}
            </SettingRow>
            {billing.tax && (
              <SettingRow label="Tax on your orders">
                <strong>
                  {billing.tax.name} {formatRate(billing.tax.rateBp)}
                </strong>
              </SettingRow>
            )}
          </SettingList>
        </Card>
        </div>
      )}

      <OrdersCard csrfToken={csrfToken} fetchImpl={fetchImpl} canPay={canPay} canCancel={canCancel} onPaid={() => void refreshCredit()} />
      <TopUpsCard fetchImpl={fetchImpl} />

      <Card title="Billing details" icon={<UserIcon />} subtitle="The name and address on your invoices.">
        {billing === null && message === null ? (
          <p className="pc-muted" role="status">
            Loading…
          </p>
        ) : (
          <form onSubmit={(e) => void submit(e)} noValidate>
            {!canEditDetails && <p className="pc-muted">Only the account owner can change billing details.</p>}
            <fieldset className="pc-fieldset" disabled={!canEditDetails}>
            <div className="pc-form-grid">
              {BILLING_FIELDS.filter((f) => f !== 'country').map((field) => (
                <TextField
                  key={field}
                  label={LABELS[field]}
                  value={form[field]}
                  onChange={(e) => set(field)(e.target.value)}
                  error={errors[field]}
                  autoComplete={AUTOCOMPLETE[field]}
                  maxLength={MAX[field]}
                  required={!field.endsWith('2') && !OPTIONAL.has(field)}
                  {...(field === 'phone' ? { type: 'tel', hint: 'Nigerian numbers can start with 0; other countries need the + code.' } : {})}
                  className={field === 'address_line1' || field === 'address_line2' ? 'pc-form-grid__wide' : undefined}
                />
              ))}
              <div className={['pc-field', errors.country ? 'pc-field--invalid' : ''].filter(Boolean).join(' ')}>
                <label className="pc-field__label" htmlFor={countryId}>
                  {LABELS.country}
                </label>
                <select id={countryId} className="pc-input" value={form.country} onChange={(e) => set('country')(e.target.value)} autoComplete="country" required>
                  <option value="">Choose a country</option>
                  {(billing?.countries ?? []).map((c) => (
                    <option key={c.code} value={c.code}>
                      {c.name}
                    </option>
                  ))}
                </select>
                {errors.country && <p className="pc-field__error">{errors.country}</p>}
              </div>
            </div>
            </fieldset>
            {errors.form && <Alert tone="danger">{errors.form}</Alert>}
            {canEditDetails && (
              <div className="pc-row pc-form-actions">
                <Button type="submit" disabled={saving}>
                  {saving ? 'Saving…' : 'Save billing details'}
                </Button>
              </div>
            )}
          </form>
        )}
      </Card>
    </div>
  );
}

/** The account's orders (ORD-004): snapshot totals, newest first. */
function OrdersCard({ csrfToken, fetchImpl, canPay, canCancel, onPaid }: { csrfToken: string; fetchImpl?: typeof fetch | undefined; canPay: boolean; canCancel: boolean; onPaid: () => void }) {
  const [orders, setOrders] = useState<Order[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [viewing, setViewing] = useState<Order | null>(null);
  const [cancelling, setCancelling] = useState<Order | null>(null);
  const [cancelError, setCancelError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [reload, setReload] = useState(0);
  const [notice, setNotice] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    void fetchOrders(1, fetchImpl).then((r) => {
      if (!active) return;
      if (r.kind === 'ok') setOrders(r.orders);
      else setError(r.message);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, reload]);

  function closeCancel() {
    if (busy) return;
    setCancelling(null);
    setCancelError(null);
  }

  async function confirmCancel() {
    if (cancelling === null) return;
    setBusy(true);
    setCancelError(null);
    const result = await cancelOrder(csrfToken, cancelling.id, fetchImpl);
    setBusy(false);
    if (result.kind === 'error') {
      setCancelError(result.message);
      return;
    }
    setNotice(`Order ${cancelling.number} was cancelled.`);
    setCancelling(null);
    setReload((n) => n + 1);
  }

  return (
    <Card title="Orders" icon={<ReceiptIcon />} subtitle="Your orders and their invoices, newest first.">
      {error && <Alert tone="danger">{error}</Alert>}
      {notice && (
<Alert tone="success">{notice}</Alert>
      )}
      {orders === null && !error && (
        <p className="pc-muted" role="status">
          Loading…
        </p>
      )}
      {orders?.length === 0 && <p className="pc-muted">No orders yet.</p>}
      {orders && orders.length > 0 && (
        <div className="pc-table-scroll pc-table-scroll--stack">
          <table className="pc-table" role="table">
            <thead role="rowgroup">
              <tr role="row">
                <th scope="col" role="columnheader">Order</th>
                <th scope="col" role="columnheader">Placed</th>
                <th scope="col" role="columnheader">Items</th>
                <th scope="col" role="columnheader">Status</th>
                <th scope="col" role="columnheader">Invoice</th>
                <th scope="col" role="columnheader" className="pc-num">
                  Total
                </th>
                <th scope="col" role="columnheader">
                  <span className="pc-visually-hidden">Invoice</span>
                </th>
              </tr>
            </thead>
            <tbody role="rowgroup">
              {orders.map((o) => (
                <tr role="row" key={o.id}>
                  <td role="cell" className="pc-nowrap">
                    <strong>{o.number}</strong>
                  </td>
                  <td role="cell" data-label="Placed">{new Date(o.placedAt).toLocaleString('en-NG', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Africa/Lagos' })}</td>
                  <td role="cell" className="pc-table__items" data-label="Items">
                  <OrderItems domains={o.lines.map(orderItem)} publicDomains={o.lines.filter((l) => l.whoisPrivacy === 'public').map((l) => l.domain)} />
                </td>
                  <td role="cell" data-label="Status">
                    <Badge tone={o.status === 'pending_payment' ? 'warning' : o.status === 'fulfilled' ? 'success' : 'neutral'}>{ORDER_STATUS_LABELS[o.status] ?? o.status}</Badge>
                    {o.simulated && (
                      <>
                        {' '}
                        <Badge tone="warning">Simulated</Badge>
                      </>
                    )}
                  </td>
                  <td role="cell" className="pc-nowrap" data-label="Invoice">{o.invoiceNumber}</td>
                  <td role="cell" className="pc-num" data-label="Total">{formatMoney({ minor: o.total, currency: o.currency })}</td>
                  <td role="cell">
                    <div className="pc-row">
                      <Button variant="secondary" onClick={() => setViewing(o)} aria-haspopup="dialog" aria-label={`View invoice ${o.invoiceNumber}`}>
                        View invoice
                      </Button>
                      {canCancel && o.status === 'pending_payment' && !isHostingRenewal(o) && (
                        <Button variant="ghost" onClick={() => setCancelling(o)} aria-haspopup="dialog" aria-label={`Cancel order ${o.number}`}>
                          Cancel order
                        </Button>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <Modal open={viewing !== null} title={viewing ? `Invoice ${viewing.invoiceNumber}` : 'Invoice'} size="lg" onClose={() => setViewing(null)}>
        {viewing && (
          <InvoiceView
            key={viewing.id}
            orderId={viewing.id}
            csrfToken={csrfToken}
            fetchImpl={fetchImpl}
            canPay={canPay}
            onPaid={() => {
              setReload((n) => n + 1);
              onPaid();
            }}
          />
        )}
      </Modal>
      <Modal
        open={cancelling !== null}
        title={cancelling ? `Cancel order ${cancelling.number}?` : 'Cancel order?'}
        description="The invoice will be cancelled and cannot be paid afterwards. To buy these items later, place a new order at the prices shown then."
        onClose={closeCancel}
        footer={
          <div className="pc-row pc-form-actions">
            <Button variant="secondary" onClick={closeCancel} disabled={busy}>
              Keep order
            </Button>
            <Button variant="danger" onClick={() => void confirmCancel()} disabled={busy}>
              {busy ? 'Cancelling…' : 'Cancel order'}
            </Button>
          </div>
        }
      >
        {cancelError && <Alert tone="danger">{cancelError}</Alert>}
      </Modal>
    </Card>
  );
}

// CD-30: the postcode is required, because registrars need it for every domain.
const OPTIONAL = new Set<BillingField>(['company', 'address_line2', 'tin']);
const MAX: Record<BillingField, number> = { full_name: 100, company: 100, address_line1: 120, address_line2: 120, city: 80, region: 80, postcode: 20, country: 2, phone: 24, tin: 32 };
const AUTOCOMPLETE: Record<BillingField, string> = {
  full_name: 'name',
  company: 'organization',
  address_line1: 'address-line1',
  address_line2: 'address-line2',
  city: 'address-level2',
  region: 'address-level1',
  postcode: 'postal-code',
  country: 'country',
  phone: 'tel',
  tin: 'off',
};
