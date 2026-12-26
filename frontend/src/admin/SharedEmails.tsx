import { useState } from 'react';
import { Alert, Button, Card, Modal, TextField } from '../components';
import { MailIcon } from '../components/icons';
import { CodeForm, type Common } from './ExistingDomainAssignments';
import { changeSharedEmail } from './adminApi';

/** One address, or "@example.com" for every address there; the server checks it again. */
const ENTRY = /^[^\s@]*@[^\s@]+\.[^\s@]+$/;

/**
 * Emails that prove nothing about who owns a domain
 * (THREAT-MODEL-EXISTING-DOMAINS.md ED-9): domains with one of them always
 * wait for staff. Automatic linking cannot be turned on while the list is empty.
 */
export function SharedEmailsCard({ emails, csrfToken, fetchImpl, onSaved }: Common & { emails: string[] }) {
  const [asking, setAsking] = useState<{ address: string | null } | null>(null);
  const [typed, setTyped] = useState('');
  const adding = asking?.address === null;
  const address = (asking?.address ?? typed).trim().toLowerCase();

  const open = (which: string | null) => {
    setTyped('');
    setAsking({ address: which });
  };

  async function send(code: string) {
    const result = await changeSharedEmail(csrfToken, { address, shared: adding, code }, fetchImpl);
    if (result.kind === 'ok') {
      setAsking(null);
      onSaved(adding ? `${address} is on the list. Its domains wait for staff.` : `${address} is off the list.`);
    }
    return result;
  }

  return (
    <Card title="Paxofi and shared emails" icon={<MailIcon />}>
      <div className="pc-stack">
        <p className="pc-muted">Domains bought with one of these emails are never linked by themselves; staff assign them. Add every email Paxofi used to buy domains for customers.</p>
        {emails.length === 0 ? (
          <Alert tone="warning">The list is empty, so automatic linking cannot be turned on.</Alert>
        ) : (
          <ul className="pc-stack" aria-label="Paxofi and shared emails">
            {emails.map((e) => (
              <li key={e} className="pc-row">
                <span>{e.startsWith('@') ? `Every email ending in ${e}` : e}</span>
                <Button variant="secondary" size="sm" onClick={() => open(e)} aria-label={`Remove ${e}`}>
                  Remove
                </Button>
              </li>
            ))}
          </ul>
        )}
        <div>
          <Button variant="secondary" onClick={() => open(null)}>
            Add an email
          </Button>
        </div>
      </div>
      <Modal
        open={asking !== null}
        title={adding ? 'Add an email' : `Remove ${asking?.address ?? ''}?`}
        description={adding ? 'Its domains will wait for staff, whoever confirms this email.' : 'Its domains can then go to the customer who confirmed this email, without staff.'}
        onClose={() => setAsking(null)}
      >
        {asking !== null && (
          <CodeForm label={adding ? 'Add' : 'Remove'} danger={!adding} ready={() => (!adding || ENTRY.test(address) ? null : 'Type an email, or @ and a domain, like @example.com.')} send={send} onClose={() => setAsking(null)}>
            {adding && (
              <TextField
                label="Email"
                hint="Or type @example.com for every email of that company."
                value={typed}
                onChange={(e) => setTyped(e.target.value)}
                autoCapitalize="none"
                autoComplete="off"
                spellCheck={false}
                maxLength={254}
              />
            )}
          </CodeForm>
        )}
      </Modal>
    </Card>
  );
}
