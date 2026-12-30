import { useRef, useState, type FormEvent } from 'react';
import { Alert, Button, Checkbox, Modal, RegistrantDataConsent, TextField } from '../components';
import { formatRate } from '../lib/billing';
import { newIdempotencyKey } from '../lib/checkout';
import { formatMoney, money } from '../lib/money';
import { NG_STILL_PUBLIC, publicConsentText, type Privacy } from '../lib/myDomains';
import { AUTH_CODE, fetchTransferQuote, placeTransfer, transferMessage, type TransferQuote } from '../lib/transferIn';

export interface TransferInDialogProps {
  open: boolean;
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  /** The name to start with, when the customer typed it already. */
  startWith?: string;
  onClose: () => void;
  /** The order was placed; its invoice waits in Billing. */
  onPlaced: (domain: string, invoiceNumber: string) => void;
}

/**
 * Transfer a domain to PaxofiCloud (THREAT-MODEL-PROVISIONING.md PV-258 to
 * PV-264, PV-270): the name first, then the price, the privacy choice and the
 * terms, and only then the transfer code. The code is sent once with the order
 * and cleared from the form straight after.
 */
export function TransferInDialog({ open, csrfToken, fetchImpl, startWith = '', onClose, onPlaced }: TransferInDialogProps) {
  const [name, setName] = useState('');
  const [quote, setQuote] = useState<TransferQuote | null>(null);
  const [code, setCode] = useState('');
  const [privacy, setPrivacy] = useState<Privacy>('private');
  const [consent, setConsent] = useState(false);
  const [terms, setTerms] = useState(false);
  const [contactConsent, setContactConsent] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [codeError, setCodeError] = useState<string | undefined>(undefined);
  const [busy, setBusy] = useState(false);
  const key = useRef('');
  const [wasOpen, setWasOpen] = useState(false);

  // Each opening starts a fresh form and a fresh idempotency key (state adjusted during render, not in an effect).
  if (open !== wasOpen) {
    setWasOpen(open);
    if (open) {
      setName(startWith);
      setQuote(null);
      setCode('');
      setPrivacy('private');
      setConsent(false);
      setTerms(false);
      setContactConsent(false);
      setProblem(null);
      setCodeError(undefined);
    }
  }

  async function check(event: FormEvent) {
    event.preventDefault();
    const domain = name.trim().toLowerCase();
    if (domain === '') return;
    setBusy(true);
    setProblem(null);
    const result = await fetchTransferQuote(domain, fetchImpl);
    setBusy(false);
    if (result.kind === 'error') {
      setProblem(result.message);
      return;
    }
    key.current = newIdempotencyKey();
    setQuote(result.quote);
    setPrivacy(result.quote.privacy.offered ? 'private' : 'public');
  }

  async function place() {
    if (!quote) return;
    if (!AUTH_CODE.test(code)) {
      setCodeError('Enter the transfer code from your current registrar: 6 to 64 characters, no spaces.');
      return;
    }
    setCodeError(undefined);
    setBusy(true);
    setProblem(null);
    const result = await placeTransfer(
      { domain: quote.domain, authCode: code, privacy, publicConsent: privacy === 'public' && consent, acceptTerms: terms, contactConsent },
      key.current,
      csrfToken,
      fetchImpl,
    );
    setBusy(false);
    setCode('');
    if (result.kind === 'ok') {
      onPlaced(quote.domain, result.invoiceNumber);
      return;
    }
    setProblem(result.message);
  }

  const price = quote?.price ?? null;
  const ready = quote?.transferable === true && price !== null && terms && contactConsent && (privacy === 'private' || consent);

  return (
    <Modal
      open={open}
      title="Transfer a domain to us"
      description="Move a domain you own at another registrar to PaxofiCloud. The transfer includes one more year on the domain."
      onClose={() => {
        if (!busy) onClose();
      }}
      footer={
        quote && quote.transferable ? (
          <div className="pc-row pc-form-actions">
            <Button variant="secondary" onClick={onClose} disabled={busy}>
              Cancel
            </Button>
            <Button onClick={() => void place()} disabled={busy || !ready} loading={busy}>
              Place transfer order
            </Button>
          </div>
        ) : undefined
      }
    >
      <div className="pc-stack">
        {problem && <Alert tone="danger">{problem}</Alert>}
        <form className="pc-stack" onSubmit={(e) => void check(e)} noValidate aria-label="Domain to transfer">
          <TextField
            label="Domain name"
            autoComplete="off"
            spellCheck={false}
            maxLength={253}
            placeholder="example.com"
            value={name}
            onChange={(e) => {
              setName(e.target.value);
              setQuote(null);
            }}
          />
          {!quote && (
            <div>
              <Button type="submit" variant="secondary" loading={busy} disabled={name.trim() === ''}>
                Check price
              </Button>
            </div>
          )}
        </form>
        {quote && !quote.transferable && <Alert tone="warning">{transferMessage(quote.reason)}</Alert>}
        {quote && price && quote.transferable && (
          <div className="pc-stack">
            <dl className="pc-totals">
              <div>
                <dt>Transfer of {quote.domain}, includes 1 year</dt>
                <dd>{formatMoney(money(price.price, quote.currency))}</dd>
              </div>
              <div>
                <dt>
                  {price.taxName} ({formatRate(price.taxRateBp)})
                </dt>
                <dd>{formatMoney(money(price.tax, quote.currency))}</dd>
              </div>
              <div className="pc-totals__total">
                <dt>Total due</dt>
                <dd>{formatMoney(money(price.total, quote.currency))}</dd>
              </div>
            </dl>
            <p className="pc-small pc-muted">Renewal after that: {formatMoney(money(price.renewal, quote.currency))} a year. Your name servers stay as they are, so your website and email keep working.</p>
            {quote.privacy.byRegistry ? (
              <p className="pc-small pc-muted">The .ng registry hides your contact details. {NG_STILL_PUBLIC}</p>
            ) : (
              <div className="pc-stack">
                {quote.privacy.offered && (
                  <Checkbox label="Keep my contact details private in the public WHOIS directory (free)" checked={privacy === 'private'} onChange={(e) => setPrivacy(e.target.checked ? 'private' : 'public')} />
                )}
                {privacy === 'public' && <Checkbox label={publicConsentText(quote.domain)} checked={consent} onChange={(e) => setConsent(e.target.checked)} />}
              </div>
            )}
            <RegistrantDataConsent checked={contactConsent} onChange={setContactConsent} />
            <TextField
              label="Transfer code (EPP code)"
              hint="Ask your current registrar for it. Also make sure the domain is unlocked there."
              type="password"
              autoComplete="off"
              spellCheck={false}
              maxLength={64}
              value={code}
              onChange={(e) => setCode(e.target.value)}
              error={codeError}
            />
            <p className="pc-small pc-muted">We create an invoice. The transfer starts once it is paid and usually finishes within 5 days. If it is refused, we refund you.</p>
            <Checkbox label={`I agree to the PaxofiCloud Terms of Service (version ${quote.termsVersion}).`} checked={terms} onChange={(e) => setTerms(e.target.checked)} />
          </div>
        )}
      </div>
    </Modal>
  );
}
