import { useEffect, useState, type ReactNode } from 'react';
import { Alert, Badge, Button, Card, CreditCard, GatewayLogos, Modal, OrderItems } from '../components';
import { ClockIcon, GlobeIcon, ReceiptIcon, RenewIcon, ServerIcon, ShieldIcon } from '../components/icons';
import { fetchOrders, orderItem, ORDER_STATUS_LABELS, type Order } from '../lib/checkout';
import { fetchBilling } from '../lib/billing';
import { fetchMyHosting, type MyHosting } from '../lib/hosting';
import { formatMoney, type Money } from '../lib/money';
import { fetchMyDomains, type OwnedDomain } from '../lib/myDomains';
import { TopUpButton } from './TopUpButton';
import { TransferAccountButton } from './TransferAccountButton';
import { attention, day, renewingSoon, serviceLines, type AttentionItem, type Where } from '../lib/overview';

export interface DashboardScreenProps {
  /** Opens domain search; left out when the role cannot place orders (§6.33). */
  onFindDomain?: (() => void) | undefined;
  /** Opens Billing, where unpaid invoices are paid; left out when the role cannot see billing. */
  onBilling?: (() => void) | undefined;
  /** Opens My domains. */
  onMyDomains?: (() => void) | undefined;
  /** Opens My hosting; left out when the role cannot see hosting. */
  onMyHosting?: (() => void) | undefined;
  /** The signed-in customer's name. */
  fullName: string;
  /** Real two-step verification state; the banner shows only when it is off. */
  mfaEnabled?: boolean;
  onSetUpMfa?: () => void;
  /** Needed to top up; without it the button is left out. */
  csrfToken?: string | undefined;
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

/** How many items the card itself shows; "View all" opens the rest. */
const SHOWN_TODO = 2;

type Todo = Omit<AttentionItem, 'where'> & { go: (() => void) | undefined };

function TodoList({ items, onGo }: { items: readonly Todo[]; onGo?: () => void }) {
  return (
    <ul className="pc-lines">
      {items.map(({ key, tone, title, text, action, go }) => (
        <li key={key} className="pc-todo">
          <span className={`pc-todo__dot pc-todo__dot--${tone}`} aria-hidden="true" />
          <div className="pc-todo__text">
            <strong>{title}</strong>
            <p className="pc-small pc-muted">{text}</p>
          </div>
          {go && (
            <Button
              size="sm"
              variant="secondary"
              aria-label={`${action}: ${title}`}
              onClick={() => {
                onGo?.();
                go();
              }}
            >
              {action}
            </Button>
          )}
        </li>
      ))}
    </ul>
  );
}

/**
 * The customer's home page (THREAT-MODEL-COMMERCE.md CD-29, CD-32). Every figure comes from the
 * account's own orders, domains and hosting; what could not be read is left out, never guessed.
 */
export function DashboardScreen({ onFindDomain, onBilling, onMyDomains, onMyHosting, fullName, mfaEnabled = true, onSetUpMfa, canPay = true, csrfToken, fetchImpl }: DashboardScreenProps) {
  const firstName = fullName.split(' ')[0] || fullName;
  const [orders, setOrders] = useState<Order[] | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [credit, setCredit] = useState<(Money & { onHold: boolean }) | null>(null);
  const [domains, setDomains] = useState<OwnedDomain[] | null>(null);
  const [hosting, setHosting] = useState<MyHosting[] | null>(null);
  const [allTodo, setAllTodo] = useState(false);
  const seesBilling = onBilling !== undefined;
  const seesDomains = onMyDomains !== undefined;
  const seesHosting = onMyHosting !== undefined;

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
        if (active && r.kind === 'ok' && r.billing.credit !== null && r.billing.currency) setCredit({ minor: r.billing.credit, currency: r.billing.currency, onHold: r.billing.creditOnHold });
      });
    }
    if (seesDomains) {
      void fetchMyDomains(fetchImpl).then((list) => {
        if (active) setDomains(list);
      });
    }
    if (seesHosting) {
      void fetchMyHosting(fetchImpl).then((r) => {
        if (active && r.kind === 'ok') setHosting(r.services);
      });
    }
    return () => {
      active = false;
    };
  }, [fetchImpl, seesBilling, seesDomains, seesHosting]);

  const unpaid = (orders ?? []).filter((o) => o.status === 'pending_payment');
  const services = serviceLines(domains ?? [], hosting ?? []);
  const open: Record<Where, (() => void) | undefined> = { domains: onMyDomains, hosting: onMyHosting, billing: onBilling };
  const todo: Todo[] = attention(domains ?? [], hosting ?? []).map((x) => ({ ...x, go: open[x.where] }));
  // After what is already broken, before what is only coming up.
  if (!mfaEnabled) {
    const urgent = todo.filter((x) => x.tone === 'danger').length;
    todo.splice(urgent, 0, { key: 'two-step', tone: 'warning', title: 'Protect your account', text: 'Your domains and servers are only as safe as your password. Two-step verification takes two minutes to set up.', action: 'Turn on two-step verification', go: onSetUpMfa });
  }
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

      {todo.length > 0 && (
        <Card title="Needs your attention" icon={<ShieldIcon />} aria-label="Needs your attention">
          <TodoList items={todo.slice(0, SHOWN_TODO)} />
          {todo.length > SHOWN_TODO && (
            <Button variant="ghost" size="sm" block aria-haspopup="dialog" onClick={() => setAllTodo(true)}>
              View all ({todo.length})
            </Button>
          )}
        </Card>
      )}
      <Modal open={allTodo} title="Needs your attention" description="The most urgent is on top. An item goes away once it is solved." onClose={() => setAllTodo(false)}>
        <TodoList items={todo} onGo={() => setAllTodo(false)} />
      </Modal>

      {error && <Alert tone="danger">{error}</Alert>}
      {orders === null && !error && (
        <p className="pc-muted" role="status">
          Loading your account…
        </p>
      )}

      {orders !== null && (
        <>
          <div className="pc-stats" role="list" aria-label="Account summary">
            {domains !== null && <Stat label="Domains" value={String(services.filter((x) => x.kind === 'domain').length)} icon={<GlobeIcon />} />}
            {hosting !== null && <Stat label="Hosting" value={String(services.filter((x) => x.kind === 'hosting').length)} icon={<ServerIcon />} tone="success" />}
            {(domains !== null || hosting !== null) && <Stat label="Due in 30 days" value={String(renewingSoon(services))} icon={<RenewIcon />} />}
            <Stat label="Awaiting payment" value={String(unpaid.length)} icon={<ReceiptIcon />} tone="warning" />
          </div>
          {hasMore && <p className="pc-small pc-muted">Awaiting payment covers your 20 most recent orders. Billing lists them all.</p>}
          {/* PV-66: staging's simulated registrar; never shown in production (PV-16). */}
          {orders.some((o) => o.simulated) && (
            <Alert tone="info" title="Test orders on staging">
              Orders marked Simulated went through the whole flow, but no real domain was registered and no registrar was charged.
            </Alert>
          )}

          <div className="pc-grid-2 pc-dash">
            <div className="pc-stack">
              {credit && <CreditCard credit={credit} onHold={credit.onHold} action={canPay && csrfToken !== undefined && (
                <>
                  <TopUpButton csrfToken={csrfToken} fetchImpl={fetchImpl} />
                  <TransferAccountButton csrfToken={csrfToken} fetchImpl={fetchImpl} />
                </>
              )} />}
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

            <div className="pc-stack">
              {services.length > 0 && (
                <Card title="Your services" icon={<GlobeIcon />} subtitle="What runs out first is on top.">
                  <ul className="pc-lines" aria-label="Your services">
                    {services.slice(0, 5).map((x) => {
                      const go = x.kind === 'domain' ? onMyDomains : onMyHosting;
                      return (
                        <li key={x.key} className="pc-service">
                          <span className="pc-service__icon" aria-hidden="true">
                            {x.kind === 'domain' ? <GlobeIcon /> : <ServerIcon />}
                          </span>
                          <div className="pc-service__name">
                            <strong>{x.name}</strong>
                            <p className="pc-small pc-muted">
                              {x.about}
                              {x.until !== null && ` · ${x.kind === 'domain' ? 'expires' : 'paid until'} ${day(x.until)}`}
                            </p>
                          </div>
                          <Badge tone={x.state.tone}>{x.state.label}</Badge>
                          <Button size="sm" variant="secondary" onClick={go} aria-label={`Manage ${x.name} (${x.about})`}>
                            Manage
                          </Button>
                        </li>
                      );
                    })}
                  </ul>
                  {services.length > 5 && <p className="pc-small pc-muted">And {services.length - 5} more on My domains and My hosting.</p>}
                </Card>
              )}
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
