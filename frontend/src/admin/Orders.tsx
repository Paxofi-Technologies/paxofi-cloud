import { useEffect, useId, useState, type FormEvent, type ReactNode } from 'react';
import { Alert, Badge, Button, Card, Checkbox, Modal, TextField } from '../components';
import { CartIcon, GlobeIcon, ReceiptIcon, SearchIcon, ServerIcon, TransferIcon, UserIcon, WalletIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { formatWhen } from '../lib/activity';
import { changeFailed, changeOpen, UNCHANGEABLE_TEXT, type AbuseCategory } from '../lib/myDomains';
import { contactChangeOpen } from '../lib/domainContacts';
import { nameServerChangeOpen } from '../lib/nameServers';
import { formatMoney } from '../lib/money';
import { adminCreditNotePdfPath, adminInvoicePdfPath, downloadPdf } from '../lib/pdfDownload';
import { describeWait, type ApiResult } from '../lib/api';
import { fetchAdminOrder, fetchAdminOrders, fetchAdminRefunds, recordOutsideRefund, requestRefundCheck, cancelOrderAsStaff, actOnProvisioningJob, makeJobLinePrivate, makeDomainPrivate, placeAbuseHold, recordRegistrarHold, releaseAbuseHold, ABUSE_HOLD_CATEGORIES, releaseHeldOrder, ORDER_CANCEL_REASONS, FRAUD_RELEASE_REASONS, type StaffJobAction, type AdminOutsideRefund, type RefundCheckStatus, type AdminRefundsResult, type StaffSession, type AdminOrderDetail, type AdminOrderFilters, type AdminOrderRefund, type AdminOrderResult, type AdminOrdersResult, type AdminPaymentAttempt, type AdminProvisioningJob, type AdminOrderDomain, type AdminOrderLine } from './adminApi';
import { REFUND_DESTINATION_LABELS, REFUND_FAILURE_LABELS, RefundState, RequestForm, refundFailure, type RefundStart } from './Refunds';
import { formatRate } from './TaxRates';
import { isStepUpCode, STEP_UP_CODE_MISSING, STEP_UP_CODE_WRONG, StepUpCodeField } from './StepUpCode';
import { hostingLabel } from '../lib/hosting';

export const ORDER_STATUS_LABELS: Record<string, string> = {
  pending_payment: 'Awaiting payment',
  paid: 'Paid',
  cancelled: 'Cancelled',
  expired: 'Expired',
  fraud_review: 'Under review',
  fulfilling: 'Registering',
  fulfilled: 'Completed',
  partially_fulfilled: 'Partly completed',
  failed: 'Failed',
};

const ORDER_STATUS_TONES: Record<string, Tone> = {
  pending_payment: 'warning',
  paid: 'info',
  fraud_review: 'warning',
  fulfilling: 'info',
  fulfilled: 'success',
  partially_fulfilled: 'warning',
  failed: 'danger',
};

const INVOICE_STATUS_LABELS: Record<string, string> = {
  draft: 'Draft',
  unpaid: 'Unpaid',
  paid: 'Paid',
  partially_paid: 'Part paid',
  cancelled: 'Cancelled',
  refunded: 'Refunded',
};

export const ATTEMPT_STATE_LABELS: Record<string, string> = {
  initiated: 'Starting',
  pending: 'At checkout',
  succeeded: 'Succeeded',
  failed: 'Failed',
  abandoned: 'Abandoned',
  unknown: 'Not confirmed',
  amount_mismatch: 'Amount mismatch',
  refunded: 'Refunded',
  partially_refunded: 'Part refunded',
};

const ATTEMPT_STATE_TONES: Record<string, Tone> = {
  succeeded: 'success',
  failed: 'danger',
  amount_mismatch: 'danger',
  unknown: 'warning',
  pending: 'info',
};

const GATEWAY_LABELS: Record<string, string> = { paystack: 'Paystack', flutterwave: 'Flutterwave' };


const JOB_LABELS: Record<AdminProvisioningJob['state'], string> = {
  queued: 'Queued',
  running: 'Running',
  retry_wait: 'Retrying',
  succeeded: 'Done',
  failed: 'Failed',
  needs_staff: 'Needs staff',
};
const JOB_TONES: Record<AdminProvisioningJob['state'], 'neutral' | 'warning' | 'success' | 'danger'> = {
  queued: 'neutral',
  running: 'neutral',
  retry_wait: 'warning',
  succeeded: 'success',
  failed: 'danger',
  needs_staff: 'danger',
};
/** PV-32: each job code as a sentence a member can act on; the code stays beside it. */
export const JOB_CODE_TEXT: Record<string, string> = {
  renewal_not_ready: 'The renewal is still being recorded. It tries again by itself.',
  renewal_closed: 'This renewal had already ended when it was paid. Refund it.',
  term_moved: 'The hosting no longer ends on the day this renewal starts from, so no new period was given. Check its dates on Hosting accounts, then refund it.',
  writes_disabled: 'Real registrations are switched off on this server. Turn them on (go-live checklist §3), then retry.',
  circuit_open: 'The registrar has been failing, so calls to it are paused for a few minutes. The job will try again by itself and has not used up an attempt.',
  registrar_paused: 'New orders at this registrar are paused on the Switches page. The order waits and goes ahead by itself once the pause ends. It has not used up an attempt.',
  loss_hold: 'The registrar now costs more than the customer paid. Approve the price to register at a loss, or give up and refund.',
  cost_unknown: 'No current registrar cost or exchange rate, so the price could not be checked. Sync costs and rates, then retry, or approve the price.',
  premium_name: 'Just before buying, the registrar said this name is now premium, so it was not bought at the standard price. Retry to ask again, or give up and refund.',
  domain_taken: 'Just before buying, the registrar said this name is now taken. Nothing was bought; a refund for the line starts automatically.',
  domain_unavailable: 'Just before buying, the registrar said this name cannot be registered (reserved or blocked). Nothing was bought; a refund for the line starts automatically.',
  availability_unknown: 'The registrar could not confirm the name was still free just before buying. The job will ask again by itself.',
  availability_unchecked: 'No registrar check is connected for this name, so it could not be confirmed free before buying. Connect DomainNameAPI under API providers, then retry.',
  registrar_unsupported: 'This domain was priced at a registrar we cannot register with automatically yet.',
  postcode_missing: "This registrar requires a postcode, and the invoice's bill-to details have none. Give up and refund, or ask the customer to order again with a postcode.",
  registrant_invalid: "The invoice's bill-to details are incomplete, or use characters the registrar refuses (some accept plain English letters only), so the registrar would refuse them.",
  nameservers_invalid: 'The default name-server setting on the server is invalid. Fix it, then retry.',
  dns_unavailable: 'This domain is set to use our name servers, but no DNS server is connected here, so nothing was bought. Connect our DNS servers, then retry.',
  dns_zone_pending: 'Our DNS servers did not answer while the domain was being set up there. Nothing was bought yet; the job will try again by itself.',
  dns_zone_failed: 'Our DNS servers refused to set up this domain, so nothing was bought. Check the DNS server, then retry, or give up and refund.',
  dns_zone_in_use: 'Our list says another customer still holds this name, but the registry says it is free. Nothing was bought and no DNS record was touched. Find out who holds it, then retry, or give up and refund.',
  period_unsupported: 'Only one-year registrations are automatic today.',
  credential_missing: 'No registrar credential is saved. Add it under API providers, then retry.',
  registrar_unauthorised: 'The registrar refused our credential. Check it under API providers, then retry.',
  registrar_refused: 'The registrar refused the request (for example, the name is taken, or the domain was renewed too recently).',
  renewal_unconfirmed: "The registrar's expiry does not show this renewal yet, after an attempt that may have reached it. It is checked again; if it still does not show, check the domain at the registrar before retrying or refunding.",
  domain_not_at_registrar: 'The registrar says this domain is not in our account. Check where the domain is held before retrying or refunding.',
  renewal_processing: 'The registrar accepted the renewal and is still processing it. Its expiry is checked again automatically.',
  renewed_elsewhere: "The registrar's expiry already shows this renewal, but this job never sent one, so the domain was renewed some other way. Nothing was sent or charged. Check the domain at the registrar, then give up and refund or mark it as done.",
  renewal_term_limit: 'Renewing would take the domain past the 10-year limit, so nothing was sent. Give up and refund.',
  simulated_mismatch: 'This line and its domain disagree on whether they are simulated (staging test data), so nothing was sent.',
  registrar_balance_low: 'Our account at the registrar does not have enough funds for this order. Top it up, then retry.',
  privacy_unavailable: 'The registrar refused WHOIS privacy for this name. Switch privacy off for the extension, then ask the customer to agree to publication or refund the line.',
  registration_unconfirmed: 'The domain was not found in our registrar account after an attempt that may have reached it.',
  registration_pending: 'The registrar accepted the registration and is still processing it at the registry. It is checked again automatically.',
  registrar_error: 'The registrar had an error after the request was sent.',
  reply_unreadable: "The registrar's reply could not be read.",
  transport: 'The registrar could not be reached in time.',
  rate_limited: 'The registrar asked us to slow down.',
  worker_lost: 'The worker stopped during an attempt.',
  handler_error: 'An unexpected error happened during an attempt.',
  line_missing: 'The order line or its domain could not be read.',
  no_handler: 'Nothing on this server handles this kind of job yet.',
  transfer_pending: 'The registrar accepted the transfer and is waiting for the registry and the current registrar. The status is checked every 6 hours, for up to 7 days.',
  transfer_rejected: 'The transfer was refused (for example, the transfer code was wrong, the domain is locked at its current registrar, or it is too soon after a registration or transfer). Nothing was transferred, so the line is refunded.',
  transfer_timeout: 'The transfer was still not complete 7 days after it was sent. Check it at the registrar: retry if it is still pending, or give up and refund if it was cancelled.',
  transfer_lost: 'The registrar no longer shows a transfer it had accepted. Check it at the registrar before retrying or refunding.',
  transfer_unconfirmed: 'The registrar does not show this transfer, after an attempt that may have reached it. It is checked again; if it still does not show, check at the registrar before retrying or refunding.',
  transfer_expiry_unknown: "The registrar says the transfer is complete but gave no readable expiry, so the domain is not recorded yet. It is checked again; if it keeps failing, check the domain at the registrar.",
  privacy_pending: 'The transfer is complete, but the WHOIS privacy the customer ordered could not be set yet. It is tried again before the domain is recorded.',
  privacy_not_applied: 'The transfer is complete and the domain is now with us, but the registrar refused to set the WHOIS privacy the customer ordered. Fix the cause at the registrar, then retry. Do not give up: that would refund a domain the customer now holds.',
  auth_code_missing: "The customer's transfer code is no longer kept, so nothing was sent. Give up and refund; the customer can order the transfer again.",
  auth_code_invalid: "The customer's transfer code could not be read for this domain, so nothing was sent. Give up and refund; the customer can order the transfer again.",
  waiting_for_domain: 'The hosting waits until the domain in the same order is registered. It goes ahead by itself.',
  domain_not_registered: 'The domain in the same order could not be registered, so no hosting was created. A refund for the line starts automatically.',
  domain_not_active: "The domain is not active in the customer's account (expired, moved away or on hold), so no hosting was created. Fix that, then retry, or give up and refund.",
  domain_unproven: 'The TXT record that proves the domain is the customer\'s can no longer be seen, so no hosting was created. Ask the customer to put it back, then retry, or give up and refund.',
  proof_no_answer: 'The TXT record that proves the domain could not be read. It is tried again automatically.',
  hosting_writes_off: 'Hosting changes are switched off on the Switches page, so nothing was sent. Turn the switch on, then retry.',
  no_server_room: 'No open hosting server has room and this package, or the last check is over 30 minutes old. Look at Hosting servers, then retry.',
  no_user_name: 'No free user name was found on the server. It is tried again automatically.',
  already_hosted: 'This domain already has hosting with us. Nothing was created; give up and refund.',
  account_unconfirmed: 'The server was asked to create the account but has not shown it yet. It is checked again automatically, and never created twice.',
  account_differs: 'The server has an account with our user name but another domain or package. Nothing was changed. Check it on the server before retrying or refunding.',
  server_paused: 'The hosting server has been failing, so calls to it are paused for a few minutes. The job will try again by itself and has not used up an attempt.',
  server_unreachable: 'The hosting server could not be reached in time.',
  server_refused: 'The hosting server refused the request, so no account was created or changed. Check the server, then retry, or give up and refund.',
  change_unconfirmed: 'The hosting server was asked to change the plan but did not confirm it. It is checked again automatically. Before giving up, look at the account\'s package on the server.',
  change_closed: 'This invoice was paid after its change of plan had ended, so nothing was changed. Give up and refund, or ask the customer to change plan again.',
  service_not_active: 'The hosting is suspended, ended or past its paid period, so its plan was not changed. Give up and refund, or make it active and retry.',
  server_bad_answer: "The hosting server's reply could not be read.",
  staff_gave_up: 'A staff member gave up on this job.',
};

/** PV-35, PV-40: why an automatic refund was left to staff, in plain words. */
export const COMPENSATION_CODE_TEXT: Record<string, string> = {
  no_payment: 'No card or bank payment paid this invoice, so nothing could be sent back automatically.',
  several_payments: 'More than one payment paid this invoice. Refund the failed lines by hand from the right payment.',
  currency_mismatch: "The payment was not in the invoice's currency. Refund the failed lines by hand.",
  refund_exists: 'This payment already had a refund, so the failed lines were not refunded automatically. Check what is left and refund by hand if needed.',
  not_refundable: 'The amount for the failed lines does not fit what is left to refund on the payment. Refund by hand if needed.',
};

const JOB_ACTION_LABELS: Record<StaffJobAction, string> = {
  retry: 'Retry',
  approve_price: 'Approve the price',
  register_again: 'Register again',
  give_up: 'Give up',
};

/** PV-287: every transfer in is held for a staff check, so its hold is not a country mismatch. */
/** THREAT-MODEL-HOSTING.md HO-7: where a hosting line's domain comes from. */
const HOSTING_DOMAIN: Record<string, string> = { cart: 'new domain in this order', account: 'domain already with us', outside: 'domain held elsewhere' };

const isTransferIn = (lines: readonly AdminOrderLine[]): boolean => lines.some((l) => l.kind === 'domain_transfer_in');

function OrderStatus({ status }: { status: string }) {
  return <Badge tone={ORDER_STATUS_TONES[status] ?? 'neutral'}>{ORDER_STATUS_LABELS[status] ?? status}</Badge>;
}

function AttemptState({ state }: { state: string }) {
  return <Badge tone={ATTEMPT_STATE_TONES[state] ?? 'neutral'}>{ATTEMPT_STATE_LABELS[state] ?? state}</Badge>;
}

/**
 * The staff Orders screen (THREAT-MODEL-PAYMENTS.md PY-21): read-only, for
 * staff with `customer.view`. Search is exact-match only; searches and order
 * views are recorded in the audit log. Everything is rendered as text.
 * Members who also hold `billing.refund.issue` get "Refund this payment",
 * which opens the Refunds request form (PY-26); the refund endpoint checks
 * that permission, the code and the money again.
 */
export function OrdersPage({
  fetchImpl,
  session,
  initialOrder = null,
  onOpenDns,
}: {
  fetchImpl?: typeof fetch | undefined;
  session?: StaffSession | undefined;
  /** Set when an order is opened from another page. */
  initialOrder?: string | null | undefined;
  /** PV-359: opens Customer DNS for a domain on the order. */
  onOpenDns?: ((domain: string) => void) | undefined;
}) {
  const [selected, setSelected] = useState<string | null>(initialOrder);
  // The list keeps its filters and page while an order is open.
  const [status, setStatus] = useState('');
  const [attention, setAttention] = useState(false);
  const [q, setQ] = useState('');
  const [applied, setApplied] = useState<Omit<AdminOrderFilters, 'before'>>({ status: '', attention: false, q: '' });
  const [cursors, setCursors] = useState<(string | null)[]>([null]);
  const [result, setResult] = useState<AdminOrdersResult | 'loading'>('loading');
  const statusId = useId();
  const before = cursors[cursors.length - 1] ?? null;

  useEffect(() => {
    let active = true;
    void fetchAdminOrders({ ...applied, before }, fetchImpl).then((next) => {
      if (active) setResult(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, applied, before]);

  function search(event: FormEvent) {
    event.preventDefault();
    setResult('loading');
    setApplied({ status, attention, q: q.trim() });
    setCursors([null]);
  }

  function turnPage(next: (c: (string | null)[]) => (string | null)[]) {
    setResult('loading');
    setCursors(next);
  }

  if (selected !== null) return <OrderDetailView id={selected} fetchImpl={fetchImpl} session={session} onOpenDns={onOpenDns} onBack={() => setSelected(null)} />;

  const loaded = result !== 'loading' && result.kind === 'loaded' ? result : null;

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Orders</h1>
          <p className="pc-muted">
            Every customer order, newest first. Read-only, except that staff with refund access can cancel an unpaid order or refund a payment. Your searches and the orders you
            open are recorded in the audit log.
          </p>
        </div>
      </div>
      <Card title="Find orders" icon={<SearchIcon />}>
        <form className="pc-admin__filters" onSubmit={search}>
          <TextField
            label="Search"
            hint="An order or invoice number, payment reference, order or account ID, or the customer’s full email address"
            value={q}
            onChange={(e) => setQ(e.target.value)}
            autoComplete="off"
            spellCheck={false}
            maxLength={254}
          />
          <div className="pc-field">
            <label className="pc-field__label" htmlFor={statusId}>
              Status
            </label>
            <select id={statusId} className="pc-input" value={status} onChange={(e) => setStatus(e.target.value)}>
              <option value="">Any status</option>
              {Object.entries(ORDER_STATUS_LABELS).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </select>
          </div>
          <Checkbox label="Needs attention only" checked={attention} onChange={(e) => setAttention(e.target.checked)} />
          <Button type="submit">Search</Button>
        </form>
      </Card>
      <Card title="Orders" icon={<CartIcon />}>
        {result === 'loading' && <p className="pc-muted">Loading orders…</p>}
        {result !== 'loading' && result.kind === 'invalid_filter' && (
          <Alert tone="warning">Search needs a whole value: an order number like PXO-2026-000123, an invoice number, a payment reference, a 32-character ID or a full email address.</Alert>
        )}
        {result !== 'loading' && result.kind === 'forbidden' && <Alert tone="danger">Your roles do not include customer orders.</Alert>}
        {result !== 'loading' && result.kind === 'throttled' && <Alert tone="warning">Too many requests. Wait a minute and try again.</Alert>}
        {result !== 'loading' && result.kind === 'failed' && <Alert tone="danger">The orders could not be loaded. Try again shortly.</Alert>}
        {loaded && (
          <>
            {loaded.orders.length === 0 ? (
              <p className="pc-muted">No orders match.</p>
            ) : (
              <div className="pc-table-scroll pc-table-scroll--stack">
                <table role="table" className="pc-table">
                  <caption className="pc-visually-hidden">Orders, newest first</caption>
                  <thead role="rowgroup">
                    <tr role="row">
                      <th role="columnheader" scope="col">Order</th>
                      <th role="columnheader" scope="col">Placed</th>
                      <th role="columnheader" scope="col">Customer</th>
                      <th role="columnheader" scope="col">Total</th>
                      <th role="columnheader" scope="col">Status</th>
                      <th role="columnheader" scope="col">Payment</th>
                    </tr>
                  </thead>
                  <tbody role="rowgroup">
                    {loaded.orders.map((order) => (
                      <tr role="row" key={order.id}>
                        <td role="cell">
                          <button type="button" className="pc-link-button" onClick={() => setSelected(order.id)}>
                            {order.number}
                          </button>
                          {order.flagged && (
                            <>
                              {' '}
                              <Badge tone="warning">Flagged</Badge>
                            </>
                          )}
                        </td>
                        <td data-label="Placed" role="cell">{formatWhen(order.placedAt)}</td>
                        <td data-label="Customer" role="cell">
                          <span className="pc-table__primary">{order.ownerName ?? 'No owner'}</span>
                          {order.ownerEmail !== null && (
                            <>
                              <br />
                              <span className="pc-muted">{order.ownerEmail}</span>
                            </>
                          )}
                        </td>
                        <td data-label="Total" role="cell">{formatMoney({ minor: order.totalMinor, currency: order.currency })}</td>
                        <td data-label="Status" role="cell">
                          <OrderStatus status={order.status} />
                        </td>
                        <td data-label="Payment" role="cell">
                          {order.invoiceStatus !== null ? (INVOICE_STATUS_LABELS[order.invoiceStatus] ?? order.invoiceStatus) : 'No invoice'}
                          {order.lastAttemptState !== null && (
                            <>
                              <br />
                              <AttemptState state={order.lastAttemptState} />{' '}
                              <span className="pc-muted">
                                {order.attempts} {order.attempts === 1 ? 'try' : 'tries'}
                              </span>
                            </>
                          )}
                          {order.outsideRefund && (
                            <>
                              <br />
                              <Badge tone="warning">Outside refund</Badge>
                            </>
                          )}
                          {order.needsStaff && (
                            <>
                              <br />
                              <Badge tone="warning">Needs staff</Badge>
                            </>
                          )}
                          {order.refundFailed && (
                            <>
                              <br />
                              <Badge tone="danger">Refund failed</Badge>
                            </>
                          )}
                          {order.refundUndecided && (
                            <>
                              <br />
                              <Badge tone="warning">Refund needs a decision</Badge>
                            </>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
            <nav className="pc-admin__row" aria-label="Order pages">
              <Button variant="secondary" disabled={cursors.length <= 1} onClick={() => turnPage((c) => c.slice(0, -1))}>
                Newer
              </Button>
              <Button variant="secondary" disabled={loaded.nextBefore === null} onClick={() => turnPage((c) => [...c, loaded.nextBefore])}>
                Older
              </Button>
            </nav>
          </>
        )}
      </Card>
    </>
  );
}

function OrderDetailView({
  id,
  fetchImpl,
  session,
  onOpenDns,
  onBack,
}: {
  id: string;
  fetchImpl?: typeof fetch | undefined;
  session?: StaffSession | undefined;
  onOpenDns?: ((domain: string) => void) | undefined;
  onBack: () => void;
}) {
  const [result, setResult] = useState<AdminOrderResult | 'loading'>('loading');
  const [version, setVersion] = useState(0);
  const [refunding, setRefunding] = useState<RefundStart | null>(null);
  const [recording, setRecording] = useState<AdminOutsideRefund | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  // Payments ER-7: the outcome of the last "Check the gateway for refunds".
  const [checkMessage, setCheckMessage] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null);
  const [checking, setChecking] = useState<string | null>(null);
  // Payments SC-1: the "Cancel order" dialog.
  const [cancelling, setCancelling] = useState(false);
  // Provisioning PV-65: the "Release for delivery" dialog.
  const [releasing, setReleasing] = useState(false);
  // Provisioning PV-25: the job action dialog.
  const [jobAction, setJobAction] = useState<{ job: AdminProvisioningJob; action: StaffJobAction } | null>(null);
  // Provisioning PV-108 (2): the "Make WHOIS private" dialog.
  const [privateJob, setPrivateJob] = useState<AdminProvisioningJob | null>(null);
  // Provisioning PV-123: the "Make private" dialog for a registered domain.
  const [privateDomain, setPrivateDomain] = useState<AdminOrderDomain | null>(null);
  const mayManageJobs = session !== undefined && session.permissions.includes('provisioning.job.manage');
  // PV-336 to PV-338: abuse holds need service.suspend.abuse; the server checks it, the code and the second person again.
  const mayHold = session !== undefined && session.permissions.includes('service.suspend.abuse');
  const [abuseAction, setAbuseAction] = useState<{ domain: AdminOrderDomain; action: AbuseHoldAction } | null>(null);
  const mayRefund = session !== undefined && session.permissions.includes('billing.refund.issue');
  const mayRecord = session !== undefined && session.permissions.includes('billing.refund.issue');

  async function checkGateway(reference: string) {
    if (session === undefined) return;
    setNotice(null);
    setCheckMessage(null);
    setChecking(reference);
    const r = await requestRefundCheck(session.csrfToken, reference, fetchImpl);
    setChecking(null);
    if (r.kind === 'ok') {
      setCheckMessage({ tone: 'success', text: `A gateway check for ${reference} is queued. The payments worker runs it within a minute or two; reload to see the result.` });
      setVersion((v) => v + 1);
    } else if (r.kind === 'throttled') {
      setCheckMessage({ tone: 'danger', text: `Too many checks asked for. Try again in ${describeWait(r.retryAfterSeconds)}.` });
    } else if (r.kind === 'rejected' && r.code === 'payment_not_checkable') {
      setCheckMessage({ tone: 'danger', text: 'Only a paid payment with a gateway transaction can be checked.' });
    } else if (r.kind === 'rejected' && r.code === 'permission_denied') {
      setCheckMessage({ tone: 'danger', text: 'Your roles do not include refunds.' });
    } else {
      setCheckMessage({ tone: 'danger', text: 'The check could not be queued. Try again shortly.' });
    }
  }

  useEffect(() => {
    let active = true;
    void fetchAdminOrder(id, fetchImpl).then((next) => {
      if (active) setResult(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, id, version]);

  const back = (
    <Button variant="secondary" onClick={onBack}>
      Back to orders
    </Button>
  );

  if (result === 'loading') return <Card title="Order" icon={<CartIcon />}>Loading the order…</Card>;
  if (result.kind !== 'loaded') {
    const message =
      result.kind === 'not_found'
        ? 'That order does not exist.'
        : result.kind === 'forbidden'
          ? 'Your roles do not include customer orders.'
          : result.kind === 'throttled'
            ? 'Too many requests. Wait a minute and try again.'
            : 'The order could not be loaded. Try again shortly.';
    return (
      <Card title="Order" icon={<CartIcon />}>
        <Alert tone={result.kind === 'failed' || result.kind === 'forbidden' ? 'danger' : 'warning'}>{message}</Alert>
        {back}
      </Card>
    );
  }

  return (
    <>
      {notice && <Alert tone="success">{notice}</Alert>}
      {checkMessage && <Alert tone={checkMessage.tone}>{checkMessage.text}</Alert>}
      <OrderDetailBody
        detail={result.detail}
        back={back}
        fetchImpl={fetchImpl}
        checking={checking}
        onCheck={mayRefund ? (reference) => void checkGateway(reference) : undefined}
        onCancelOrder={
          mayRefund
            ? () => {
                setNotice(null);
                setCheckMessage(null);
                setCancelling(true);
              }
            : undefined
        }
        onRefund={
          mayRefund
            ? (start) => {
                setNotice(null);
                setRefunding(start);
              }
            : undefined
        }
        onRecord={
          mayRecord
            ? (outside) => {
                setNotice(null);
                setRecording(outside);
              }
            : undefined
        }
        onRelease={
          mayManageJobs
            ? () => {
                setNotice(null);
                setCheckMessage(null);
                setReleasing(true);
              }
            : undefined
        }
        onJobAction={
          mayManageJobs
            ? (job, action) => {
                setNotice(null);
                setCheckMessage(null);
                setJobAction({ job, action });
              }
            : undefined
        }
        onMakePrivate={
          mayManageJobs
            ? (job) => {
                setNotice(null);
                setCheckMessage(null);
                setPrivateJob(job);
              }
            : undefined
        }
        onMakeDomainPrivate={
          mayManageJobs
            ? (domain) => {
                setNotice(null);
                setCheckMessage(null);
                setPrivateDomain(domain);
              }
            : undefined
        }
        onAbuseHold={
          mayHold
            ? (domain, action) => {
                setNotice(null);
                setCheckMessage(null);
                setAbuseAction({ domain, action });
              }
            : undefined
        }
        onOpenDns={onOpenDns}
        staffId={session?.id}
      />
      {session !== undefined && (
        <Modal
          open={abuseAction !== null}
          title={abuseAction !== null ? `${ABUSE_ACTION_TITLES[abuseAction.action]}: ${abuseAction.domain.name}` : 'Abuse hold'}
          description={abuseAction !== null ? ABUSE_ACTION_HINTS[abuseAction.action] : undefined}
          onClose={() => setAbuseAction(null)}
        >
          {abuseAction !== null && (
            <AbuseHoldForm
              key={`${abuseAction.domain.id}-${abuseAction.action}`}
              domain={abuseAction.domain.name}
              action={abuseAction.action}
              submit={(category, reason, code) => {
                const domainId = abuseAction.domain.id;
                if (abuseAction.action === 'place') return placeAbuseHold(session.csrfToken, { domain_id: domainId, category, reason, code }, fetchImpl);
                if (abuseAction.action === 'registrar') return recordRegistrarHold(session.csrfToken, { domain_id: domainId, code }, fetchImpl);
                return releaseAbuseHold(session.csrfToken, { domain_id: domainId, reason, code }, fetchImpl);
              }}
              onCancel={() => setAbuseAction(null)}
              onDone={(message) => {
                setAbuseAction(null);
                setNotice(message);
                setVersion((v) => v + 1);
              }}
            />
          )}
        </Modal>
      )}
      {session !== undefined && (
        <Modal
          open={privateDomain !== null}
          title={privateDomain !== null ? `Make WHOIS private: ${privateDomain.name}` : 'Make WHOIS private'}
          description="The registrar will hide the customer's details for this domain. Only the customer can make it public again."
          onClose={() => setPrivateDomain(null)}
        >
          {privateDomain !== null && (
            <MakePrivateForm
              key={privateDomain.id}
              domain={privateDomain.name}
              submit={(reason, code) => makeDomainPrivate(session.csrfToken, { domain_id: privateDomain.id, reason, code }, fetchImpl)}
              doneMessage={`${privateDomain.name} will be made private at the registrar within a few minutes.`}
              onCancel={() => setPrivateDomain(null)}
              onDone={(message) => {
                setPrivateDomain(null);
                setNotice(message);
                setVersion((v) => v + 1);
              }}
            />
          )}
        </Modal>
      )}
      {session !== undefined && (
        <Modal
          open={privateJob !== null}
          title={privateJob !== null ? `Make WHOIS private: ${privateJob.domain}` : 'Make WHOIS private'}
          description="The customer chose to publish their details for this domain. Switch it to private before it is registered; it cannot be switched back to public."
          onClose={() => setPrivateJob(null)}
        >
          {privateJob !== null && (
            <MakePrivateForm
              key={privateJob.id}
              domain={privateJob.domain}
              submit={(reason, code) => makeJobLinePrivate(session.csrfToken, { job_id: privateJob.id, reason, code }, fetchImpl)}
              doneMessage={`${privateJob.domain} will be registered with WHOIS privacy. Retry the job when it is ready to register.`}
              onCancel={() => setPrivateJob(null)}
              onDone={(message) => {
                setPrivateJob(null);
                setNotice(message);
                setVersion((v) => v + 1);
              }}
            />
          )}
        </Modal>
      )}
      {session !== undefined && (
        <Modal
          open={jobAction !== null}
          title={jobAction !== null ? `${JOB_ACTION_LABELS[jobAction.action]}: ${jobAction.job.domain}` : 'Job action'}
          description="Only the job changes here; the provider worker runs it within a minute."
          onClose={() => setJobAction(null)}
        >
          {jobAction !== null && (
            <JobActionForm
              key={`${jobAction.job.id}-${jobAction.action}`}
              job={jobAction.job}
              action={jobAction.action}
              session={session}
              fetchImpl={fetchImpl}
              onCancel={() => setJobAction(null)}
              onDone={(message) => {
                setJobAction(null);
                setNotice(message);
                setVersion((v) => v + 1);
              }}
            />
          )}
        </Modal>
      )}
      {session !== undefined && (
        <Modal open={recording !== null} title="Record this refund" description="Asks to book a refund already made in the gateway's dashboard. A second staff member approves it; nothing is paid out again." onClose={() => setRecording(null)}>
          {recording !== null && (
            <RecordOutsideRefund
              key={`${recording.gateway}-${recording.gatewayRefundId}`}
              outside={recording}
              session={session}
              fetchImpl={fetchImpl}
              onCancel={() => setRecording(null)}
              onDone={(message) => {
                setRecording(null);
                setNotice(message);
                setVersion((v) => v + 1);
              }}
            />
          )}
        </Modal>
      )}
      {session !== undefined && (
        <Modal open={releasing} title="Release for delivery" description="Starts delivering this held order now. To reject it instead, cancel and refund it in full." onClose={() => setReleasing(false)}>
          {releasing && (
            <ReleaseOrderForm
              detail={result.detail}
              session={session}
              fetchImpl={fetchImpl}
              onCancel={() => setReleasing(false)}
              onDone={(message) => {
                setReleasing(false);
                setNotice(message);
                setVersion((v) => v + 1);
              }}
            />
          )}
        </Modal>
      )}
      {session !== undefined && (
        <Modal open={cancelling} title="Cancel this order" description="Only an unpaid order can be cancelled, and not while a payment is in progress." onClose={() => setCancelling(false)}>
          {cancelling && (
            <CancelOrderForm
              detail={result.detail}
              session={session}
              fetchImpl={fetchImpl}
              onCancel={() => setCancelling(false)}
              onDone={(message) => {
                setCancelling(false);
                setNotice(message);
                setVersion((v) => v + 1);
              }}
            />
          )}
        </Modal>
      )}
      {session !== undefined && (
        <Modal open={refunding !== null} title="Refund this payment" description="The server checks the amount left to refund and the approval rule again." onClose={() => setRefunding(null)}>
          {refunding !== null && (
            <RefundFromOrder
              key={refunding.reference}
              start={refunding}
              session={session}
              fetchImpl={fetchImpl}
              onCancel={() => setRefunding(null)}
              onDone={(message) => {
                setRefunding(null);
                setNotice(message);
                setVersion((v) => v + 1);
              }}
            />
          )}
        </Modal>
      )}
    </>
  );
}

/** Loads the refund reasons and limit, then the Refunds request form for one payment. */
export function RefundFromOrder({
  start,
  session,
  fetchImpl,
  onCancel,
  onDone,
}: {
  start: RefundStart;
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onDone: (message: string) => void;
}) {
  const [setup, setSetup] = useState<AdminRefundsResult | 'loading'>('loading');

  useEffect(() => {
    let active = true;
    // Pending refunds only: the smallest list, and the form needs just the reasons.
    void fetchAdminRefunds('pending_approval', fetchImpl).then((next) => {
      if (active) setSetup(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  if (setup === 'loading') return <p className="pc-muted">Loading…</p>;
  if (setup.kind !== 'loaded') {
    return (
      <>
        <Alert tone="danger">{setup.kind === 'forbidden' ? 'Your roles do not include refunds.' : 'The refund form could not be loaded. Try again shortly.'}</Alert>
        <div className="pc-modal__actions">
          <Button variant="secondary" onClick={onCancel}>
            Close
          </Button>
        </div>
      </>
    );
  }
  return <RequestForm data={setup.data} session={session} fetchImpl={fetchImpl} start={start} onCancel={onCancel} onDone={onDone} />;
}

/** Payments ER-11: books one completed outside refund with a reason and the member's fresh code. */
export function RecordOutsideRefund({
  outside,
  topUp = false,
  session,
  fetchImpl,
  onCancel,
  onDone,
}: {
  outside: AdminOutsideRefund;
  /** The payment was a top-up: no invoice, credit note or order. */
  topUp?: boolean;
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onDone: (message: string) => void;
}) {
  const [setup, setSetup] = useState<AdminRefundsResult | 'loading'>('loading');
  const [reason, setReason] = useState('');
  const [note, setNote] = useState('');
  const [code, setCode] = useState('');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const reasonId = useId();
  const noteId = useId();

  useEffect(() => {
    let active = true;
    void fetchAdminRefunds('pending_approval', fetchImpl).then((next) => {
      if (!active) return;
      setSetup(next);
      if (next.kind === 'loaded') setReason(next.data.reasons[0]?.code ?? '');
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await recordOutsideRefund(
      session.csrfToken,
      { gateway: outside.gateway, gateway_refund_id: outside.gatewayRefundId, reason, note: note.trim() === '' ? null : note.trim(), code },
      fetchImpl,
    );
    setSaving(false);
    setCode('');
    if (result.kind !== 'ok') {
      setError(refundFailure(result));
      return;
    }
    onDone('Sent for approval. Another staff member with refund approval must approve it on the Refunds page before it is booked.');
  }

  if (setup === 'loading') return <p className="pc-muted">Loading…</p>;
  if (setup.kind !== 'loaded') {
    return (
      <>
        <Alert tone="danger">{setup.kind === 'forbidden' ? 'Your roles do not include refunds.' : 'The form could not be loaded. Try again shortly.'}</Alert>
        <div className="pc-modal__actions">
          <Button variant="secondary" onClick={onCancel}>
            Close
          </Button>
        </div>
      </>
    );
  }
  return (
    <form onSubmit={(e) => void submit(e)} aria-label="Record an outside refund">
      <fieldset className="pc-form-section">
        <legend>Refund</legend>
        <p>
          {formatMoney({ minor: outside.amountMinor, currency: outside.currency })} refunded in the {outside.gateway} dashboard (gateway refund <code>{outside.gatewayRefundId}</code>) on payment <code>{outside.paymentReference}</code>.
        </p>
        <p className="pc-muted">Another staff member with refund approval must approve this on the Refunds page. {topUp ? 'Their approval takes this amount out of the customer’s credit in our books; they can already no longer spend it.' : 'Their approval issues a credit note for this amount and updates the ledger; a full refund cancels the order.'} The customer is not emailed.</p>
        <div className="pc-field">
          <label className="pc-field__label" htmlFor={reasonId}>
            Reason
          </label>
          <select id={reasonId} className="pc-input" value={reason} onChange={(e) => setReason(e.target.value)}>
            {setup.data.reasons.map((r) => (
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
          <span className="pc-field__hint">Seen by staff only. For example, who made the refund in the dashboard and why.</span>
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
          Send for approval
        </Button>
      </div>
    </form>
  );
}

/** Downloads an invoice or credit note PDF (INV-005, PD-1); the server checks customer.view and audits it. */
function PdfButton({ path, number, label, fetchImpl }: { path: string; number: string; label: string; fetchImpl?: typeof fetch | undefined }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  return (
    <>
      <Button
        variant="secondary"
        size="sm"
        disabled={busy}
        aria-label={label}
        onClick={() => {
          setBusy(true);
          setError(null);
          void downloadPdf(path, number, fetchImpl).then((r) => {
            setBusy(false);
            if (r.kind === 'error') setError(r.message);
          });
        }}
      >
        {busy ? 'Downloading…' : 'PDF'}
      </Button>
      {error !== null && (
        <span className="pc-small" role="alert">
          {' '}
          {error}
        </span>
      )}
    </>
  );
}

function OrderDetailBody({
  detail,
  back,
  onRefund,
  onCheck,
  onRecord,
  onCancelOrder,
  onRelease,
  onJobAction,
  onMakePrivate,
  onMakeDomainPrivate,
  onAbuseHold,
  onOpenDns,
  staffId,
  checking = null,
  fetchImpl,
}: {
  detail: AdminOrderDetail;
  back: ReactNode;
  onRefund?: ((start: RefundStart) => void) | undefined;
  onRecord?: ((outside: AdminOutsideRefund) => void) | undefined;
  onCheck?: ((reference: string) => void) | undefined;
  onCancelOrder?: (() => void) | undefined;
  onRelease?: (() => void) | undefined;
  onJobAction?: ((job: AdminProvisioningJob, action: StaffJobAction) => void) | undefined;
  onMakePrivate?: ((job: AdminProvisioningJob) => void) | undefined;
  onMakeDomainPrivate?: ((domain: AdminOrderDomain) => void) | undefined;
  onAbuseHold?: ((domain: AdminOrderDomain, action: AbuseHoldAction) => void) | undefined;
  onOpenDns?: ((domain: string) => void) | undefined;
  staffId?: string | undefined;
  checking?: string | null;
  fetchImpl?: typeof fetch | undefined;
}) {
  const { order, lines, invoice, attempts, refunds, outsideRefunds, provisioning, compensation, customer } = detail;
  const money = (minor: number) => formatMoney({ minor, currency: order.currency });
  const mismatch = attempts.some((a) => a.state === 'amount_mismatch');
  // Payments SC-5: offered only where the server would allow it; the server checks again.
  const cancellable = order.status === 'pending_payment' && invoice?.status === 'unpaid';
  // Provisioning PV-65: a held order whose invoice is still paid; the server checks again, including open refunds.
  const releasable = order.status === 'fraud_review' && invoice?.status === 'paid';
  const refundable = attempts.flatMap((a) => (a.refundableMinor !== null && a.refundableMinor > 0 ? [{ reference: a.reference, refundableMinor: a.refundableMinor, currency: a.currency }] : []));
  // SC-4: the whole order, so only when one payment holds all that is left to refund.
  const refundAll = order.status !== 'cancelled' && order.status !== 'expired' && refundable.length === 1 ? refundable[0] : undefined;

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>
            Order {order.number} <OrderStatus status={order.status} />
          </h1>
          <p className="pc-muted">
            Placed {formatWhen(order.placedAt)} · last changed {formatWhen(order.statusChangedAt)}
          </p>
        </div>
        <div className="pc-row">
          {onCancelOrder !== undefined && cancellable && (
            <Button variant="danger" onClick={onCancelOrder}>
              Cancel order
            </Button>
          )}
          {onRelease !== undefined && releasable && <Button onClick={onRelease}>Release for delivery</Button>}
          {onRefund !== undefined && refundAll !== undefined && (
            <Button variant="danger" onClick={() => onRefund(refundAll)}>
              Cancel and refund in full
            </Button>
          )}
          {back}
        </div>
      </div>
      {order.flagged && (
        <Alert tone="warning">
          {isTransferIn(lines)
            ? 'Every domain transfer in is held for a staff check once paid. Release it to start the transfer, or cancel and refund it in full.'
            : `This order was flagged for review when it was placed (billing country ${order.billingCountry}, visitor country ${order.visitorCountry ?? 'unknown'}).`}
        </Alert>
      )}
      {/* PV-341: what helps the person checking a transfer decide; none of it refuses anything by itself (PV-342). */}
      {detail.transferCheck !== null && (
        <Card title="Transfer check" icon={<TransferIcon />}>
          <dl className="pc-facts" aria-label="Transfer check signals">
            <div>
              <dt>Account opened</dt>
              <dd>{formatWhen(detail.transferCheck.accountCreatedAt)}</dd>
            </div>
            <div>
              <dt>First paid order</dt>
              <dd>{detail.transferCheck.firstPaidOrder ? <Badge tone="warning">Yes</Badge> : 'No'}</dd>
            </div>
            <div>
              <dt>Billing country / IP country</dt>
              <dd>
                {detail.transferCheck.billingCountry} / {detail.transferCheck.ipCountry ?? 'unknown'}
                {detail.transferCheck.ipCountry !== null && detail.transferCheck.ipCountry !== detail.transferCheck.billingCountry && (
                  <>
                    {' '}
                    <Badge tone="warning">Different</Badge>
                  </>
                )}
              </dd>
            </div>
            <div>
              <dt>Transfers in placed in 24 hours</dt>
              <dd>
                {detail.transferCheck.transfersIn24h}
                {detail.transferCheck.transfersIn24h > 3 && (
                  <>
                    {' '}
                    <Badge tone="warning">Many</Badge>
                  </>
                )}
              </dd>
            </div>
            <div>
              <dt>Account domains on abuse hold</dt>
              <dd>{detail.transferCheck.domainsOnHold > 0 ? <Badge tone="danger">{detail.transferCheck.domainsOnHold}</Badge> : '0'}</dd>
            </div>
          </dl>
          <p className="pc-small pc-muted">None of these refuses a transfer by itself. If several point the same way, ask the customer before releasing it.</p>
        </Card>
      )}
      {outsideRefunds.some((r) => r.recordedCreditNote === null && r.status !== 'failed') && (
        <Alert tone="warning">Money was refunded on this order from a payment gateway's dashboard, outside PaxofiCloud. Until it is recorded there is no credit note and the ledger is not changed. Check it with the customer and Finance, then record it below once the gateway shows it completed.</Alert>
      )}
      {mismatch && <Alert tone="danger">A payment arrived for a different amount than the invoice. The invoice stays unpaid and the money is held as unallocated until someone resolves it.</Alert>}

      <Card title="Customer" icon={<UserIcon />}>
        <dl className="pc-facts">
          <div>
            <dt>Owner</dt>
            <dd>{customer.ownerName ?? 'No owner'}</dd>
          </div>
          <div>
            <dt>Email</dt>
            <dd>{customer.ownerEmail ?? '—'}</dd>
          </div>
          <div>
            <dt>Account ID</dt>
            <dd>
              <code>{customer.accountId}</code>
            </dd>
          </div>
        </dl>
      </Card>

      <Card title="Items" icon={<CartIcon />}>
        <div className="pc-table-scroll pc-table-scroll--stack">
          <table role="table" className="pc-table">
            <caption className="pc-visually-hidden">Order items</caption>
            <thead role="rowgroup">
              <tr role="row">
                <th role="columnheader" scope="col">Domain</th>
                <th role="columnheader" scope="col">Years</th>
                <th role="columnheader" scope="col">Price</th>
                <th role="columnheader" scope="col">{order.taxName}</th>
                <th role="columnheader" scope="col">Total</th>
                <th role="columnheader" scope="col">Registrar</th>
                <th role="columnheader" scope="col">WHOIS</th>
              </tr>
            </thead>
            <tbody role="rowgroup">
              {lines.map((line) => (
                <tr role="row" key={`${line.kind}-${line.domain}`}>
                  <td role="cell" className="pc-table__primary">
                    {line.domain}
                    {line.hosting && (
                      <div className="pc-small pc-muted">
                        {line.kind === 'hosting_change' ? `Change to ${line.hosting.plan} for the rest of the period` : line.kind === 'hosting_renew' ? `Renewal of ${hostingLabel(line.hosting.plan, line.hosting.cycle)}` : `${hostingLabel(line.hosting.plan, line.hosting.cycle)} · ${HOSTING_DOMAIN[line.hosting.domainSource] ?? line.hosting.domainSource}`}
                      </div>
                    )}
                  </td>
                  <td data-label="Years" role="cell">{line.hosting ? '—' : line.years}</td>
                  <td data-label="Price" role="cell">{money(line.priceMinor)}</td>
                  <td data-label={order.taxName} role="cell">{money(line.taxMinor)}</td>
                  <td data-label="Total" role="cell">{money(line.totalMinor)}</td>
                  <td data-label="Registrar" role="cell">
                    {line.hosting ? '—' : line.registrar}
                    {/* PV-318: a failover moved the line from the registrar it was priced at. */}
                    {line.pricedRegistrar !== null && <div className="pc-small pc-muted">Moved from {line.pricedRegistrar} (registrar was down)</div>}
                  </td>
                  <td data-label="WHOIS" role="cell">
                    {line.hosting ? (
                      '—'
                    ) : line.whoisPrivacy === 'public' ? (
                      <Badge tone="warning">Public (customer agreed)</Badge>
                    ) : line.whoisStaffPrivate ? (
                      'Private (set by staff)'
                    ) : (
                      'Private'
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <dl className="pc-totals">
          <dt>Subtotal</dt>
          <dd>{money(order.subtotalMinor)}</dd>
          <dt>
            {order.taxName} {formatRate(order.taxRateBp)} ({order.taxCountry})
          </dt>
          <dd>{money(order.taxMinor)}</dd>
          <dt>Total</dt>
          <dd className="pc-table__primary">{money(order.totalMinor)}</dd>
        </dl>
      </Card>

      <Card title="Invoice" icon={<ReceiptIcon />}>
        {invoice === null ? (
          <p className="pc-muted">No invoice.</p>
        ) : (
          <dl className="pc-facts">
            <div>
              <dt>Number</dt>
              <dd>
                {invoice.number} <PdfButton path={adminInvoicePdfPath(order.id)} number={invoice.number} label={`Download invoice ${invoice.number} as PDF`} fetchImpl={fetchImpl} />
              </dd>
            </div>
            <div>
              <dt>Status</dt>
              <dd>{INVOICE_STATUS_LABELS[invoice.status] ?? invoice.status}</dd>
            </div>
            <div>
              <dt>Amount</dt>
              <dd>{money(invoice.totalMinor)}</dd>
            </div>
            <div>
              <dt>Billed to</dt>
              <dd>
                {invoice.billToName}
                {invoice.billToCompany !== null && `, ${invoice.billToCompany}`} ({invoice.billToCountry})
              </dd>
            </div>
            <div>
              <dt>Issued</dt>
              <dd>{formatWhen(invoice.issuedAt)}</dd>
            </div>
            <div>
              <dt>Due</dt>
              <dd>{formatWhen(invoice.dueAt)}</dd>
            </div>
          </dl>
        )}
      </Card>

      <Card title="Payment attempts" icon={<WalletIcon />}>
        {attempts.length === 0 ? (
          <p className="pc-muted">The customer has not tried to pay yet.</p>
        ) : (
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table role="table" className="pc-table">
              <caption className="pc-visually-hidden">Payment attempts, newest first</caption>
              <thead role="rowgroup">
                <tr role="row">
                  <th role="columnheader" scope="col">Reference</th>
                  <th role="columnheader" scope="col">Gateway</th>
                  <th role="columnheader" scope="col">State</th>
                  <th role="columnheader" scope="col">Charged</th>
                  <th role="columnheader" scope="col">Received</th>
                  <th role="columnheader" scope="col">Left to refund</th>
                  <th role="columnheader" scope="col">When</th>
                </tr>
              </thead>
              <tbody role="rowgroup">
                {attempts.map((attempt) => (
                  <AttemptRow key={attempt.reference} attempt={attempt} onRefund={onRefund} onCheck={onCheck} checking={checking === attempt.reference} />
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      <Card title="Provisioning" icon={<ServerIcon />}>
        {provisioning.length === 0 ? (
          <p className="pc-muted">{order.status === 'fraud_review' ? 'Held for fraud review: nothing is provisioned until it is released.' : 'Nothing is provisioned until the order is paid.'}</p>
        ) : (
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table role="table" className="pc-table">
              <caption className="pc-visually-hidden">Provisioning jobs for this order, by line</caption>
              <thead role="rowgroup">
                <tr role="row">
                  <th role="columnheader" scope="col">Domain</th>
                  <th role="columnheader" scope="col">State</th>
                  <th role="columnheader" scope="col">Attempts</th>
                  <th role="columnheader" scope="col">Last result</th>
                  <th role="columnheader" scope="col">Timeline</th>
                  {onJobAction !== undefined && <th role="columnheader" scope="col">Actions</th>}
                </tr>
              </thead>
              <tbody role="rowgroup">
                {provisioning.map((job) => (
                  <tr role="row" key={job.id}>
                    <td role="cell">{job.domain}</td>
                    <td data-label="State" role="cell">
                      <Badge tone={JOB_TONES[job.state]}>{JOB_LABELS[job.state]}</Badge>
                      {job.uncertain && job.state !== 'succeeded' && (
                        <span className="pc-muted"> May have reached the registrar; checked before trying again.</span>
                      )}
                    </td>
                    <td data-label="Attempts" role="cell">
                      {job.attempts}
                      {job.state === 'retry_wait' && job.nextAttemptAt !== null && <span className="pc-muted"> · next {formatWhen(job.nextAttemptAt)}</span>}
                    </td>
                    <td data-label="Last result" role="cell">
                      {job.providerRef !== null ? (
                        <code>{job.providerRef}</code>
                      ) : job.lastCode !== null ? (
                        <>
                          {JOB_CODE_TEXT[job.lastCode] !== undefined && <span>{JOB_CODE_TEXT[job.lastCode]} </span>}
                          <code>{job.lastCode}</code>
                        </>
                      ) : (
                        <span className="pc-muted">—</span>
                      )}
                      {job.lossApproved && job.state !== 'succeeded' && <span className="pc-muted"> Price approved by staff.</span>}
                    </td>
                    <td data-label="Timeline" role="cell">
                      <details>
                        <summary>{job.events.length} events</summary>
                        <ol className="pc-muted">
                          {job.events.map((e, i) => (
                            <li key={i}>
                              {formatWhen(e.at)} · {e.event.replace('_', ' ')}
                              {e.attempt > 0 && ` (attempt ${e.attempt})`}
                              {e.code !== null && <> · <code>{e.code}</code></>}
                            </li>
                          ))}
                        </ol>
                      </details>
                    </td>
                    {onJobAction !== undefined && (
                      <td data-label="Actions" role="cell">
                        {job.actions.length === 0 ? (
                          <span className="pc-muted">—</span>
                        ) : (
                          <div className="pc-row">
                            {job.actions.map((action) => (
                              <Button key={action} variant={action === 'give_up' ? 'danger' : 'secondary'} onClick={() => onJobAction(job, action)}>
                                {JOB_ACTION_LABELS[action]}
                              </Button>
                            ))}
                            {/* PV-108 (2): offered where the server would allow it; the server checks again. */}
                            {onMakePrivate !== undefined &&
                              job.state === 'needs_staff' &&
                              !job.uncertain &&
                              lines.some((l) => l.domain === job.domain && l.whoisPrivacy === 'public') && (
                                <Button variant="secondary" onClick={() => onMakePrivate(job)}>
                                  Make WHOIS private
                                </Button>
                              )}
                          </div>
                        )}
                      </td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {compensation !== null && (
          <p className={compensation.outcome === 'needs_staff' ? undefined : 'pc-muted'} role={compensation.outcome === 'needs_staff' ? 'status' : undefined}>
            {compensation.outcome === 'requested' && compensation.amountMinor !== null && compensation.currency !== null ? (
              <>
                Lines that could not be delivered were refunded automatically: {formatMoney({ minor: compensation.amountMinor, currency: compensation.currency })} to the card or bank account that paid
                ({formatWhen(compensation.createdAt)}). See Refunds below.
              </>
            ) : compensation.outcome === 'nothing_left' ? (
              <>Nothing was refunded automatically: the payment had already been refunded in full.</>
            ) : (
              <>
                <strong>Needs staff:</strong> {(compensation.code !== null ? COMPENSATION_CODE_TEXT[compensation.code] : undefined) ?? 'The failed lines were not refunded automatically.'}{' '}
                {compensation.code !== null && <code>{compensation.code}</code>}
              </>
            )}
          </p>
        )}
      </Card>

      {detail.domains.length > 0 && (
        <Card title="Registered domains" icon={<GlobeIcon />}>
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table role="table" className="pc-table">
              <caption className="pc-visually-hidden">Domains registered from this order, with their WHOIS privacy and name servers</caption>
              <thead role="rowgroup">
                <tr role="row">
                  <th role="columnheader" scope="col">Domain</th>
                  <th role="columnheader" scope="col">Registrar</th>
                  <th role="columnheader" scope="col">WHOIS privacy</th>
                  <th role="columnheader" scope="col">Last change</th>
                  <th role="columnheader" scope="col">Name servers</th>
                  {(onMakeDomainPrivate !== undefined || onAbuseHold !== undefined) && <th role="columnheader" scope="col">Actions</th>}
                </tr>
              </thead>
              <tbody role="rowgroup">
                {detail.domains.map((d) => (
                  <tr role="row" key={d.id}>
                    <td role="cell">
                      {d.name}
                      {d.simulated && (
                        <>
                          {' '}
                          <Badge tone="warning">Simulated</Badge>
                        </>
                      )}
                      {/* PV-339: staff see the hold, who placed it and why. */}
                      {d.abuseHold !== null && (
                        <div className="pc-small">
                          <Badge tone="danger">Abuse hold: {ABUSE_HOLD_CATEGORIES.find((c) => c.value === d.abuseHold?.category)?.label}</Badge> since {formatWhen(d.abuseHold.placedAt)}
                          {d.abuseHold.placedBy === staffId ? ' (by you)' : ''}
                          <div>{d.abuseHold.reason}</div>
                          <div className={d.abuseHold.registrarHoldAt === null ? '' : 'pc-muted'}>
                            {d.abuseHold.registrarHoldAt === null ? 'Not yet recorded at the registrar.' : `Held at the registrar since ${formatWhen(d.abuseHold.registrarHoldAt)}.`}
                          </div>
                        </div>
                      )}
                    </td>
                    <td data-label="Registrar" role="cell">
                      {d.registrar}
                      {/* PV-306: the daily sync found it gone at the registrar; renewal and transfer codes are refused until staff act. */}
                      {d.goneAtRegistrar && (
                        <div className="pc-small">
                          <Badge tone="danger">Not at registrar</Badge> Check where the domain is held.
                        </div>
                      )}
                      {/* PV-305: the registrar's recent date, shown when it is not the day we hold. */}
                      {d.registryExpiresAt !== null && d.registryExpiresAt.slice(0, 10) !== d.ourExpiresAt.slice(0, 10) && (
                        <div className="pc-small">
                          <Badge tone="warning">Registrar expiry {d.registryExpiresAt.slice(0, 10)}</Badge> ours {d.ourExpiresAt.slice(0, 10)}
                        </div>
                      )}
                      {/* PV-232: staff see when a customer asked for a restore; they quote and act at the registrar. */}
                      {d.restore.requestedAt !== null && (
                        <div className="pc-small">
                          <Badge tone="warning">Restore requested</Badge> {formatWhen(d.restore.requestedAt)}
                        </div>
                      )}
                    </td>
                    <td data-label="WHOIS privacy" role="cell">
                      <Badge tone={d.privacy === 'private' ? 'success' : 'warning'}>{d.privacy === 'private' ? 'Private' : 'Public'}</Badge>
                      {d.unchangeableReason !== null && <span className="pc-muted"> {UNCHANGEABLE_TEXT[d.unchangeableReason]}</span>}
                    </td>
                    <td data-label="Last change" role="cell">
                      {d.change === null ? (
                        <span className="pc-muted">—</span>
                      ) : (
                        <>
                          To {d.change.privacy} · {changeOpen(d) ? 'waiting' : changeFailed(d) ? 'needs staff' : d.change.state} ({formatWhen(d.change.requestedAt)})
                          {d.lastCode !== null && (
                            <>
                              {' '}
                              <code>{d.lastCode}</code>
                            </>
                          )}
                        </>
                      )}
                    </td>
                    <td data-label="Name servers" role="cell">
                      {/* PV-176: staff see the name servers and any change; there is no staff action to change them. */}
                      {d.nameServers.current ? d.nameServers.current.join(', ') : <span className="pc-muted">Set at registration</span>}
                      {d.nameServers.change !== null && (
                        <div className="pc-small">
                          To {d.nameServers.change.nameservers.join(', ')} ·{' '}
                          {nameServerChangeOpen(d.nameServers) ? 'waiting' : d.nameServers.change.state === 'needs_staff' ? 'needs staff' : d.nameServers.change.state} ({formatWhen(d.nameServers.change.requestedAt)})
                          {d.nameServers.change.code !== null && (
                            <>
                              {' '}
                              <code>{d.nameServers.change.code}</code>
                            </>
                          )}
                        </div>
                      )}
                      {onOpenDns !== undefined && (
                        <div className="pc-small">
                          <button type="button" className="pc-link-button" aria-label={`DNS records of ${d.name}`} onClick={() => onOpenDns(d.name)}>
                            DNS records
                          </button>
                        </div>
                      )}
                      {/* PV-325, PV-327: the owner contact change's state and code only; never the contact. */}
                      {d.contactChange !== null && (
                        <div className="pc-small">
                          Owner contact change ·{' '}
                          {contactChangeOpen(d.contactChange) ? 'waiting' : d.contactChange.state === 'needs_staff' ? 'needs staff' : d.contactChange.state} (
                          {formatWhen(d.contactChange.requestedAt)})
                          {d.contactChange.code !== null && /^[a-z][a-z_]{0,31}$/.test(d.contactChange.code) && (
                            <>
                              {' '}
                              <code>{d.contactChange.code}</code>
                            </>
                          )}
                        </div>
                      )}
                    </td>
                    {(onMakeDomainPrivate !== undefined || onAbuseHold !== undefined) && (
                      <td data-label="Actions" role="cell">
                        {/* PV-123: only to private; offered where the server would allow it, and the server checks again. */}
                        {onMakeDomainPrivate !== undefined && d.changeable && d.privacy === 'public' && !changeOpen(d) && d.abuseHold === null && (
                          <Button variant="secondary" onClick={() => onMakeDomainPrivate(d)}>
                            Make WHOIS private
                          </Button>
                        )}
                        {/* PV-336 to PV-338: place, record at the registrar, or lift (never by the member who placed it). */}
                        {onAbuseHold !== undefined && d.abuseHold === null && (
                          <Button variant="secondary" onClick={() => onAbuseHold(d, 'place')}>
                            Put on abuse hold
                          </Button>
                        )}
                        {onAbuseHold !== undefined && d.abuseHold !== null && d.abuseHold.registrarHoldAt === null && (
                          <Button variant="secondary" onClick={() => onAbuseHold(d, 'registrar')}>
                            Record registrar hold
                          </Button>
                        )}
                        {onAbuseHold !== undefined && d.abuseHold !== null && d.abuseHold.placedBy !== staffId && (
                          <Button variant="secondary" onClick={() => onAbuseHold(d, 'release')}>
                            Lift hold
                          </Button>
                        )}
                        {onAbuseHold !== undefined && d.abuseHold !== null && d.abuseHold.placedBy === staffId && (
                          <p className="pc-small pc-muted">Another member must lift a hold you placed.</p>
                        )}
                      </td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      <Card title="Refunds" icon={<ReceiptIcon />}>
        {refunds.length === 0 ? (
          <p className="pc-muted">No refunds on this order.</p>
        ) : (
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table role="table" className="pc-table">
              <caption className="pc-visually-hidden">Refunds on this order, newest first</caption>
              <thead role="rowgroup">
                <tr role="row">
                  <th role="columnheader" scope="col">Payment</th>
                  <th role="columnheader" scope="col">Amount</th>
                  <th role="columnheader" scope="col">State</th>
                  <th role="columnheader" scope="col">Credit note</th>
                  <th role="columnheader" scope="col">When</th>
                </tr>
              </thead>
              <tbody role="rowgroup">
                {refunds.map((refund) => (
                  <OrderRefundRow key={refund.id} refund={refund} fetchImpl={fetchImpl} />
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      {outsideRefunds.length > 0 && (
        <Card title="Refunded outside PaxofiCloud" icon={<ReceiptIcon />}>
          <p className="pc-muted">Found at the gateway after a refund was made in its dashboard. These count against what is left to refund. Recording a completed one issues its credit note and updates the ledger; nothing is paid out again.</p>
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table role="table" className="pc-table">
              <caption className="pc-visually-hidden">Refunds made outside PaxofiCloud</caption>
              <thead role="rowgroup">
                <tr role="row">
                  <th role="columnheader" scope="col">Payment</th>
                  <th role="columnheader" scope="col">Gateway</th>
                  <th role="columnheader" scope="col">Gateway refund</th>
                  <th role="columnheader" scope="col">Amount</th>
                  <th role="columnheader" scope="col">Status</th>
                  <th role="columnheader" scope="col">First seen</th>
                  <th role="columnheader" scope="col">In the books</th>
                </tr>
              </thead>
              <tbody role="rowgroup">
                {outsideRefunds.map((r) => (
                  <tr role="row" key={`${r.gateway}-${r.gatewayRefundId}`}>
                    <td role="cell">
                      <code>{r.paymentReference}</code>
                    </td>
                    <td data-label="Gateway" role="cell">{r.gateway}</td>
                    <td data-label="Gateway refund" role="cell">
                      <code>{r.gatewayRefundId}</code>
                    </td>
                    <td data-label="Amount" role="cell">{formatMoney({ minor: r.amountMinor, currency: r.currency })}</td>
                    <td data-label="Status" role="cell">
                      <Badge tone={r.status === 'completed' ? 'success' : r.status === 'failed' ? 'danger' : 'warning'}>{r.status === 'completed' ? 'Completed' : r.status === 'failed' ? 'Failed' : 'Processing'}</Badge>
                    </td>
                    <td data-label="First seen" role="cell">{formatWhen(r.firstSeenAt)}</td>
                    <td data-label="In the books" role="cell">
                      {r.recordedCreditNote !== null ? (
                        <>Recorded as {r.recordedCreditNote}</>
                      ) : r.awaitingApproval ? (
                        <span className="pc-muted">Waiting for a second approver</span>
                      ) : r.status !== 'completed' ? (
                        <span className="pc-muted">{r.status === 'failed' ? 'Nothing to record' : 'Wait until completed'}</span>
                      ) : onRecord !== undefined ? (
                        <Button size="sm" onClick={() => onRecord(r)} aria-label={`Record refund ${r.gatewayRefundId}`}>
                          Record this refund
                        </Button>
                      ) : (
                        <span className="pc-muted">Not recorded</span>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}
    </>
  );
}

function OrderRefundRow({ refund, fetchImpl }: { refund: AdminOrderRefund; fetchImpl?: typeof fetch | undefined }) {
  return (
    <tr role="row">
      <td role="cell">{refund.paymentReference === null ? 'Paid from account credit' : <code>{refund.paymentReference}</code>}</td>
      <td role="cell" data-label="Amount">
        {formatMoney({ minor: refund.amountMinor, currency: refund.currency })}
        <br />
        <span className="pc-muted">{REFUND_DESTINATION_LABELS[refund.destination] ?? refund.destination}</span>
        {refund.automatic && (
          <>
            <br />
            <span className="pc-small">Automatic: lines not delivered</span>
          </>
        )}
      </td>
      <td role="cell" data-label="State">
        <RefundState state={refund.state} />
        {refund.failureReason !== null && (
          <>
            <br />
            <span className="pc-small">{REFUND_FAILURE_LABELS[refund.failureReason] ?? refund.failureReason}</span>
          </>
        )}
      </td>
      <td role="cell" data-label="Credit note">
        {refund.creditNoteId !== null && refund.creditNoteNumber !== null ? (
          <>
            {refund.creditNoteNumber} <PdfButton path={adminCreditNotePdfPath(refund.creditNoteId)} number={refund.creditNoteNumber} label={`Download credit note ${refund.creditNoteNumber} as PDF`} fetchImpl={fetchImpl} />
          </>
        ) : (
          (refund.creditNoteNumber ?? '—')
        )}
      </td>
      <td role="cell" data-label="When">
        {formatWhen(refund.requestedAt)}
        {refund.completedAt !== null && (
          <>
            <br />
            <span className="pc-muted">paid {formatWhen(refund.completedAt)}</span>
          </>
        )}
      </td>
    </tr>
  );
}

const CHECKABLE_STATES = ['succeeded', 'partially_refunded', 'refunded'];

/** Payments ER-8: the last outside-refund check, in words. */
function refundCheckText(check: RefundCheckStatus): string {
  if (check.queued) return check.requestedAt !== null ? `Gateway check queued (asked ${formatWhen(check.requestedAt)}).` : 'Gateway check queued.';
  if (check.lastCheckedAt === null || check.lastResult === null) return 'Gateway check not run yet.';
  const when = `Checked ${formatWhen(check.lastCheckedAt)}`;
  switch (check.lastResult) {
    case 'none':
      return `${when}: no refunds made outside PaxofiCloud.`;
    case 'found':
      return `${when}: refunds made outside PaxofiCloud were found (listed below).`;
    case 'unverifiable':
      return `${when}: this gateway cannot be checked, so Billing was told to look in its dashboard.`;
    case 'no_transaction':
      return `${when}: there is no gateway transaction to check.`;
    case 'failed':
      return `${when}: the gateway did not answer${check.lastError !== null ? ` (${check.lastError})` : ''}. It is tried again later.`;
  }
}

function AttemptRow({
  attempt,
  onRefund,
  onCheck,
  checking = false,
}: {
  attempt: AdminPaymentAttempt;
  onRefund?: ((start: RefundStart) => void) | undefined;
  onCheck?: ((reference: string) => void) | undefined;
  checking?: boolean;
}) {
  const money = (minor: number, currency = attempt.currency) => formatMoney({ minor, currency });
  const checkable = attempt.gatewayTransactionId !== null && CHECKABLE_STATES.includes(attempt.state);
  const refundable = attempt.refundableMinor;
  const refundCurrency = attempt.paidCurrency ?? attempt.currency;
  return (
    <tr role="row">
      <td role="cell">
        <code>{attempt.reference}</code>
        {attempt.gatewayTransactionId !== null && (
          <>
            <br />
            <span className="pc-muted">Gateway transaction {attempt.gatewayTransactionId}</span>
          </>
        )}
      </td>
      <td role="cell" data-label="Gateway">{GATEWAY_LABELS[attempt.gateway] ?? attempt.gateway}</td>
      <td role="cell" data-label="State">
        <AttemptState state={attempt.state} />
        {attempt.failureReason !== null && (
          <>
            <br />
            <code className="pc-muted">{attempt.failureReason}</code>
          </>
        )}
      </td>
      <td role="cell" data-label="Charged">
        {money(attempt.amountMinor)}
        {attempt.surchargeMinor > 0 && (
          <>
            <br />
            <span className="pc-muted">includes {money(attempt.surchargeMinor)} processing fee</span>
          </>
        )}
      </td>
      <td role="cell" data-label="Received">
        {attempt.paidMinor !== null ? money(attempt.paidMinor, attempt.paidCurrency ?? attempt.currency) : '—'}
        {attempt.gatewayFeeMinor !== null && (
          <>
            <br />
            <span className="pc-muted">gateway fee {money(attempt.gatewayFeeMinor, attempt.paidCurrency ?? attempt.currency)}</span>
          </>
        )}
      </td>
      <td role="cell" data-label="Left to refund">
        {refundable !== null ? money(refundable, refundCurrency) : '—'}
        {onRefund !== undefined && refundable !== null && refundable > 0 && (
          <>
            <br />
            <Button
              variant="secondary"
              size="sm"
              onClick={() => onRefund({ reference: attempt.reference, refundableMinor: refundable, currency: refundCurrency })}
              aria-label={`Refund payment ${attempt.reference}`}
            >
              Refund this payment
            </Button>
          </>
        )}
        {attempt.refundCheck !== null && (
          <>
            <br />
            <span className="pc-small pc-muted">{refundCheckText(attempt.refundCheck)}</span>
          </>
        )}
        {onCheck !== undefined && checkable && (
          <>
            <br />
            <Button variant="ghost" size="sm" loading={checking} onClick={() => onCheck(attempt.reference)} aria-label={`Check the gateway for refunds on ${attempt.reference}`}>
              Check the gateway for refunds
            </Button>
          </>
        )}
      </td>
      <td role="cell" data-label="When">
        {formatWhen(attempt.createdAt)}
        {attempt.paidAt !== null && (
          <>
            <br />
            <span className="pc-muted">paid {formatWhen(attempt.paidAt)}</span>
          </>
        )}
      </td>
    </tr>
  );
}

/** Payments SC-1, SC-2: a fixed reason and the member's own fresh code. */
function CancelOrderForm({
  detail,
  session,
  fetchImpl,
  onCancel,
  onDone,
}: {
  detail: AdminOrderDetail;
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onDone: (message: string) => void;
}) {
  const [reason, setReason] = useState<string>(ORDER_CANCEL_REASONS[0].code);
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const reasonId = useId();

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await cancelOrderAsStaff(session.csrfToken, { order_id: detail.order.id, reason, code }, fetchImpl);
    setSaving(false);
    setCode('');
    if (result.kind === 'ok') {
      onDone(`Order ${detail.order.number} is cancelled and its invoice too. The customer was emailed.`);
      return;
    }
    setError(
      result.kind === 'throttled'
        ? `Too many tries. Try again in ${describeWait(result.retryAfterSeconds)}.`
        : result.kind === 'rejected' && result.code === 'step_up_failed'
          ? STEP_UP_CODE_WRONG
          : result.kind === 'rejected' && result.code === 'payment_in_progress'
            ? 'A payment for this order is still in progress. Wait for it to finish; if it fails, cancel then.'
            : result.kind === 'rejected' && result.code === 'order_not_cancellable'
              ? 'This order is no longer unpaid, so it cannot be cancelled. Reload the order; a paid order is undone with a refund.'
              : result.kind === 'rejected' && result.code === 'permission_denied'
                ? 'Your roles do not include billing changes.'
                : 'The order could not be cancelled. Try again shortly.',
    );
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label="Cancel the order">
      <fieldset className="pc-form-section">
        <legend>Order {detail.order.number}</legend>
        <p className="pc-muted">
          The invoice {detail.invoice?.number ?? ''} is cancelled too and nothing stays owed. The customer is emailed that our team cancelled it; the reason is not sent to them. If a
          payment still arrives later, it becomes the customer&apos;s account credit.
        </p>
        <div className="pc-field">
          <label className="pc-field__label" htmlFor={reasonId}>
            Reason
          </label>
          <select id={reasonId} className="pc-input" value={reason} onChange={(e) => setReason(e.target.value)}>
            {ORDER_CANCEL_REASONS.map((r) => (
              <option key={r.code} value={r.code}>
                {r.label}
              </option>
            ))}
          </select>
          <span className="pc-field__hint">Kept in the audit log for staff. Never sent to the customer.</span>
        </div>
      </fieldset>
      <fieldset className="pc-form-section">
        <legend>Confirm</legend>
        <StepUpCodeField value={code} onChange={setCode} />
      </fieldset>
      {error && <Alert tone="danger">{error}</Alert>}
      <div className="pc-modal__actions">
        <Button variant="secondary" onClick={onCancel}>
          Keep the order
        </Button>
        <Button type="submit" variant="danger" loading={saving}>
          Cancel order
        </Button>
      </div>
    </form>
  );
}

/** Provisioning PV-60, PV-65: why it was held, a fixed reason and the member's own fresh code. */
function ReleaseOrderForm({
  detail,
  session,
  fetchImpl,
  onCancel,
  onDone,
}: {
  detail: AdminOrderDetail;
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onDone: (message: string) => void;
}) {
  const [reason, setReason] = useState<string>(FRAUD_RELEASE_REASONS[0].code);
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const reasonId = useId();
  const { order } = detail;
  const transfer = isTransferIn(detail.lines);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await releaseHeldOrder(session.csrfToken, { order_id: order.id, reason, code }, fetchImpl);
    setSaving(false);
    setCode('');
    if (result.kind === 'ok') {
      onDone(`Order ${order.number} is released. The provider worker picks up its jobs within a minute; reload to see them.`);
      return;
    }
    setError(
      result.kind === 'throttled'
        ? `Too many tries. Try again in ${describeWait(result.retryAfterSeconds)}.`
        : result.kind === 'rejected' && result.code === 'step_up_failed'
          ? STEP_UP_CODE_WRONG
          : result.kind === 'rejected' && result.code === 'refund_open'
            ? 'A refund for this order is waiting or on its way. Cancel that refund first if the order should be delivered.'
            : result.kind === 'rejected' && (result.code === 'not_held' || result.code === 'not_paid')
              ? 'This order is no longer held with a paid invoice. Reload the order to see what happened.'
              : result.kind === 'rejected' && result.code === 'permission_denied'
                ? 'Your roles do not include provisioning jobs.'
                : 'The order could not be released. Try again shortly.',
    );
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label="Release the order for delivery">
      <fieldset className="pc-form-section">
        <legend>Order {order.number}</legend>
        {transfer ? (
          <>
            <p>Held because every domain transfer in is checked by a person before it starts. Check that the account and the payment look right before you release it.</p>
            <p className="pc-muted">Releasing sends the transfer to the registry at once and cannot be undone. The customer sees the transfer as being checked until then.</p>
          </>
        ) : (
          <>
            <p>
              Held because the billing country ({order.billingCountry}) has a lower tax rate than where the customer was when ordering ({order.visitorCountry ?? 'unknown'}).
            </p>
            <p className="pc-muted">Releasing starts the registrations at once and cannot be undone. The customer is not emailed about the review.</p>
          </>
        )}
        <div className="pc-field">
          <label className="pc-field__label" htmlFor={reasonId}>
            Reason
          </label>
          <select id={reasonId} className="pc-input" value={reason} onChange={(e) => setReason(e.target.value)}>
            {FRAUD_RELEASE_REASONS.map((r) => (
              <option key={r.code} value={r.code}>
                {r.label}
              </option>
            ))}
          </select>
          <span className="pc-field__hint">Kept in the audit log for staff.</span>
        </div>
      </fieldset>
      <fieldset className="pc-form-section">
        <legend>Confirm</legend>
        <StepUpCodeField value={code} onChange={setCode} />
      </fieldset>
      {error && <Alert tone="danger">{error}</Alert>}
      <div className="pc-modal__actions">
        <Button variant="secondary" onClick={onCancel}>
          Keep it held
        </Button>
        <Button type="submit" loading={saving}>
          Release for delivery
        </Button>
      </div>
    </form>
  );
}

const JOB_ACTION_EXPLAINED: Record<StaffJobAction, string> = {
  retry: 'Queues the job again with a fresh set of attempts. Use it once the cause is fixed. If the last attempt may have reached the registrar, the worker looks the domain up and never registers it again. Hosting is always looked up on the server first.',
  approve_price: "Lets this one job register even though the registrar's cost is above the price paid, or unknown. Every other check still runs.",
  register_again: 'Clears the "may have reached the registrar" mark and queues the job, so the worker registers the domain again. For hosting it is the same as Retry.',
  give_up: 'Marks the job failed and finishes the order if nothing else is open. It does not refund: refund the customer from the payment below.',
};

/** Provisioning PV-25 to PV-30: one action on a job that needs staff, with the confirmation where it is required and the member's own fresh code. */
function JobActionForm({
  job,
  action,
  session,
  fetchImpl,
  onCancel,
  onDone,
}: {
  job: AdminProvisioningJob;
  action: StaffJobAction;
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onDone: (message: string) => void;
}) {
  // PV-29, PV-30: on an uncertain job these two need a stated check of the registrar account.
  const needsConfirm = job.uncertain && (action === 'register_again' || action === 'give_up');
  const [confirmed, setConfirmed] = useState(false);
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (needsConfirm && !confirmed) {
      setError('Confirm that you checked the registrar account first.');
      return;
    }
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await actOnProvisioningJob(session.csrfToken, { job_id: job.id, action, confirm_not_registered: needsConfirm && confirmed, code }, fetchImpl);
    setSaving(false);
    setCode('');
    if (result.kind === 'ok') {
      onDone(
        action === 'give_up'
          ? `The job for ${job.domain} is given up. Refund the customer from the payment on this order if they paid for it.`
          : `The job for ${job.domain} is queued. The provider worker picks it up within a minute; reload to see the result.`,
      );
      return;
    }
    setError(
      result.kind === 'throttled'
        ? `Too many tries. Try again in ${describeWait(result.retryAfterSeconds)}.`
        : result.kind === 'rejected' && result.code === 'step_up_failed'
          ? STEP_UP_CODE_WRONG
          : result.kind === 'rejected' && result.code === 'job_not_waiting'
            ? 'This job is no longer waiting for staff. Reload the order to see what happened.'
            : result.kind === 'rejected' && result.code === 'confirm_required'
              ? 'Confirm that you checked the registrar account first.'
              : result.kind === 'rejected' && result.code === 'action_not_allowed'
                ? 'This action does not fit the job any more. Reload the order.'
                : result.kind === 'rejected' && result.code === 'permission_denied'
                  ? 'Your roles do not include provisioning jobs.'
                  : 'The job could not be changed. Try again shortly.',
    );
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label={`${JOB_ACTION_LABELS[action]} for ${job.domain}`}>
      <fieldset className="pc-form-section">
        <legend>{job.domain}</legend>
        <p className="pc-muted">{JOB_ACTION_EXPLAINED[action]}</p>
        {job.lastCode !== null && (
          <p>
            Waiting because: {JOB_CODE_TEXT[job.lastCode] ?? 'see the code'} <code>{job.lastCode}</code>
          </p>
        )}
        {needsConfirm && (
          <Checkbox
            label="I looked in the registrar account and this domain is not there."
            checked={confirmed}
            onChange={() => setConfirmed((v) => !v)}
          />
        )}
      </fieldset>
      <fieldset className="pc-form-section">
        <legend>Confirm</legend>
        <StepUpCodeField value={code} onChange={setCode} />
      </fieldset>
      {error && <Alert tone="danger">{error}</Alert>}
      <div className="pc-modal__actions">
        <Button variant="secondary" onClick={onCancel}>
          Keep it waiting
        </Button>
        <Button type="submit" variant={action === 'give_up' ? 'danger' : 'primary'} loading={saving}>
          {JOB_ACTION_LABELS[action]}
        </Button>
      </div>
    </form>
  );
}

type AbuseHoldAction = 'place' | 'registrar' | 'release';

const ABUSE_ACTION_TITLES: Record<AbuseHoldAction, string> = {
  place: 'Put on abuse hold',
  registrar: 'Record registrar hold',
  release: 'Lift abuse hold',
};

const ABUSE_ACTION_HINTS: Record<AbuseHoldAction, string> = {
  place: 'The customer can no longer unlock it, get a transfer code, or change name servers or privacy. Renewal stays allowed. The owner is emailed the category, never your reason. Follow the abuse runbook.',
  registrar: "Only after you have put the domain on hold (clientHold) in the registrar's own dashboard. This records it here.",
  release: 'The customer can manage the domain again and the owner is emailed. Remove any hold at the registrar first.',
};

const ABUSE_HOLD_ERRORS: Record<string, string> = {
  permission_denied: 'Your roles do not include abuse handling.',
  already_on_hold: 'This domain is already on hold. Reload the order.',
  not_on_hold: 'This domain is no longer on hold. Reload the order.',
  second_person_required: 'You placed this hold, so another member must lift it.',
  registrar_hold_recorded: 'The registrar hold is already recorded.',
  domain_not_found: 'This domain was not found, or it has moved to another registrar. Reload the order.',
};

const ABUSE_DONE: Record<AbuseHoldAction, string> = {
  place: 'is on abuse hold. The owner has been emailed.',
  registrar: 'now shows as held at the registrar.',
  release: 'is no longer on hold. The owner has been emailed.',
};

/** PV-336 to PV-338: one form for the three hold actions; the reason is seen by staff only. */
function AbuseHoldForm({
  domain,
  action,
  submit: send,
  onCancel,
  onDone,
}: {
  domain: string;
  action: AbuseHoldAction;
  submit: (category: AbuseCategory, reason: string, code: string) => Promise<ApiResult>;
  onCancel: () => void;
  onDone: (message: string) => void;
}) {
  const reasonId = useId();
  const categoryId = useId();
  const [category, setCategory] = useState<AbuseCategory | ''>('');
  const [reason, setReason] = useState('');
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (action === 'place' && category === '') {
      setError('Choose what the report is about.');
      return;
    }
    if (action !== 'registrar' && reason.trim() === '') {
      setError(action === 'place' ? 'Give a reason, for example who reported it and the ticket number.' : 'Give a reason, for example how it was resolved.');
      return;
    }
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await send(category === '' ? 'other' : category, reason.trim(), code);
    setSaving(false);
    setCode('');
    if (result.kind === 'ok') {
      onDone(`${domain} ${ABUSE_DONE[action]}`);
      return;
    }
    setError(
      result.kind === 'throttled'
        ? `Too many tries. Try again in ${describeWait(result.retryAfterSeconds)}.`
        : result.kind === 'rejected' && result.code === 'step_up_failed'
          ? STEP_UP_CODE_WRONG
          : ((result.kind === 'rejected' ? ABUSE_HOLD_ERRORS[result.code] : undefined) ?? 'The hold could not be changed. Try again shortly.'),
    );
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label={`${ABUSE_ACTION_TITLES[action]} for ${domain}`}>
      {action !== 'registrar' && (
        <fieldset className="pc-form-section">
          <legend>{domain}</legend>
          {action === 'place' && (
            <div className="pc-field">
              <label className="pc-field__label" htmlFor={categoryId}>
                Category
              </label>
              <select id={categoryId} className="pc-input" value={category} onChange={(e) => setCategory(ABUSE_HOLD_CATEGORIES.find((c) => c.value === e.target.value)?.value ?? '')}>
                <option value="">Choose…</option>
                {ABUSE_HOLD_CATEGORIES.map((c) => (
                  <option key={c.value} value={c.value}>
                    {c.label}
                  </option>
                ))}
              </select>
              <span className="pc-field__hint">The customer sees this category, never your reason.</span>
            </div>
          )}
          <div className="pc-field">
            <label className="pc-field__label" htmlFor={reasonId}>
              Reason
            </label>
            <input id={reasonId} className="pc-input" maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
            <span className="pc-field__hint">Seen by staff only. Never paste the reporter&apos;s personal details.</span>
          </div>
        </fieldset>
      )}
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
          {ABUSE_ACTION_TITLES[action]}
        </Button>
      </div>
    </form>
  );
}

const MAKE_PRIVATE_ERRORS: Record<string, string> = {
  domain_suspended: 'This domain is on abuse hold, so its privacy cannot be changed.',
  job_not_waiting: 'This job is no longer waiting for staff. Reload the order to see what happened.',
  action_not_allowed: 'The last attempt may have reached the registrar, so the domain may already be registered with public details. Check the registrar account.',
  already_private: 'This domain is already set to private.',
  privacy_not_offered: 'This registrar has no free WHOIS privacy we can turn on.',
  permission_denied: 'Your roles do not include provisioning jobs.',
  privacy_change_pending: 'A privacy change for this domain is already waiting.',
  privacy_unchanged: 'This domain is already private.',
  privacy_change_unavailable: 'Privacy cannot be changed for this domain at its registrar.',
  domain_not_found: 'This domain was not found. Reload the order.',
};

/**
 * Switch a domain to WHOIS privacy with a reason and the member's own fresh code: a waiting job's line before
 * registration (provisioning PV-108 (2)) or a registered domain (PV-123). There is no switch to public.
 */
function MakePrivateForm({
  domain,
  submit: send,
  doneMessage,
  onCancel,
  onDone,
}: {
  domain: string;
  submit: (reason: string, code: string) => Promise<ApiResult>;
  doneMessage: string;
  onCancel: () => void;
  onDone: (message: string) => void;
}) {
  const reasonId = useId();
  const [reason, setReason] = useState('');
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (reason.trim() === '') {
      setError('Give a reason, for example how the customer asked.');
      return;
    }
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await send(reason.trim(), code);
    setSaving(false);
    setCode('');
    if (result.kind === 'ok') {
      onDone(doneMessage);
      return;
    }
    setError(
      result.kind === 'throttled'
        ? `Too many tries. Try again in ${describeWait(result.retryAfterSeconds)}.`
        : result.kind === 'rejected' && result.code === 'step_up_failed'
          ? STEP_UP_CODE_WRONG
          : ((result.kind === 'rejected' ? MAKE_PRIVATE_ERRORS[result.code] : undefined) ?? 'The domain could not be changed. Try again shortly.'),
    );
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label={`Make WHOIS private for ${domain}`}>
      <fieldset className="pc-form-section">
        <legend>{domain}</legend>
        <div className="pc-field">
          <label className="pc-field__label" htmlFor={reasonId}>
            Reason
          </label>
          <input id={reasonId} className="pc-input" maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
          <span className="pc-field__hint">Seen by staff only. For example, &quot;Customer asked by email on 12 December&quot;.</span>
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
          Make WHOIS private
        </Button>
      </div>
    </form>
  );
}
