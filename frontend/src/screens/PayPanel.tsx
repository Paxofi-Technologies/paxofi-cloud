import { useEffect, useRef, useState } from 'react';
import { Alert, Button, GatewayLogo } from '../components';
import { formatMoney } from '../lib/money';
import {
  fetchPaymentOptions,
  GATEWAY_LABELS,
  newIdempotencyKey,
  openCheckout,
  payFromCredit,
  startPayment,
  type Gateway,
  type PaymentOptions,
} from '../lib/payments';

export interface PayPanelProps {
  orderId: string;
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  /** Full-page navigation to the gateway; tests replace it. */
  navigate?: (url: string) => void;
  /** The invoice was paid from account credit; the caller says so and shows it again. */
  onPaid: () => void;
  /** Milliseconds between checks while the gateway page is prepared. */
  pollMs?: number;
}

/**
 * Pay an unpaid invoice (PY-5, PY-6, PY-17). Offers only the gateways the
 * server lists for this invoice, starts an attempt with a fresh
 * Idempotency-Key, then waits for the server to have the gateway's checkout
 * page and goes there. Card details are entered on the gateway's page only.
 */
export function PayPanel({ orderId, csrfToken, fetchImpl, navigate = (url) => window.location.assign(url), onPaid, pollMs = 1000 }: PayPanelProps) {
  const [options, setOptions] = useState<PaymentOptions | null | 'error'>(null);
  const [busy, setBusy] = useState<Gateway | 'credit' | null>(null);
  const [confirming, setConfirming] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const active = useRef(true);

  useEffect(() => {
    active.current = true;
    void fetchPaymentOptions(orderId, fetchImpl).then((o) => {
      if (active.current) setOptions(o ?? 'error');
    });
    return () => {
      active.current = false;
    };
  }, [orderId, fetchImpl]);

  async function pay(gateway: Gateway) {
    if (busy !== null) return;
    setBusy(gateway);
    setProblem(null);
    const started = await startPayment(csrfToken, orderId, gateway, newIdempotencyKey(), fetchImpl);
    const failed = started.kind === 'error' ? started.message : await openCheckout(started.paymentId, gateway, { fetchImpl, navigate, pollMs, isActive: () => active.current });
    if (failed !== null && active.current) {
      setProblem(failed);
      setBusy(null);
    }
  }

  async function payCredit() {
    if (busy !== null) return;
    setBusy('credit');
    setProblem(null);
    const failed = await payFromCredit(csrfToken, orderId, fetchImpl);
    if (!active.current) return;
    setBusy(null);
    setConfirming(false);
    if (failed !== null) {
      setProblem(failed);
      return;
    }
    onPaid();
  }

  if (options === null)
    return (
      <p className="pc-muted" role="status">
        Loading payment options…
      </p>
    );
  if (options === 'error') return <Alert tone="danger">Payment options could not be loaded. Please try again.</Alert>;
  if (!options.payable) return null;

  const { credit } = options;
  const amount = formatMoney({ minor: options.amount, currency: options.currency });
  const available = formatMoney({ minor: credit.available, currency: options.currency });

  return (
    <section className="pc-pay" aria-label="Pay this invoice">
      <h4>
        {Object.keys(options.fees).length > 0 ? 'Invoice balance' : 'Pay'} {formatMoney({ minor: options.amount, currency: options.currency })}
      </h4>
      {problem && <Alert tone="danger">{problem}</Alert>}
      {credit.state === 'offered' && (
        <div className="pc-pay__option pc-pay__option--credit">
          <p>
            <strong>Account credit</strong>
            <span className="pc-muted pc-small"> You have {available}</span>
          </p>
          {confirming ? (
            <>
              <p className="pc-small">
                Pay {amount} from your credit now? You will have {formatMoney({ minor: credit.available - options.amount, currency: options.currency })} left.
              </p>
              <div className="pc-row">
                <Button onClick={() => void payCredit()} loading={busy === 'credit'}>
                  {busy === 'credit' ? 'Paying…' : `Yes, pay ${amount}`}
                </Button>
                <Button variant="secondary" onClick={() => setConfirming(false)} disabled={busy !== null}>
                  Not now
                </Button>
              </div>
            </>
          ) : (
            <Button onClick={() => setConfirming(true)} disabled={busy !== null}>
              Pay from account credit
            </Button>
          )}
        </div>
      )}
      {credit.state === 'payment_open' && credit.available >= options.amount && (
        <p className="pc-muted pc-small">You can use your account credit once the online payment you started has closed.</p>
      )}
      {credit.state === 'on_hold' && <p className="pc-muted pc-small">Your account credit is on hold. Please pay another way or contact our support team.</p>}
      {options.gateways.length === 0 && credit.state === 'offered' ? null : options.gateways.length === 0 ? (
        <p className="pc-muted">Online payment is not available for this invoice yet. Contact support to pay.</p>
      ) : (
        <>
          <p className="pc-muted pc-small">{credit.state === 'offered' ? 'Or pay online. ' : ''}You will pay on the payment provider’s secure page. We never see your card details.</p>
          <div className="pc-pay__actions">
            {options.gateways.map((gateway) => {
              const fee = options.fees[gateway];
              const label = fee
                ? `Pay ${formatMoney({ minor: fee.total, currency: options.currency })} with ${GATEWAY_LABELS[gateway]}`
                : `Pay with ${GATEWAY_LABELS[gateway]}`;
              return (
                <div key={gateway} className="pc-pay__option">
                  <GatewayLogo gateway={gateway} decorative />
                  <Button onClick={() => void pay(gateway)} disabled={busy !== null && busy !== gateway} loading={busy === gateway}>
                    {busy === gateway ? 'Opening payment page…' : label}
                  </Button>
                  {fee && (
                    <p className="pc-muted pc-small">
                      Includes a {formatMoney({ minor: fee.fee, currency: options.currency })} payment processing fee.
                    </p>
                  )}
                </div>
              );
            })}
          </div>
        </>
      )}
    </section>
  );
}
