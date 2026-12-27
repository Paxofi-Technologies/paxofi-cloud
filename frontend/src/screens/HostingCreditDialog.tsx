import { useState } from 'react';
import { Alert, Button, Checkbox, Modal } from '../components';
import type { MyHosting } from '../lib/hosting';
import { changeHostingCredit, type HostingCredit } from '../lib/hostingCredit';
import { formatMoney, money } from '../lib/money';

/** HO-46: turning it on accepts the terms for future payments; turning it off needs nothing. */
export function HostingCreditDialog({ service, view, csrfToken, fetchImpl, onClose }: { service: MyHosting | null; view: HostingCredit | null; csrfToken: string; fetchImpl?: typeof fetch | undefined; onClose: (changed: boolean) => void }) {
  const [agreed, setAgreed] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [shownFor, setShownFor] = useState(service);
  if (shownFor !== service) {
    setShownFor(service);
    setAgreed(false);
    setError(null);
  }
  const on = service?.id != null && view?.services[service.id]?.enabled === true;

  async function save() {
    if (service?.id == null) return;
    setSaving(true);
    setError(null);
    const r = await changeHostingCredit(service.id, !on, agreed, csrfToken, fetchImpl);
    setSaving(false);
    if (r.kind === 'ok') onClose(true);
    else setError(r.message);
  }

  return (
    <Modal
      open={service !== null}
      title={on ? 'Stop renewing from account credit' : 'Renew from account credit'}
      description={service?.domain}
      onClose={() => onClose(false)}
      footer={
        <>
          <Button variant="secondary" onClick={() => onClose(false)}>
            Cancel
          </Button>
          <Button onClick={() => void save()} loading={saving} disabled={!on && !agreed}>
            {on ? 'Turn off' : 'Turn on'}
          </Button>
        </>
      }
    >
      {on ? (
        <p>We no longer take renewals of this hosting from your credit. You still get each renewal invoice and pay it in Billing.</p>
      ) : (
        <div className="pc-stack">
          <ul>
            <li>We pay each renewal invoice of this hosting from your account credit, a week before the period ends.</li>
            <li>Only if your credit covers the whole invoice. If it does not, nothing is taken, we email you, and try again each day.</li>
            <li>You can turn this off at any time.</li>
          </ul>
          {view?.credit && (
            <p>
              Your account credit now: <strong>{formatMoney(money(view.credit.amount, view.credit.currency))}</strong>
            </p>
          )}
          {view?.credit?.onHold && <Alert tone="warning">Your credit is on hold, so nothing renews from it for now. Please contact our support team.</Alert>}
          <Checkbox label={`I agree to the PaxofiCloud Terms of Service (version ${view?.termsVersion ?? ''}).`} checked={agreed} onChange={(e) => setAgreed(e.target.checked)} />
        </div>
      )}
      {error !== null && <Alert tone="danger">{error}</Alert>}
    </Modal>
  );
}
