import { useEffect, useState } from 'react';
import { Alert, Button, Card, Modal, TextField } from '../components';
import { UserIcon } from '../components/icons';
import { formatWhen } from '../lib/activity';
import { CodeForm, type Common } from './ExistingDomainAssignments';
import { switchRefusal } from './switchRefusal';
import { addHostingTestCustomer, fetchHostingTestCustomers, removeHostingTestCustomer, type HostingTestCustomer } from './adminApi';

const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

/** Who may buy hosting while "Hosting sales" is "Test customers only" (THREAT-MODEL-HOSTING HO-94). */
export function HostingTestCustomersCard({ csrfToken, fetchImpl, onSaved }: Common) {
  const [customers, setCustomers] = useState<HostingTestCustomer[] | null | 'loading'>('loading');
  const [reload, setReload] = useState(0);
  const [asking, setAsking] = useState<'add' | HostingTestCustomer | null>(null);
  const [typed, setTyped] = useState('');
  const adding = asking === 'add';
  const email = typed.trim().toLowerCase();

  useEffect(() => {
    let active = true;
    void fetchHostingTestCustomers(fetchImpl).then((next) => {
      if (active) setCustomers(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, reload]);

  const open = (which: 'add' | HostingTestCustomer) => {
    setTyped('');
    setAsking(which);
  };
  const name = (c: HostingTestCustomer) => c.email ?? 'A closed account';

  async function send(code: string) {
    const result = asking === null || asking === 'add' ? await addHostingTestCustomer(csrfToken, { email, code }, fetchImpl) : await removeHostingTestCustomer(csrfToken, { account_id: asking.accountId, code }, fetchImpl);
    if (result.kind === 'ok') {
      onSaved(asking === null || asking === 'add' ? `${email} is a hosting test customer.` : `${name(asking)} is no longer a hosting test customer.`);
      setAsking(null);
      setReload((n) => n + 1);
    }
    return result;
  }

  return (
    <Card title="Hosting test customers" icon={<UserIcon />}>
      <div className="pc-stack">
        <p className="pc-muted">While “Hosting sales” is set to “Test customers only”, just these customers can buy hosting. They pay the normal price. “DNS for outside domains” uses the same list.</p>
        {customers === 'loading' && <p className="pc-muted">Loading the list…</p>}
        {customers === null && <Alert tone="danger">The list could not be loaded. Try again shortly.</Alert>}
        {Array.isArray(customers) && customers.length === 0 && <p className="pc-muted">Nobody is on the list.</p>}
        {Array.isArray(customers) && customers.length > 0 && (
          <ul className="pc-stack" aria-label="Hosting test customers">
            {customers.map((c) => (
              <li key={c.accountId} className="pc-row">
                <span>
                  {name(c)} <span className="pc-small pc-muted">added {formatWhen(c.addedAt)}</span>
                </span>
                <Button variant="secondary" size="sm" onClick={() => open(c)} aria-label={`Remove ${name(c)}`}>
                  Remove
                </Button>
              </li>
            ))}
          </ul>
        )}
        <div>
          <Button variant="secondary" onClick={() => open('add')}>
            Add a test customer
          </Button>
        </div>
      </div>
      <Modal
        open={asking !== null}
        title={asking === null || asking === 'add' ? 'Add a test customer' : `Remove ${name(asking)}?`}
        description={adding ? 'They need a PaxofiCloud account with a confirmed email.' : 'They can no longer buy hosting while it is on test. Hosting they have already stays.'}
        onClose={() => setAsking(null)}
      >
        {asking !== null && (
          <CodeForm label={adding ? 'Add' : 'Remove'} danger={!adding} ready={() => (!adding || EMAIL.test(email) ? null : 'Type the email they sign in with.')} send={send} explain={switchRefusal} onClose={() => setAsking(null)}>
            {adding && <TextField label="Customer’s email" type="email" value={typed} onChange={(e) => setTyped(e.target.value)} autoCapitalize="none" autoComplete="off" spellCheck={false} maxLength={254} />}
          </CodeForm>
        )}
      </Modal>
    </Card>
  );
}
