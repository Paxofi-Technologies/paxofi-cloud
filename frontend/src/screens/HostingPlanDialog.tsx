import { useCallback, useEffect, useState } from 'react';
import { Alert, Button, Checkbox, Modal } from '../components';
import type { MyHosting } from '../lib/hosting';
import { askForPlan, changeProblem, confirmPlan, fetchPlanOptions, type PlanOptions } from '../lib/hostingChange';
import { formatMoney, money } from '../lib/money';

export interface HostingPlanDialogProps {
  /** The hosting to change; null when closed. */
  service: MyHosting | null;
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  onClose: () => void;
  onBilling?: (() => void) | undefined;
  pollMs?: number;
}

const day = (iso: string): string => new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'Africa/Lagos' }).format(new Date(iso));

/**
 * Choose a plan, wait while our server checks that it fits, then confirm the
 * amount (THREAT-MODEL-HOSTING.md HO-41). Nothing is charged here: more to pay
 * becomes an invoice.
 */
export function HostingPlanDialog({ service, csrfToken, fetchImpl, onClose, onBilling, pollMs = 2000 }: HostingPlanDialogProps) {
  const [options, setOptions] = useState<PlanOptions | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [terms, setTerms] = useState(false);
  const [choosing, setChoosing] = useState(false);
  const [asked, setAsked] = useState(0);
  const [shownFor, setShownFor] = useState<string | null>(null);
  const id = service?.id ?? null;
  if (id !== null && id !== shownFor) {
    setShownFor(id);
    setOptions(null);
  }
  const [wasOpen, setWasOpen] = useState(false);
  if (wasOpen !== (id !== null)) {
    setWasOpen(id !== null);
    if (id !== null) {
      setError(null);
      setTerms(false);
      setChoosing(false);
    }
  }

  const load = useCallback(async () => {
    if (id === null) return;
    const r = await fetchPlanOptions(id, fetchImpl);
    if (r.kind === 'error') setError(r.message);
    else setOptions(r.options);
  }, [id, fetchImpl]);

  useEffect(() => {
    let active = true;
    if (id !== null) {
      void fetchPlanOptions(id, fetchImpl).then((r) => {
        if (!active) return;
        if (r.kind === 'error') setError(r.message);
        else setOptions(r.options);
      });
    }
    return () => {
      active = false;
    };
  }, [id, fetchImpl]);

  const state = options?.change?.state ?? null;
  const moving = state === 'checking' || state === 'applying' || state === 'crediting';
  useEffect(() => {
    if (id === null || !moving) return;
    // One question at a time; the next waits for the answer.
    const timer = setTimeout(() => void load().then(() => setAsked((n) => n + 1)), pollMs);
    return () => clearTimeout(timer);
  }, [id, moving, load, pollMs, asked]);

  async function choose(plan: string) {
    if (id === null) return;
    setBusy(plan);
    setError(null);
    setTerms(false);
    const r = await askForPlan(id, plan, csrfToken, fetchImpl);
    if (r.kind === 'error') setError(r.message);
    else setChoosing(false);
    await load();
    setBusy(null);
  }

  async function confirm() {
    if (id === null || !options?.change) return;
    setBusy('confirm');
    setError(null);
    const r = await confirmPlan(id, options.change, terms, csrfToken, fetchImpl);
    if (r.kind === 'error') setError(r.message);
    await load();
    setBusy(null);
  }

  const change = options?.change ?? null;
  const amount = (minor: number): string => formatMoney(money(minor, options?.currency ?? 'NGN'));
  const confirming = change?.state === 'fits' && change.quote !== null && !choosing;
  const listed = options !== null && !moving && !confirming && state !== 'ordered';

  return (
    <Modal
      open={service !== null}
      title={`Change plan for ${service?.domain ?? ''}`}
      size="lg"
      onClose={onClose}
      footer={
        confirming ? (
          <>
            <Button variant="secondary" onClick={() => setChoosing(true)} disabled={busy !== null}>
              Choose another plan
            </Button>
            <Button onClick={() => void confirm()} loading={busy === 'confirm'} disabled={!terms || busy !== null}>
              {change.quote !== null && change.quote.pay > 0 ? 'Order this change' : 'Change plan'}
            </Button>
          </>
        ) : (
          <Button variant="secondary" onClick={onClose}>
            Close
          </Button>
        )
      }
    >
      <div className="pc-stack">
        {error !== null && <Alert tone="danger">{error}</Alert>}
        {options === null && error === null && (
          <p className="pc-muted" role="status">
            Getting the plans…
          </p>
        )}
        {moving && change !== null && (
          <p role="status">
            {state === 'checking'
              ? `Checking that what you use now fits ${change.plan}…`
              : state === 'applying'
                ? `Changing to ${change.plan}. This usually takes a minute; you can close this window.`
                : `You are now on ${change.plan}. We are adding your credit.`}
          </p>
        )}
        {state === 'ordered' && change !== null && (
          <>
            <Alert tone="info">
              Pay invoice {change.invoiceNumber} and {change.plan} starts straight away. Nothing changes until then. If you no longer want it, cancel the order in Billing.
            </Alert>
            {onBilling && (
              <div className="pc-row">
                <Button onClick={onBilling}>Open Billing</Button>
              </div>
            )}
          </>
        )}
        {confirming && options !== null && change.quote !== null && (
          <>
            <p>
              {change.plan} fits what you use now. It lasts until {day(options.paidUntil)}, the end of the period you have already paid for.
            </p>
            <dl className="pc-totals">
              {change.quote.pay > 0 ? (
                <>
                  <div>
                    <dt>Difference for the {options.daysLeft} days left</dt>
                    <dd>{amount(change.quote.pay - change.quote.tax)}</dd>
                  </div>
                  <div>
                    <dt>Tax</dt>
                    <dd>{amount(change.quote.tax)}</dd>
                  </div>
                  <div className="pc-totals__total">
                    <dt>To pay</dt>
                    <dd>{amount(change.quote.pay)}</dd>
                  </div>
                </>
              ) : (
                <div className="pc-totals__total">
                  <dt>Added to your account credit</dt>
                  <dd>{amount(change.quote.credit)}</dd>
                </div>
              )}
            </dl>
            <p className="pc-small pc-muted">
              {change.quote.pay > 0
                ? 'We create an invoice. The plan changes once it is paid.'
                : 'The plan changes now. Credit can pay for domain renewals; it is not paid out to your bank or card. Large amounts are checked by our staff first.'}
            </p>
            {service?.renewal != null && <p className="pc-small pc-muted">Your unpaid renewal invoice {service.renewal.invoiceNumber} is for {options.plan}, so it is cancelled. We send a new one at the price of {change.plan}.</p>}
            <Checkbox label={`I agree to the PaxofiCloud Terms of Service (version ${options.termsVersion}).`} checked={terms} onChange={(e) => setTerms(e.target.checked)} />
          </>
        )}
        {listed && (
          <>
            {(state === 'refused' || state === 'failed') && change !== null && (
              <Alert tone="warning">
                Not changed to {change.plan}. {changeProblem(change.code)}
              </Alert>
            )}
            {state === 'done' && change !== null && (
              <Alert tone="success">
                Your last change, to {change.plan}, is done.
                {change.credit !== null && ` ${amount(change.credit.amount)} ${change.credit.waiting ? 'of credit is waiting for a check by our staff.' : 'was added to your account credit.'}`}
              </Alert>
            )}
            <p>
              You are on {options.plan}, paid until {day(options.paidUntil)}. You only pay, or get back, the difference for the {options.daysLeft} days left.
            </p>
            {options.problem !== null && <Alert tone="info">{changeProblem(options.problem)}</Alert>}
            {options.problem === null && options.plans.length === 0 && <p className="pc-muted">There is no other plan for this period now.</p>}
            {options.plans.length > 0 && (
              <ul className="pc-plans">
                {options.plans.map((p) => (
                  <li key={p.plan} className="pc-plan">
                    <h3>{p.name}</h3>
                    {p.description !== '' && <p className="pc-small pc-muted">{p.description}</p>}
                    <p className="pc-plan__price">
                      <strong>{p.pay > 0 ? `${amount(p.pay)} to pay` : `${amount(p.credit)} credit`}</strong>
                    </p>
                    <p className="pc-small pc-muted">{amount(p.price)} for a whole period, before tax</p>
                    <Button size="sm" variant="secondary" onClick={() => void choose(p.plan)} loading={busy === p.plan} disabled={busy !== null} aria-label={`Choose ${p.name}`}>
                      Choose
                    </Button>
                  </li>
                ))}
              </ul>
            )}
          </>
        )}
      </div>
    </Modal>
  );
}
