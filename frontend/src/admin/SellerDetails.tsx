import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Button, Card, Modal, TextField } from '../components';
import { ReceiptIcon } from '../components/icons';
import { isStepUpCode, STEP_UP_CODE_MISSING, STEP_UP_CODE_WRONG, StepUpCodeField } from './StepUpCode';
import { describeWait, type ApiResult } from '../lib/api';
import { formatWhen } from '../lib/activity';
import { fetchSellerDetails, saveSellerDetails, type SellerDetailsValues, type SellerDetailsView, type StaffSession } from './adminApi';

const MAX_LINES = 5;
const MAX_LINE_LENGTH = 76;

function failure(result: ApiResult): string {
  if (result.kind === 'throttled') return `Too many attempts. Try again ${describeWait(result.retryAfterSeconds)}.`;
  if (result.kind === 'rejected' && result.code === 'step_up_failed') return STEP_UP_CODE_WRONG;
  if (result.kind === 'rejected' && result.code === 'invalid') return 'Some details are not valid. Check the name, address, TIN and email and try again.';
  return 'The details could not be saved. Try again.';
}

/**
 * Seller details (THREAT-MODEL-PAYMENTS.md PD-4, PD-10): Paxofi's own name,
 * address, RC number, TIN, VAT number and email, printed on every invoice and
 * credit note PDF. Until name, address and TIN are set, PDF downloads are
 * off. A change needs a fresh authenticator code and is audited.
 */
export function SellerDetailsPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const [data, setData] = useState<SellerDetailsView | 'loading' | 'failed'>('loading');
  const [version, setVersion] = useState(0);
  const [editing, setEditing] = useState(false);
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    let live = true;
    void fetchSellerDetails(fetchImpl).then((result) => {
      if (live) setData(result.kind === 'ok' ? result.data : 'failed');
    });
    return () => {
      live = false;
    };
  }, [fetchImpl, version]);

  if (data === 'loading') return <Card title="Seller details" icon={<ReceiptIcon />}>Loading the seller details…</Card>;
  if (data === 'failed') return <Card title="Seller details" icon={<ReceiptIcon />}><Alert tone="danger">The seller details could not be loaded. Refresh to try again.</Alert></Card>;

  const d = data.details;
  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Seller details</h1>
          <p className="pc-muted">Your company's details, printed at the top of every invoice and credit note PDF. Changes apply to the next PDF anyone downloads.</p>
        </div>
      </div>
      {saved && <Alert tone="success">The seller details were saved.</Alert>}
      {data.complete ? (
        <Alert tone="success">Invoice and credit note PDFs are available to customers and staff.</Alert>
      ) : (
        <Alert tone="warning">Invoice and credit note PDFs are off until the legal name, address and TIN are entered.</Alert>
      )}
      <Card title="Printed on invoices" icon={<ReceiptIcon />}>
        {d === null ? (
          <p className="pc-muted">Nothing entered yet.</p>
        ) : (
          <dl className="pc-facts">
            <div>
              <dt>Legal name</dt>
              <dd>{d.name}</dd>
            </div>
            <div>
              <dt>Registered address</dt>
              <dd>
                {d.addressLines.map((line, i) => (
                  <span key={i}>
                    {i > 0 && <br />}
                    {line}
                  </span>
                ))}
              </dd>
            </div>
            <div>
              <dt>RC number</dt>
              <dd>{d.rc || 'Not set'}</dd>
            </div>
            <div>
              <dt>TIN</dt>
              <dd>{d.tin}</dd>
            </div>
            <div>
              <dt>VAT number</dt>
              <dd>{d.vat || 'Not set'}</dd>
            </div>
            <div>
              <dt>Email</dt>
              <dd>{d.email || 'Not set'}</dd>
            </div>
          </dl>
        )}
        <p className="pc-muted pc-small">{data.updatedAt ? `Last changed ${formatWhen(data.updatedAt)}.` : 'Never changed.'}</p>
        {data.canManage && (
          <Button variant="secondary" onClick={() => { setSaved(false); setEditing(true); }}>
            {d === null ? 'Enter the details' : 'Change the details'}
          </Button>
        )}
      </Card>
      {data.canManage && (
        <Modal open={editing} title="Seller details" description="Printed on every invoice and credit note. Never enter bank details here." onClose={() => setEditing(false)}>
          {editing && (
            <SellerForm
              current={d}
              session={session}
              fetchImpl={fetchImpl}
              onCancel={() => setEditing(false)}
              onSaved={() => {
                setEditing(false);
                setSaved(true);
                setVersion((v) => v + 1);
              }}
            />
          )}
        </Modal>
      )}
    </>
  );
}

function SellerForm({
  current,
  session,
  fetchImpl,
  onCancel,
  onSaved,
}: {
  current: SellerDetailsValues | null;
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onSaved: () => void;
}) {
  const [name, setName] = useState(current?.name ?? '');
  const [lines, setLines] = useState<string[]>(() => Array.from({ length: MAX_LINES }, (_, i) => current?.addressLines[i] ?? ''));
  const [rc, setRc] = useState(current?.rc ?? '');
  const [tin, setTin] = useState(current?.tin ?? '');
  const [vat, setVat] = useState(current?.vat ?? '');
  const [email, setEmail] = useState(current?.email ?? '');
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    const address = lines.map((l) => l.trim()).filter((l) => l !== '');
    if (name.trim() === '' || tin.trim() === '' || address.length === 0) {
      setError('Enter the legal name, at least one address line and the TIN.');
      return;
    }
    if (address.some((l) => l.includes('|') || l.length > MAX_LINE_LENGTH)) {
      setError(`Each address line can have up to ${MAX_LINE_LENGTH} characters and no "|".`);
      return;
    }
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await saveSellerDetails(session.csrfToken, { name, address_lines: address, rc, tin, vat, email, code }, fetchImpl);
    setSaving(false);
    setCode('');
    if (result.kind === 'ok') onSaved();
    else setError(failure(result));
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label="Seller details">
      <fieldset className="pc-form-section">
        <legend>Company</legend>
        <TextField label="Legal name" hint="As registered with the CAC." maxLength={120} value={name} onChange={(e) => setName(e.target.value)} />
        <TextField label="RC number" hint="Optional." maxLength={32} value={rc} onChange={(e) => setRc(e.target.value)} />
        <TextField label="TIN" maxLength={32} value={tin} onChange={(e) => setTin(e.target.value)} />
        <TextField label="VAT number" hint="Optional." maxLength={32} value={vat} onChange={(e) => setVat(e.target.value)} />
        <TextField label="Email" hint="Optional. Shown to customers for billing questions." type="email" maxLength={254} value={email} onChange={(e) => setEmail(e.target.value)} />
      </fieldset>
      <fieldset className="pc-form-section">
        <legend>Registered address</legend>
        {lines.map((line, i) => (
          <TextField
            key={i}
            label={`Address line ${i + 1}`}
            {...(i === 0 ? { hint: 'At least one line. Leave the others empty if not needed.' } : {})}
            maxLength={MAX_LINE_LENGTH}
            value={line}
            onChange={(e) => setLines((all) => all.map((l, j) => (j === i ? e.target.value : l)))}
          />
        ))}
      </fieldset>
      <fieldset className="pc-form-section">
        <legend>Confirm</legend>
        <StepUpCodeField value={code} onChange={setCode} />
      </fieldset>
      {error && <Alert tone="danger">{error}</Alert>}
      <div className="pc-modal__actions">
        <Button variant="secondary" onClick={onCancel}>
          Cancel
        </Button>
        <Button type="submit" loading={saving}>
          Save
        </Button>
      </div>
    </form>
  );
}
