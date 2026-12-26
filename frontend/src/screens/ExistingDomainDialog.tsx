import { useState, type FormEvent } from 'react';
import { Alert, Button, Modal, TextField } from '../components';
import { confirmDomainCode, requestDomainCode } from '../lib/existingDomain';

export interface ExistingDomainDialogProps {
  open: boolean;
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  onClose: () => void;
  /** The code was right; the domain appears within a few minutes. */
  onConfirmed: (domain: string) => void;
}

/** Bring a domain Paxofi registered before into this account, with a code to its owner's email (THREAT-MODEL-EXISTING-DOMAINS.md ED-10). */
export function ExistingDomainDialog({ open, csrfToken, fetchImpl, onClose, onConfirmed }: ExistingDomainDialogProps) {
  const [name, setName] = useState('');
  const [asked, setAsked] = useState<{ domain: string; claimId: string } | null>(null);
  const [code, setCode] = useState('');
  const [problem, setProblem] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [wasOpen, setWasOpen] = useState(false);

  // Each opening starts afresh (state adjusted during render, not in an effect).
  if (open !== wasOpen) {
    setWasOpen(open);
    if (open) {
      setName('');
      setAsked(null);
      setCode('');
      setProblem(null);
    }
  }

  async function ask(event: FormEvent) {
    event.preventDefault();
    const domain = name.trim().toLowerCase();
    if (domain === '') return;
    setBusy(true);
    setProblem(null);
    const result = await requestDomainCode(domain, csrfToken, fetchImpl);
    setBusy(false);
    if (result.kind === 'error') setProblem(result.message);
    else setAsked({ domain, claimId: result.claimId });
  }

  async function confirm(event: FormEvent) {
    event.preventDefault();
    if (!asked) return;
    if (!/^\s*(\d\s*){6}$/.test(code)) {
      setProblem('Type the 6 digits from the email.');
      return;
    }
    setBusy(true);
    setProblem(null);
    const refused = await confirmDomainCode(asked.claimId, code, csrfToken, fetchImpl);
    setBusy(false);
    setCode('');
    if (refused === null) onConfirmed(asked.domain);
    else setProblem(refused);
  }

  return (
    <Modal
      open={open}
      title="I already have a domain with Paxofi"
      description="Did Paxofi register your domain before? Add it to this account to renew and manage it here."
      onClose={() => {
        if (!busy) onClose();
      }}
    >
      <div className="pc-stack">
        {problem && <Alert tone="danger">{problem}</Alert>}
        {asked === null ? (
          <form className="pc-stack" onSubmit={(e) => void ask(e)} noValidate aria-label="Your domain">
            <TextField label="Domain name" placeholder="example.com" autoComplete="off" autoCapitalize="none" spellCheck={false} maxLength={253} value={name} onChange={(e) => setName(e.target.value)} />
            <p className="pc-small pc-muted">If you signed up with the email the domain was bought with, it can appear here by itself. You do not need this.</p>
            <div>
              <Button type="submit" loading={busy} disabled={name.trim() === ''}>
                Send me a code
              </Button>
            </div>
          </form>
        ) : (
          <form className="pc-stack" onSubmit={(e) => void confirm(e)} noValidate aria-label="Code from the email">
            <Alert tone="info">
              If Paxofi holds {asked.domain}, a code is on its way to the owner email on record for it. It can take a few minutes. Check the spam folder too.
            </Alert>
            <TextField label="Code" hint="6 digits. It works for 15 minutes." inputMode="numeric" autoComplete="one-time-code" maxLength={10} value={code} onChange={(e) => setCode(e.target.value)} />
            <p className="pc-small pc-muted">No code, or you cannot open that email any more? Contact our support team with proof that the domain is yours, such as your payment, and we will add it for you.</p>
            <div className="pc-row">
              <Button type="submit" loading={busy}>
                Add domain
              </Button>
              <Button
                variant="secondary"
                disabled={busy}
                onClick={() => {
                  setAsked(null);
                  setProblem(null);
                }}
              >
                Try another domain
              </Button>
            </div>
          </form>
        )}
      </div>
    </Modal>
  );
}
