import { useEffect, useRef, useState } from 'react';
import { Alert, Badge, Button, Card, Checkbox, RegistrantDataConsent } from '../components';
import { CartIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { formatRate } from '../lib/billing';
import { fetchCart, removeFromCart } from '../lib/cart';
import { fetchReview, newIdempotencyKey, placeOrder, startReview, type LineStatus, type Review } from '../lib/checkout';
import { hostingLabel, HOSTING_PROBLEMS } from '../lib/hosting';
import { formatMoney } from '../lib/money';
import { NG_STILL_PUBLIC } from '../lib/myDomains';

export interface CheckoutScreenProps {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  onBack: () => void;
  onBilling: () => void;
  /** Called when the cart changed here (a removal, or ordered names leaving it). */
  onCartChange?: () => void;
  /** Polling interval; tests shorten it. */
  pollMs?: number;
}

const STATUS: Record<LineStatus, { tone: Tone; label: string; note?: string }> = {
  checking: { tone: 'info', label: 'Checking…' },
  available: { tone: 'success', label: 'Available' },
  taken: { tone: 'danger', label: 'Taken', note: 'Someone registered this name. Remove it to continue.' },
  unknown: { tone: 'warning', label: "Couldn't confirm", note: "The registry didn't answer. Remove it or try again in a few minutes." },
  try_later: { tone: 'warning', label: 'Temporarily unavailable', note: "We can't register this name right now. Remove it, or try again later." },
  premium: { tone: 'warning', label: 'Premium', note: 'Premium names are not sold yet. Remove it to continue.' },
  not_for_sale: { tone: 'neutral', label: 'Not for sale', note: "We don't sell this extension right now. Remove it to continue." },
};

/**
 * Checkout (CRT-003, CRT-005, CMP-010): the server builds the review from the
 * cart, checks every name with the registry and holds the price for 30
 * minutes. The customer sees renewal prices and that auto-renew is off, then
 * places the order once (one idempotency key per attempt).
 */
export function CheckoutScreen({ csrfToken, fetchImpl, onBack, onBilling, onCartChange, pollMs = 2000 }: CheckoutScreenProps) {
  const [review, setReview] = useState<Review | null>(null);
  const [error, setError] = useState<{ code: string; message: string } | null>(null);
  const [terms, setTerms] = useState(false);
  const [contactConsent, setContactConsent] = useState(false);
  const [confirmCountry, setConfirmCountry] = useState(false);
  const [placing, setPlacing] = useState(false);
  const [placed, setPlaced] = useState<{ orderNumber: string; invoiceNumber: string } | null>(null);
  // PV-102: every line is private unless the customer turns privacy off for it.
  const [optedPublic, setOptedPublic] = useState<ReadonlySet<string>>(new Set());
  const [publishConsent, setPublishConsent] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const key = useRef(newIdempotencyKey());
  const started = useRef(-1);

  useEffect(() => {
    // StrictMode runs effects twice in development; start each attempt once.
    if (started.current === attempt) return;
    started.current = attempt;
    let active = true;
    let timer: ReturnType<typeof setTimeout> | undefined;
    key.current = newIdempotencyKey();
    setOptedPublic(new Set());
    setPublishConsent(false);
    setReview(null);
    setError(null);
    void startReview(csrfToken, fetchImpl).then(function follow(result): void {
      if (!active) return;
      if (result.kind === 'error') {
        setError(result);
        return;
      }
      setReview(result.review);
      if (result.review.status === 'pending') {
        timer = setTimeout(() => void fetchReview(result.review.id, fetchImpl).then(follow), pollMs);
      }
    });
    return () => {
      active = false;
      if (timer) clearTimeout(timer);
    };
  }, [attempt, csrfToken, fetchImpl, pollMs]);

  async function remove(domain: string, hosting = false) {
    const cart = await fetchCart(fetchImpl);
    const line = cart.kind === 'ok' ? (hosting ? cart.cart.hosting : cart.cart.lines).find((l) => l.domain === domain) : undefined;
    if (line) await removeFromCart(line.id, csrfToken, fetchImpl);
    onCartChange?.();
    setAttempt((n) => n + 1);
  }

  // PV-104: a line without privacy can only be bought public, with consent (PV-103).
  // PV-112: a line kept private by the .ng registry is never public.
  const publicDomains = review
    ? review.lines.filter((l) => !l.privacyByRegistry && (!l.privacyOffered || optedPublic.has(l.domain))).map((l) => l.domain)
    : [];

  function setPrivate(domain: string, keepPrivate: boolean) {
    setOptedPublic((current) => {
      const next = new Set(current);
      if (keepPrivate) next.delete(domain);
      else next.add(domain);
      return next;
    });
    setPublishConsent(false);
  }

  async function submit() {
    if (!review) return;
    setPlacing(true);
    const result = await placeOrder(review.id, terms, contactConsent, review.confirmBillingCountry ? confirmCountry : null, key.current, csrfToken, fetchImpl, {
      publicDomains,
      consent: publishConsent,
    });
    setPlacing(false);
    if (result.kind === 'ok') {
      setPlaced({ orderNumber: result.orderNumber, invoiceNumber: result.invoiceNumber });
      onCartChange?.();
    } else {
      setError(result);
    }
  }

  const money = (minor: number | null) => (minor === null || !review ? '—' : formatMoney({ minor, currency: review.currency }));

  if (placed) {
    return (
      <div className="pc-stack">
        <div className="pc-page-header">
          <h1>Order placed</h1>
        </div>
        <Alert tone="success" title={`Order ${placed.orderNumber}`}>
          Invoice {placed.invoiceNumber} is waiting for payment. Pay it on the Billing page and we start on your order: nothing is charged, and no domain is registered or hosting set
          up, until you pay. The price is held for 72 hours.
        </Alert>
        <div className="pc-row">
          <Button onClick={onBilling}>Go to Billing to pay</Button>
          <Button variant="secondary" onClick={onBack}>
            Find more domains
          </Button>
        </div>
      </div>
    );
  }

  return (
    <div className="pc-stack">
      <div className="pc-page-header">
        <div>
          <h1>Checkout</h1>
          <p className="pc-muted">We check every name with the registry and hold these prices for 30 minutes.</p>
        </div>
        <Button variant="secondary" onClick={onBack}>
          Back to domains
        </Button>
      </div>

      {error && (
        <Alert
          tone="danger"
          action={
            error.code === 'billing_details_required' || error.code === 'billing_postcode_required' ? (
              <Button size="sm" variant="secondary" onClick={onBilling}>
                Add billing details
              </Button>
            ) : error.code === 'cart_empty' ? undefined : (
              <Button size="sm" variant="secondary" onClick={() => setAttempt((n) => n + 1)}>
                Review again
              </Button>
            )
          }
        >
          {error.message}
        </Alert>
      )}

      {!review && !error && (
        <p className="pc-muted" role="status">
          Preparing your order…
        </p>
      )}

      {review && (
        <Card title="Your order" icon={<CartIcon />}>
          {review.status === 'pending' && (
            <p className="pc-muted" role="status">
              Checking availability with the registry…
            </p>
          )}
          {review.lines.length > 0 && (
          <div className="pc-table-scroll pc-table-scroll--stack">
          <table className="pc-table" role="table">
            <thead role="rowgroup">
              <tr role="row">
                <th scope="col" role="columnheader">Domain</th>
                <th scope="col" role="columnheader">Status</th>
                <th scope="col" role="columnheader" className="pc-num">
                  1 year
                </th>
                <th scope="col" role="columnheader" className="pc-num">
                  Renews at
                </th>
                <th scope="col" role="columnheader">WHOIS privacy</th>
                <th scope="col" role="columnheader">
                  <span className="pc-visually-hidden">Actions</span>
                </th>
              </tr>
            </thead>
            <tbody role="rowgroup">
              {review.lines.map((line) => {
                const s = STATUS[line.status];
                return (
                  <tr role="row" key={line.domain}>
                    <td role="cell">
                      <strong>{line.domain}</strong>
                      {s.note && <p className="pc-small pc-muted">{s.note}</p>}
                    </td>
                    <td role="cell" data-label="Status">
                      <Badge tone={s.tone}>{s.label}</Badge>
                    </td>
                    <td role="cell" className="pc-num" data-label="1 year">{money(line.price)}</td>
                    <td role="cell" className="pc-num" data-label="Renews at">{line.renewalPrice === null ? '—' : `${money(line.renewalPrice)}/yr`}</td>
                    <td role="cell" data-label="WHOIS privacy">
                      {line.privacyByRegistry ? (
                        <>
                          <span className="pc-small">Privacy Protection Enabled (by the .ng registry)</span>
                          <p className="pc-small pc-muted">{NG_STILL_PUBLIC}</p>
                        </>
                      ) : line.privacyOffered ? (
                        <Checkbox
                          label="Privacy Protection Enabled"
                          aria-label={`Privacy Protection Enabled for ${line.domain}`}
                          checked={!optedPublic.has(line.domain)}
                          onChange={(e) => setPrivate(line.domain, e.target.checked)}
                        />
                      ) : (
                        <span className="pc-small pc-muted">Not available for this extension: your details will be public.</span>
                      )}
                    </td>
                    <td role="cell" className="pc-num">
                      {line.status !== 'available' && line.status !== 'checking' && (
                        <Button size="sm" variant="secondary" onClick={() => void remove(line.domain)}>
                          Remove
                        </Button>
                      )}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
          </div>
          )}
          {review.hosting.length > 0 && (
            <div className="pc-table-scroll pc-table-scroll--stack">
              <table className="pc-table" role="table" aria-label="Web hosting">
                <thead role="rowgroup">
                  <tr role="row">
                    <th scope="col" role="columnheader">Web hosting</th>
                    <th scope="col" role="columnheader">Domain</th>
                    <th scope="col" role="columnheader" className="pc-num">Price</th>
                    <th scope="col" role="columnheader" className="pc-num">Renews at</th>
                    <th scope="col" role="columnheader">
                      <span className="pc-visually-hidden">Actions</span>
                    </th>
                  </tr>
                </thead>
                <tbody role="rowgroup">
                  {review.hosting.map((h) => (
                    <tr role="row" key={h.domain}>
                      <td role="cell">
                        <strong>{h.plan === '' ? 'Hosting' : hostingLabel(h.plan, h.cycle)}</strong>
                        {h.problem !== null && <p className="pc-small pc-field__error">{HOSTING_PROBLEMS[h.problem] ?? 'This plan cannot be ordered now. Remove it to continue.'}</p>}
                      </td>
                      <td role="cell" data-label="Domain">{h.domain}</td>
                      <td role="cell" className="pc-num" data-label="Price">{h.price > 0 ? money(h.price) : '—'}</td>
                      <td role="cell" className="pc-num" data-label="Renews at">{h.renewalPrice > 0 ? money(h.renewalPrice) : '—'}</td>
                      <td role="cell" className="pc-num">
                        {h.problem !== null && (
                          <Button size="sm" variant="secondary" aria-label={`Remove hosting for ${h.domain}`} onClick={() => void remove(h.domain, true)}>
                            Remove
                          </Button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          <dl className="pc-totals">
            <div>
              <dt>Subtotal</dt>
              <dd>{money(review.subtotal)}</dd>
            </div>
            <div>
              <dt>
                {review.tax.name} ({formatRate(review.tax.rateBp)})
              </dt>
              <dd>{money(review.tax.amount)}</dd>
            </div>
            <div className="pc-totals__total">
              <dt>Total due</dt>
              <dd>{money(review.total)}</dd>
            </div>
          </dl>
          <p className="pc-small pc-muted">
            Renewal prices are before tax and may change; we tell you before any renewal. Auto-renew is off: you renew each item yourself.
          </p>
          {review.lines.length > 0 && (
            <p className="pc-small pc-muted">
              WHOIS privacy is free. With it, the public WHOIS shows the registrar&apos;s privacy service instead of your name, address, email and phone.
            </p>
          )}

          {review.status === 'ready' && !review.blocked && (
            <div className="pc-stack">
              {review.confirmBillingCountry && (
                <Checkbox
                  label={`I confirm my billing address is in ${review.billingCountry}. Orders like this are reviewed before they are set up.`}
                  checked={confirmCountry}
                  onChange={(e) => setConfirmCountry(e.target.checked)}
                />
              )}
              {publicDomains.length > 0 && (
                <Checkbox
                  label={`I agree that my name, address, email and phone will be published in the public WHOIS for ${publicDomains.join(', ')}.`}
                  checked={publishConsent}
                  onChange={(e) => setPublishConsent(e.target.checked)}
                />
              )}
              {/* PV-383: hosting alone sends no contact details to a registrar, so there is nothing to agree to. */}
              {review.lines.length > 0 && <RegistrantDataConsent checked={contactConsent} onChange={setContactConsent} />}
              <Checkbox
                label={`I agree to the PaxofiCloud Terms of Service (version ${review.termsVersion}).`}
                checked={terms}
                onChange={(e) => setTerms(e.target.checked)}
              />
              <div className="pc-row">
                <Button onClick={() => void submit()} disabled={placing || !terms || (review.lines.length > 0 && !contactConsent) || (review.confirmBillingCountry && !confirmCountry) || (publicDomains.length > 0 && !publishConsent)}
                >
                  {placing ? 'Placing order…' : `Place order · ${money(review.total)}`}
                </Button>
              </div>
            </div>
          )}
        </Card>
      )}
    </div>
  );
}
