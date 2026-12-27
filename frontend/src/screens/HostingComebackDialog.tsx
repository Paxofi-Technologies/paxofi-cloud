import { useEffect, useState } from 'react';
import { Alert, Button, Modal, SettingList, SettingRow } from '../components';
import { askComeback, fetchComeback, hostingLabel, type ComebackQuote, type MyHosting } from '../lib/hosting';
import { formatMoney, money } from '../lib/money';

export interface HostingComebackDialogProps {
  service: MyHosting | null;
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  /** True once the invoice was made. */
  onClose: (asked: boolean) => void;
}

/** "Get this hosting back" (THREAT-MODEL-HOSTING.md HO-85): what it costs and what happens, before the invoice is made. */
export function HostingComebackDialog({ service, csrfToken, fetchImpl, onClose }: HostingComebackDialogProps) {
  const [quote, setQuote] = useState<ComebackQuote | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [shownFor, setShownFor] = useState(service);
  if (shownFor !== service) {
    setShownFor(service);
    // Kept while the window slides out.
    if (service !== null) {
      setQuote(null);
      setError(null);
    }
  }
  const serviceId = service?.id ?? null;

  useEffect(() => {
    if (serviceId === null) return;
    let live = true;
    void fetchComeback(serviceId, fetchImpl).then((r) => {
      if (!live) return;
      if (r.kind === 'ok') setQuote(r.quote);
      else setError(r.message);
    });
    return () => {
      live = false;
    };
  }, [serviceId, fetchImpl]);

  async function ask() {
    if (quote === null || serviceId === null) return;
    setSaving(true);
    setError(null);
    const r = await askComeback(serviceId, quote.total, csrfToken, fetchImpl);
    setSaving(false);
    if (r.kind === 'ok') onClose(true);
    else setError(r.message);
  }

  const amount = (minorUnits: number): string => (quote === null ? '' : formatMoney(money(minorUnits, quote.currency)));

  return (
    <Modal
      open={service !== null}
      title="Get this hosting back"
      description={service?.domain}
      onClose={() => onClose(false)}
      footer={
        <>
          <Button variant="secondary" onClick={() => onClose(false)}>
            Cancel
          </Button>
          <Button onClick={() => void ask()} loading={saving} disabled={quote === null}>
            Make the invoice
          </Button>
        </>
      }
    >
      {quote === null && error === null && (
        <p className="pc-loading" role="status">
          Loading the price…
        </p>
      )}
      {quote !== null && (
        <div className="pc-stack pc-stack--sm">
          <SettingList>
            <SettingRow label={hostingLabel(quote.plan, quote.cycle)}>{amount(quote.price)}</SettingRow>
            {quote.tax > 0 && <SettingRow label="Tax">{amount(quote.tax)}</SettingRow>}
            <SettingRow label="Total to pay">
              <strong>{amount(quote.total)}</strong>
            </SettingRow>
          </SettingList>
          <ul>
            <li>You have {quote.payDays} days to pay the invoice. It can only be made once.</li>
            <li>Once it is paid, the website, mailboxes and databases come back as they were, usually within a few minutes.</li>
            <li>The new period starts on the day you pay. You are not charged for the days it was off.</li>
          </ul>
        </div>
      )}
      {error !== null && <Alert tone="danger">{error}</Alert>}
    </Modal>
  );
}
