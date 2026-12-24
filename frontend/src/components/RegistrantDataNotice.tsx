import { registrarList } from '../lib/registrars';

/**
 * Provisioning PV-357: said where registrant contact details are about to be
 * sent, so the customer knows before they go abroad.
 */
export function RegistrantDataNotice() {
  return (
    <p className="pc-small pc-muted">
      Your contact details go to the registrar that holds the domain, and from it to the registry for the extension. Our registrars are{' '}
      {registrarList()}, so your details may leave Nigeria. See section 5 of our{' '}
      <a href="/legal/privacy" target="_blank" rel="noopener noreferrer">
        Privacy Policy
      </a>
      .
    </p>
  );
}
