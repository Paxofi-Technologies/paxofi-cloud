import { useEffect, useState, type ReactNode } from 'react';
import { Alert } from '../components';
import { CartIcon, ClockIcon, MailIcon, UsersIcon } from '../components/icons';
import { fetchCustomerCounts, type CustomerCountsResult } from './adminApi';

const LAGOS = 'Africa/Lagos';
const whole = new Intl.NumberFormat('en-NG');
const monthName = new Intl.DateTimeFormat('en-GB', { month: 'long', timeZone: LAGOS });

/**
 * Identity §6.38: how many customers we have, on the Overview for staff with
 * `reports.view`. Counts only. A failed read says so, never shows zero.
 */
export function CustomerCountsSection({ fetchImpl }: { fetchImpl?: typeof fetch | undefined }) {
  const [state, setState] = useState<CustomerCountsResult | null>(null);

  useEffect(() => {
    let active = true;
    void fetchCustomerCounts(fetchImpl).then((next) => {
      if (active) setState(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  if (state?.kind === 'forbidden') return null;

  return (
    <section className="pc-tiles pc-customer-counts" aria-label="Customer numbers">
      <h2>Customer numbers</h2>
      {state === null && <p role="status">Counting customers…</p>}
      {state?.kind === 'failed' && <Alert tone="danger">We could not count customers just now. Refresh the page to try again.</Alert>}
      {state?.kind === 'loaded' && (
        <>
          <div className="pc-stats" role="list" aria-label="Customer counts">
            <Stat label="Customers" value={state.counts.customers} icon={<UsersIcon />} />
            <Stat label={`New in ${monthName.format(new Date(state.counts.countedAt))}`} value={state.counts.newThisMonth} icon={<ClockIcon />} />
            <Stat label="Have paid for an order" value={state.counts.paid} icon={<CartIcon />} tone="success" />
            <Stat label="Email not confirmed yet" value={state.counts.unconfirmed} icon={<MailIcon />} tone="warning" />
          </div>
          <p className="pc-muted pc-small">{footnote(state.counts.suspended, state.counts.testLeftOut)}</p>
        </>
      )}
    </section>
  );
}

/** What the figures count, so nobody reads a test run or a staff member as a customer. */
export function footnote(suspended: number, testLeftOut: number): string {
  const parts = ['Customers are sign-ups with a confirmed email. Staff are never counted.'];
  if (suspended > 0) parts.push(`${whole.format(suspended)} suspended ${suspended === 1 ? 'customer is' : 'customers are'} included.`);
  if (testLeftOut > 0) parts.push(`${whole.format(testLeftOut)} test ${testLeftOut === 1 ? 'account is' : 'accounts are'} left out.`);
  return parts.join(' ');
}

function Stat({ label, value, icon, tone }: { label: string; value: number; icon: ReactNode; tone?: 'warning' | 'success' }) {
  return (
    <div className={`pc-stat${tone ? ` pc-stat--${tone}` : ''}`} role="listitem">
      <span className="pc-stat__icon" aria-hidden="true">
        {icon}
      </span>
      <p className="pc-stat__label">{label}</p>
      <p className="pc-stat__value">{whole.format(value)}</p>
    </div>
  );
}
