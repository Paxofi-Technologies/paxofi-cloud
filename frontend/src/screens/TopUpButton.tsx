import { useEffect, useRef, useState } from 'react';
import { Alert, Button, GatewayLogo, Modal, TextField } from '../components';
import { fetchTopUpOptions, parseAmount, startTopUp, type TopUpOptions } from '../lib/credit';
import { formatMoney, type Currency } from '../lib/money';
import { GATEWAY_LABELS, newIdempotencyKey, openCheckout, type Gateway } from '../lib/payments';

export interface TopUpButtonProps {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  /** Full-page navigation to the gateway; tests replace it. */
  navigate?: (url: string) => void;
  pollMs?: number;
  /** Wait after typing before asking for the price. */
  quoteMs?: number;
}

const QUICK: Record<Currency, number[]> = { NGN: [500_000, 1_000_000, 2_500_000, 5_000_000], USD: [1_000, 2_500, 5_000, 10_000] };

/** Naira and dollars without ".00" for round amounts, as on the quick choices. */
const short = (minor: number, currency: Currency) => formatMoney({ minor, currency }).replace(/\.00$/, '');

/**
 * "Top up" on the account credit card (THREAT-MODEL-PAYMENTS.md TF-1,
 * TF-7). It appears only when the server says it is on. The price with each
 * gateway's fee is the server's and is shown before paying; card details are
 * entered on the gateway's page only.
 */
export function TopUpButton({ csrfToken, fetchImpl, navigate = (url) => window.location.assign(url), pollMs = 1000, quoteMs = 350 }: TopUpButtonProps) {
  const [options, setOptions] = useState<TopUpOptions | null>(null);
  const [open, setOpen] = useState(false);
  const [text, setText] = useState('');
  const [quote, setQuote] = useState<{ amount: number; options: TopUpOptions | null } | null>(null);
  const [busy, setBusy] = useState<Gateway | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const active = useRef(true);

  useEffect(() => {
    active.current = true;
    void fetchTopUpOptions(null, fetchImpl).then((o) => {
      if (active.current) setOptions(o);
    });
    return () => {
      active.current = false;
    };
  }, [fetchImpl]);

  const amount = parseAmount(text);
  const allowed = options !== null && amount !== null && amount >= options.minimum && amount <= options.maximum;

  useEffect(() => {
    if (!open || !allowed || amount === null) return;
    let current = true;
    const timer = setTimeout(() => {
      void fetchTopUpOptions(amount, fetchImpl).then((o) => {
        if (current) setQuote({ amount, options: o });
      });
    }, quoteMs);
    return () => {
      current = false;
      clearTimeout(timer);
    };
  }, [open, allowed, amount, fetchImpl, quoteMs]);

  if (options === null || !options.enabled || options.gateways.length === 0) return null;
  const { currency, minimum, maximum } = options;
  const priced = quote !== null && quote.amount === amount && allowed ? quote : null;
  const limits = `Between ${short(minimum, currency)} and ${short(maximum, currency)}.`;
  const outside = text.trim() !== '' && !allowed ? (amount === null ? 'Enter an amount in numbers, for example 10,000.' : limits) : undefined;

  function close() {
    if (busy !== null) return;
    setOpen(false);
    setProblem(null);
  }

  async function pay(gateway: Gateway) {
    if (busy !== null || amount === null) return;
    setBusy(gateway);
    setProblem(null);
    const started = await startTopUp(csrfToken, amount, gateway, newIdempotencyKey(), fetchImpl);
    const failed = started.kind === 'error' ? started.message : await openCheckout(started.paymentId, gateway, { fetchImpl, navigate, pollMs, isActive: () => active.current });
    if (failed !== null && active.current) {
      setProblem(failed);
      setBusy(null);
    }
  }

  return (
    <>
      <div className="pc-wallet__action">
        <Button onClick={() => setOpen(true)} aria-haspopup="dialog">
          Top up
        </Button>
      </div>
      <Modal
        open={open}
        title="Top up your credit"
        description="Put money in your account credit now and use it for renewals later. It can only pay for PaxofiCloud services on this account."
        onClose={close}
      >
        <div className="pc-stack">
          {problem && <Alert tone="danger">{problem}</Alert>}
          {maximum === 0 ? (
            <Alert tone="info">Your credit is at the most an account can hold or add in a day. Use some of it, or try again tomorrow.</Alert>
          ) : (
            <>
              <TextField
                label={`Amount (${currency === 'NGN' ? 'naira' : 'US dollars'})`}
                inputMode="decimal"
                autoComplete="off"
                maxLength={16}
                placeholder={currency === 'NGN' ? '10,000' : '25'}
                value={text}
                onChange={(e) => setText(e.target.value)}
                error={outside}
                disabled={busy !== null}
                {...(outside ? {} : { hint: limits })}
              />
              <div className="pc-quick" role="group" aria-label="Quick amounts">
                {QUICK[currency]
                  .filter((q) => q <= maximum)
                  .map((q) => (
                    <button key={q} type="button" className="pc-quick__item" aria-pressed={amount === q} disabled={busy !== null} onClick={() => setText((q / 100).toLocaleString('en-NG'))}>
                      {short(q, currency)}
                    </button>
                  ))}
              </div>
              {allowed && priced === null && (
                <p className="pc-muted" role="status">
                  Working out the total…
                </p>
              )}
              {priced !== null && priced.options === null && <Alert tone="danger">The total could not be worked out. Change the amount or try again.</Alert>}
              {priced?.options && (
                <div className="pc-pay" role="group" aria-label="Choose how to pay">
                  <p className="pc-muted pc-small">You will pay on the payment provider’s secure page. We never see your card details.</p>
                  <div className="pc-pay__actions">
                    {priced.options.gateways.map((gateway) => {
                      const price = priced.options?.fees[gateway];
                      if (!price) return null;
                      return (
                        <div key={gateway} className="pc-pay__option">
                          <GatewayLogo gateway={gateway} decorative />
                          <Button onClick={() => void pay(gateway)} disabled={busy !== null && busy !== gateway} loading={busy === gateway}>
                            {busy === gateway ? 'Opening payment page…' : `Pay ${formatMoney({ minor: price.total, currency })} with ${GATEWAY_LABELS[gateway]}`}
                          </Button>
                          <p className="pc-muted pc-small">
                            {price.fee > 0 ? `Includes a ${formatMoney({ minor: price.fee, currency })} payment processing fee. ` : ''}
                            {formatMoney({ minor: priced.amount, currency })} is added to your credit.
                          </p>
                        </div>
                      );
                    })}
                  </div>
                </div>
              )}
            </>
          )}
        </div>
      </Modal>
    </>
  );
}
