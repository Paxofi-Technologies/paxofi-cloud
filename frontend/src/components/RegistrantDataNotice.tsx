import { registrarList } from '../lib/registrars';
import { Checkbox } from './Checkbox';

/**
 * Provisioning PV-357: said where registrant contact details are about to be
 * sent, so the customer knows before they go abroad.
 */
export function RegistrantDataNotice() {
  return (
    <p className="pc-small pc-muted">
      Your contact details go to the registrar that holds the domain, and from it to the registry for the extension. ICANN and its data escrow providers may also receive them. Our registrars are{' '}
      {registrarList()}, so your details may leave Nigeria. See section 5 of our{' '}
      <a href="/legal/privacy" target="_blank" rel="noopener noreferrer">
        Privacy Policy
      </a>
      .
    </p>
  );
}

/** Provisioning PV-383: the notice with the tick the server requires before any contact details are sent. Never ticked for the customer. */
export function RegistrantDataConsent({ checked, onChange }: { checked: boolean; onChange: (agreed: boolean) => void }) {
  return (
    <div className="pc-stack">
      <RegistrantDataNotice />
      <Checkbox
        label="I agree that these contact details are shared with the registrar, the registry and ICANN to provide the domain, including outside Nigeria."
        checked={checked}
        onChange={(e) => onChange(e.target.checked)}
      />
    </div>
  );
}
