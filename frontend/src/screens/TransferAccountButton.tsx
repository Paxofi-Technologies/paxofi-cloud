import { useEffect, useRef, useState } from 'react';
import { Alert, Button, Modal } from '../components';
import { fetchTransferAccount, requestTransferAccount, type TransferAccount } from '../lib/transfers';

export interface TransferAccountButtonProps {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  /** How often to look again while Paystack gives the number. */
  pollMs?: number;
  /** How many looks before saying it takes longer than usual. */
  pollTries?: number;
}

/**
 * "Pay by bank transfer" on the account credit card (THREAT-MODEL-PAYMENTS.md
 * BT-1, BT-2, BT-13). It appears for naira accounts when new numbers can be
 * asked for, or when the account already has one. Before asking, the customer
 * is told what Paystack gets; afterwards they see the account number to send
 * money to.
 */
export function TransferAccountButton({ csrfToken, fetchImpl, pollMs = 2000, pollTries = 15 }: TransferAccountButtonProps) {
  const [account, setAccount] = useState<TransferAccount | null>(null);
  const [open, setOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [slow, setSlow] = useState(false);
  const [copied, setCopied] = useState(false);
  const active = useRef(true);

  useEffect(() => {
    active.current = true;
    void fetchTransferAccount(fetchImpl).then((a) => {
      if (active.current) setAccount(a);
    });
    return () => {
      active.current = false;
    };
  }, [fetchImpl]);

  // While Paystack gives the number, look again every few seconds.
  useEffect(() => {
    if (!open || account?.state !== 'requested') return;
    let tries = 0;
    let current = true;
    const timer = setInterval(() => {
      tries += 1;
      if (tries > pollTries) {
        setSlow(true);
        clearInterval(timer);
        return;
      }
      void fetchTransferAccount(fetchImpl).then((a) => {
        if (current && a !== null && a.state !== 'requested') setAccount(a);
      });
    }, pollMs);
    return () => {
      current = false;
      clearInterval(timer);
    };
  }, [open, account?.state, fetchImpl, pollMs, pollTries]);

  if (account === null || !account.currencyOk) return null;
  if (account.state !== 'active' && !account.enabled) return null;

  async function ask() {
    if (busy) return;
    setBusy(true);
    setProblem(null);
    setSlow(false);
    const result = await requestTransferAccount(csrfToken, fetchImpl);
    if (!active.current) return;
    setBusy(false);
    if (result.kind === 'error') {
      setProblem(result.message);
      return;
    }
    setAccount((a) => (a === null ? a : { ...a, state: 'requested' }));
  }

  function copy(number: string) {
    void navigator.clipboard?.writeText(number).then(() => {
      if (active.current) setCopied(true);
    });
  }

  return (
    <>
      <div className="pc-wallet__action">
        <Button variant="secondary" onClick={() => setOpen(true)} aria-haspopup="dialog">
          Pay by bank transfer
        </Button>
      </div>
      <Modal
        open={open}
        title="Pay by bank transfer"
        description="Send money from any Nigerian bank account to your own PaxofiCloud account number. It is added to your credit when Paystack confirms it."
        onClose={() => {
          if (!busy) setOpen(false);
        }}
      >
        <div className="pc-stack">
          {problem && <Alert tone="danger">{problem}</Alert>}
          {account.state === 'active' && account.accountNumber !== null && (
            <>
              <dl className="pc-transfer-account" aria-label="Your account number">
                <div>
                  <dt>Bank</dt>
                  <dd>{account.bankName}</dd>
                </div>
                <div>
                  <dt>Account number</dt>
                  <dd className="pc-transfer-account__number">{account.accountNumber}</dd>
                </div>
                <div>
                  <dt>Account name</dt>
                  <dd>{account.accountName}</dd>
                </div>
              </dl>
              <div>
                <Button variant="secondary" onClick={() => copy(account.accountNumber ?? '')}>
                  {copied ? 'Copied' : 'Copy account number'}
                </Button>
              </div>
              <p className="pc-muted pc-small">
                Naira only. What you send is added to your credit once Paystack confirms it, usually within minutes, and you get a receipt by email. This number is yours to keep and use again.
              </p>
            </>
          )}
          {account.state === 'requested' &&
            (slow ? (
              <Alert tone="info">Getting your account number is taking longer than usual. Close this and look again in a few minutes.</Alert>
            ) : (
              <p className="pc-muted" role="status">
                Getting your account number from Paystack…
              </p>
            ))}
          {(account.state === 'none' || account.state === 'failed') && (
            <>
              {account.state === 'failed' && <Alert tone="warning">We could not get an account number last time. You can ask again.</Alert>}
              <p className="pc-muted pc-small">
                To make your account number, we give Paystack the name and phone number in your billing details and your email address. Nothing else, and never your card or bank details.
              </p>
              <div>
                <Button onClick={() => void ask()} loading={busy} disabled={busy}>
                  Get my account number
                </Button>
              </div>
            </>
          )}
        </div>
      </Modal>
    </>
  );
}
