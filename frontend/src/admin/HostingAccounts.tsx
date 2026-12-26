import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, TextField } from '../components';
import type { Tone } from '../components/Badge';
import { formatWhen } from '../lib/activity';
import { fetchHostingAccounts, type HostingAccount } from './adminApi';
import { JOB_CODE_TEXT } from './Orders';

const STATES: Record<string, { tone: Tone; label: string }> = {
  creating: { tone: 'info', label: 'Being set up' },
  active: { tone: 'success', label: 'Active' },
  suspended: { tone: 'warning', label: 'Suspended' },
  terminated: { tone: 'neutral', label: 'Ended' },
  abandoned: { tone: 'neutral', label: 'Not created' },
};

/** HO-41, HO-43: how far a change of plan is. */
const CHANGE_STATES: Record<string, string> = {
  checking: 'checking that it fits',
  fits: 'waiting for the customer to confirm',
  ordered: 'waiting for payment, or being applied',
  applying: 'being applied',
  crediting: 'credit being booked',
};

/** Hosting accounts (THREAT-MODEL-HOSTING.md HO-34): where each customer's hosting is. Read only; staff cannot open a customer's cPanel here. */
export function HostingAccountsPage({ fetchImpl }: { fetchImpl?: typeof fetch | undefined }) {
  const [typed, setTyped] = useState('');
  const [search, setSearch] = useState('');
  const [data, setData] = useState<{ accounts: HostingAccount[]; limit: number } | 'loading' | 'failed'>('loading');
  const [shownFor, setShownFor] = useState(search);
  if (shownFor !== search) {
    setShownFor(search);
    setData('loading');
  }

  useEffect(() => {
    let live = true;
    void fetchHostingAccounts(search, fetchImpl).then((r) => {
      if (live) setData(r.kind === 'ok' ? r : 'failed');
    });
    return () => {
      live = false;
    };
  }, [search, fetchImpl]);

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Hosting accounts</h1>
          <p className="pc-muted">Every hosting account, newest first, with the server it is on.</p>
        </div>
      </div>
      <Card title="Find an account">
        <form
          onSubmit={(e: FormEvent) => {
            e.preventDefault();
            setSearch(typed.trim().toLowerCase());
          }}
        >
          <TextField
            label="Domain starts with"
            value={typed}
            onChange={(e) => setTyped(e.target.value)}
            autoCapitalize="none"
            autoComplete="off"
            spellCheck={false}
            maxLength={253}
            trailing={
              <Button type="submit" variant="secondary">
                Search
              </Button>
            }
          />
        </form>
      </Card>
      {data === 'failed' && <Alert tone="danger">The hosting accounts could not be loaded. Refresh to try again.</Alert>}
      {data === 'loading' && <Card title="Accounts">Loading hosting accounts…</Card>}
      {typeof data === 'object' && (
        <Card title="Accounts">
          {data.accounts.length === 0 ? (
            <p>{search === '' ? 'No hosting accounts yet.' : `No hosting account for a domain that starts with ${search}.`}</p>
          ) : (
            <div className="pc-table-scroll pc-table-scroll--stack">
              <table className="pc-table" role="table">
                <thead role="rowgroup">
                  <tr role="row">
                    {['Domain', 'State', 'Plan', 'Server', 'User name', 'Order', 'Created', 'Paid until'].map((h) => (
                      <th key={h} role="columnheader" scope="col">
                        {h}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody role="rowgroup">
                  {data.accounts.map((a) => {
                    const state = STATES[a.state] ?? { tone: 'neutral' as const, label: a.state };
                    return (
                      <tr role="row" key={a.id}>
                        <td role="cell">
                          {a.domain}
                        </td>
                        <td role="cell" data-label="State">
                          <Badge tone={state.tone}>{state.label}</Badge> {a.simulated && <Badge tone="neutral">Test</Badge>}
                        </td>
                        <td role="cell" data-label="Plan">
                          <div>
                            {a.plan}
                            {a.change !== null && (
                              <div className="pc-small pc-muted">
                                Changing to {a.change.plan}: {CHANGE_STATES[a.change.state] ?? a.change.state}
                                {a.change.code !== null && `. ${JOB_CODE_TEXT[a.change.code] ?? a.change.code}`}
                              </div>
                            )}
                            {a.creditStuck && <Badge tone="danger">Credit for a smaller plan not booked: refund it by hand</Badge>}
                          </div>
                        </td>
                        <td role="cell" data-label="Server">
                          {a.server}
                        </td>
                        <td role="cell" data-label="User name">
                          {a.userName}
                        </td>
                        <td role="cell" data-label="Order">
                          {a.orderNumber}
                        </td>
                        <td role="cell" data-label="Created">
                          {formatWhen(a.createdAt)}
                        </td>
                        <td role="cell" data-label="Paid until">
                          <div>
                            {a.paidUntil === null ? 'Not started' : formatWhen(a.paidUntil)}
                            {a.renewalInvoice !== null && <div className="pc-small pc-muted">Renewal invoice {a.renewalInvoice} is not paid</div>}
                            {a.renewalRefunded === 'before_start' && <div className="pc-small pc-muted">The renewal was refunded, so it was taken back. No new invoice is made for that period.</div>}
                            {a.renewalRefunded === 'after_start' && <Badge tone="warning">This period was refunded in full: decide whether to keep it</Badge>}
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}
          {data.accounts.length >= data.limit && <p className="pc-small pc-muted">Only the newest {data.limit} are shown. Search for a domain to find others.</p>}
        </Card>
      )}
    </>
  );
}
