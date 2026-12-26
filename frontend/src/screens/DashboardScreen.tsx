import { useEffect, useState, type ReactNode } from 'react';
import { Alert, Badge, Button, Card, CreditCard, GatewayLogos, OrderItems } from '../components';
import { CheckIcon, ClockIcon, GlobeIcon, ReceiptIcon } from '../components/icons';
import { fetchOrders, orderItem, ORDER_STATUS_LABELS, type Order } from '../lib/checkout';
import { fetchBilling } from '../lib/billing';
import { formatMoney, type Money } from '../lib/money';

export interface DashboardScreenProps {
  /** Opens domain search; left out when the role cannot place orders (§6.33). */
  onFindDomain?: (() => void) | undefined;
  /** Opens Billing, where unpaid invoices are paid; left out when the role cannot see billing. */
  onBilling?: (() => void) | undefined;
  /** The signed-in customer's name. */
  fullName: string;
  /** Real two-step verification state; the banner shows only when it is off. */
  mfaEnabled?: boolean;
  onSetUpMfa?: () => void;
  /** Whether the role may pay invoices (§6.33); the server refuses otherwise. */
  canPay?: boolean;
  fetchImpl?: typeof fetch | undefined;
}

const PAID = new Set(['paid', 'fraud_review', 'fulfilling', 'fulfilled', 'partially_fulfilled']);

const formatDate = (iso: string): string => {
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? '' : d.toLocaleDateString('en-NG', { dateStyle: 'medium', timeZone: 'Africa/Lagos' });
};

const statusTone = (status: string) => (status === 'pending_payment' ? 'warning' : status === 'fulfilled' ? 'success' : PAID.has(status) ? 'info' : 'neutral');

/**
 * The customer's home page (THREAT-MODEL-COMMERCE.md CD-29). Every figure comes from the
 * account's own orders; nothing is invented while services are not provisioned yet.
 */
export function DashboardScreen({ onFindDomain, onBilling, fullName, mfaEnabled = true, onSetUpMfa, canPay = true, fetchImpl }: DashboardScreenProps) {
  const firstName = fullName.split(' ')[0] || fullName;
  const [orders, setOrders] = useState<Order[] | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [credit, setCredit] = useState<Money | null>(null);
  const seesBilling = onBilling !== undefined;

  useEffect(() => {
    let active = true;
    void fetchOrders(1, fetchImpl).then((r) => {
      if (!active) return;
      if (r.kind === 'ok') {
        setOrders(r.orders);
        setHasMore(r.hasMore);
      } else setError(r.message);
    });
    // The balance is extra: without it the page is still complete, so a failure shows nothing.
    if (seesBilling) {
      void fetchBilling(fetchImpl).then((r) => {
        if (active && r.kind === 'ok' && r.billing.credit !== null && r.billing.currency) setCredit({ minor: r.billing.credit, currency: r.billing.currency });
      });
    }
    return () => {
      active = false;
    };
  }, [fetchImpl, seesBilling]);

  const unpaid = (orders ?? []).filter((o) => o.status === 'pending_payment');
  const paid = (orders ?? []).filter((o) => PAID.has(o.status));
  const domainsOrdered = paid.reduce((n, o) => n + o.lines.filter((l) => l.hosting === null).length, 0);
  // Orders come newest first, so the last unpaid one is the oldest and due first.
  const next = unpaid.length > 0 ? unpaid[unpaid.length - 1] : undefined;

  return (
    <div className="pc-stack">
      <div className="pc-page-header">
        <div>
          <h1>Welcome back, {firstName}</h1>
          <p className="pc-muted">Here is what is happening on your account.</p>
        </div>
        {onFindDomain && <Button onClick={onFindDomain}>Register a domain</Button>}
      </div>

      {!mfaEnabled && (
        <Alert
          tone="warning"
          title="Protect your account"
          action={
            <Button size="sm" variant="secondary" onClick={onSetUpMfa}>
              Turn on two-step verification
            </Button>
          }
        >
          Your domains and servers are only as safe as your password. Two-step verification takes two minutes to set up.
        </Alert>
      )}

      {error && <Alert tone="danger">{error}</Alert>}
      {orders === null && !error && (
        <p className="pc-muted" role="status">
          Loading your account…
        </p>
      )}

      {orders !== null && (
        <>
          <div className="pc-stats" role="list" aria-label="Account summary">
            <Stat label="Awaiting payment" value={String(unpaid.length)} icon={<ReceiptIcon />} tone="warning" />
            <Stat label="Paid orders" value={String(paid.length)} icon={<CheckIcon />} tone="success" />
            <Stat label="Domains ordered" value={String(domainsOrdered)} icon={<GlobeIcon />} />
          </div>
          {hasMore && <p className="pc-small pc-muted">Figures cover your 20 most recent orders. Billing lists them all.</p>}
          {/* PV-66: staging's simulated registrar; never shown in production (PV-16). */}
          {orders.some((o) => o.simulated) && (
            <Alert tone="info" title="Test orders on staging">
              Orders marked Simulated went through the whole flow, but no real domain was registered and no registrar was charged.
            </Alert>
          )}

          <div className="pc-grid-2 pc-dash">
            <div className="pc-stack">
              {credit && <CreditCard credit={credit} />}
              <Card title="Next invoice" icon={<ClockIcon />} className={next ? 'pc-card--due' : undefined}>
                {next ? (
                  <>
                    <p className="pc-amount">{formatMoney({ minor: next.total, currency: next.currency })}</p>
                    <p className="pc-muted">
                      Invoice {next.invoiceNumber} · order {next.number}
                      {next.tax > 0 ? ` · includes ${next.taxName || 'tax'}` : ''}
                    </p>
                    <div className="pc-card__footer">
                      {canPay && onBilling && (
                        <Button block onClick={onBilling}>
                          Pay now
                        </Button>
                      )}
                      {unpaid.length > 1 && <p className="pc-small pc-muted">You have {unpaid.length} unpaid invoices.</p>}
                      <p className="pc-small pc-muted">Card payments are handled securely by Paystack or Flutterwave. We never see your card number.</p>
                      <GatewayLogos />
                    </div>
                  </>
                ) : (
                  <p className="pc-muted">Nothing to pay right now.</p>
                )}
              </Card>
            </div>

            <Card title="Recent orders" icon={<ReceiptIcon />} actions={orders.length > 0 ? onBilling && <Button variant="ghost" size="sm" onClick={onBilling}>View all</Button> : undefined}>
              {orders.length === 0 ? (
                <div className="pc-stack">
                  <p className="pc-muted">{onFindDomain ? 'You have no orders yet. Find a domain name to get started.' : 'This account has no orders yet.'}</p>
                  {onFindDomain && (
                    <div>
                      <Button variant="secondary" onClick={onFindDomain}>
                        Find a domain
                      </Button>
                    </div>
                  )}
                </div>
              ) : (
                <div className="pc-table-scroll pc-table-scroll--stack pc-table-scroll--stack-narrow">
                  <table className="pc-table" role="table">
                    <thead role="rowgroup">
                      <tr role="row">
                        <th scope="col" role="columnheader">Order</th>
                        <th scope="col" role="columnheader">Items</th>
                        <th scope="col" role="columnheader">Status</th>
                        <th scope="col" role="columnheader">Placed</th>
                        <th scope="col" role="columnheader" className="pc-num">
                          Total
                        </th>
                      </tr>
                    </thead>
                    <tbody role="rowgroup">
                      {orders.slice(0, 5).map((o) => (
                        <tr role="row" key={o.id}>
                          <td role="cell" className="pc-nowrap pc-table__primary">{o.number}</td>
                          <td role="cell" className="pc-table__items" data-label="Items">
                            <OrderItems domains={o.lines.map(orderItem)} />
                          </td>
                          <td role="cell" data-label="Status">
                            <Badge tone={statusTone(o.status)}>{ORDER_STATUS_LABELS[o.status] ?? o.status}</Badge>
                            {o.simulated && (
                              <>
                                {' '}
                                <Badge tone="warning">Simulated</Badge>
                              </>
                            )}
                          </td>
                          <td role="cell" data-label="Placed">{formatDate(o.placedAt)}</td>
                          <td role="cell" className="pc-num" data-label="Total">{formatMoney({ minor: o.total, currency: o.currency })}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </Card>
          </div>
        </>
      )}
    </div>
  );
}

function Stat({ label, value, icon, tone }: { label: string; value: string; icon: ReactNode; tone?: 'warning' | 'success' }) {
  return (
    <div className={`pc-stat${tone ? ` pc-stat--${tone}` : ''}`} role="listitem">
      <span className="pc-stat__icon" aria-hidden="true">
        {icon}
      </span>
      <p className="pc-stat__label">{label}</p>
      <p className="pc-stat__value">{value}</p>
    </div>
  );
}
