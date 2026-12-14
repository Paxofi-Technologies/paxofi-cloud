import { useEffect, useState } from 'react';
import { Alert, Badge, Button, Card, Checkbox, Modal } from '../components';
import { describeWait } from '../lib/api';
import {
  changeFailed,
  changeOpen,
  fetchMyDomains,
  parseDomain,
  PRIVACY_ERRORS,
  publicConsentText,
  requestPrivacyChange,
  NG_STILL_PUBLIC,
  UNCHANGEABLE_TEXT,
  type OwnedDomain,
  type Privacy,
} from '../lib/myDomains';

export interface MyDomainsScreenProps {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  /** Opens domain search; left out when the role cannot place orders (§6.33). */
  onFindDomains?: (() => void) | undefined;
  /** Whether the role may change WHOIS privacy (§6.33); the server refuses otherwise. */
  canManage?: boolean;
}

const label = (p: Privacy): string => (p === 'private' ? 'Private' : 'Public');

/**
 * The customer's registered domains with a WHOIS privacy switch
 * (THREAT-MODEL-PROVISIONING.md PV-113 to PV-122). Making a domain public
 * needs the consent statement ticked again (PV-115); a change waits for the
 * registrar and is shown as "Changing to …" until it is done.
 */
export function MyDomainsScreen({ csrfToken, fetchImpl, onFindDomains, canManage = true }: MyDomainsScreenProps) {
  const [domains, setDomains] = useState<OwnedDomain[] | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);
  const [asking, setAsking] = useState<{ domain: OwnedDomain; to: Privacy } | null>(null);
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    void fetchMyDomains(fetchImpl).then((list) => {
      if (!active) return;
      setDomains(list);
      setLoadFailed(list === null);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  function open(domain: OwnedDomain) {
    setError(null);
    setNotice(null);
    setConsent(false);
    setAsking({ domain, to: domain.privacy === 'private' ? 'public' : 'private' });
  }

  async function confirm() {
    if (!asking) return;
    setBusy(true);
    setError(null);
    const result = await requestPrivacyChange(asking.domain.id, asking.to, consent, csrfToken, fetchImpl);
    setBusy(false);
    if (result.kind === 'ok') {
      const updated = parseDomain((result.data as { domain?: unknown } | null)?.domain);
      if (updated) setDomains((list) => list?.map((d) => (d.id === updated.id ? updated : d)) ?? list);
      setNotice(`We are changing ${asking.domain.name} to ${label(asking.to).toLowerCase()}. This usually takes a few minutes.`);
      setAsking(null);
      return;
    }
    if (result.kind === 'throttled') setError(`You have changed this domain several times today. Try again in ${describeWait(result.retryAfterSeconds)}.`);
    else if (result.kind === 'rejected') setError(PRIVACY_ERRORS[result.code] ?? 'We could not change this domain. Please try again.');
    else setError('We could not reach PaxofiCloud. Check your connection and try again.');
  }

  const toPublic = asking?.to === 'public';

  return (
    <div className="pc-stack">
      <div className="pc-page-header">
        <div>
          <h1>My domains</h1>
          <p className="pc-muted">Your registered domains, and whether your contact details are hidden from the public WHOIS directory.</p>
        </div>
      </div>

      {notice && <Alert tone="success">{notice}</Alert>}
      {loadFailed && <Alert tone="danger">We could not load your domains. Please refresh the page.</Alert>}

      <Card title="Domains">
        {domains === null && !loadFailed && (
          <p className="pc-muted" role="status">
            Loading…
          </p>
        )}
        {domains?.length === 0 && (
          <div className="pc-stack">
            <p className="pc-muted">You have no registered domains yet.</p>
            {onFindDomains && (
              <div>
                <Button variant="secondary" onClick={onFindDomains}>
                  Find a domain
                </Button>
              </div>
            )}
          </div>
        )}
        {domains && domains.length > 0 && (
          <div className="pc-table-scroll">
            <table className="pc-table">
              <thead>
                <tr>
                  <th scope="col">Domain</th>
                  <th scope="col">Expires</th>
                  <th scope="col">WHOIS privacy</th>
                  <th scope="col">
                    <span className="pc-visually-hidden">Change</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                {domains.map((d) => (
                  <tr key={d.id}>
                    <td>
                      <strong>{d.name}</strong>
                    </td>
                    <td>{new Date(d.expiresAt).toLocaleDateString('en-NG', { dateStyle: 'medium', timeZone: 'Africa/Lagos' })}</td>
                    <td>
                      <Badge tone={d.privacy === 'private' ? 'success' : 'warning'}>{label(d.privacy)}</Badge>
                      {changeOpen(d) && d.change && <p className="pc-muted">Changing to {label(d.change.privacy)}…</p>}
                      {changeFailed(d) && <p className="pc-muted">We could not change this; our team has been told.</p>}
                      {d.unchangeableReason && <p className="pc-muted">{UNCHANGEABLE_TEXT[d.unchangeableReason]}</p>}
                      {d.unchangeableReason === 'registry' && <p className="pc-small pc-muted">{NG_STILL_PUBLIC}</p>}
                    </td>
                    <td>
                      {canManage && d.changeable && (
                        <Button variant="secondary" disabled={changeOpen(d)} onClick={() => open(d)}>
                          {d.privacy === 'private' ? 'Make public' : 'Make private'}
                        </Button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      <Modal
        open={asking !== null}
        title={toPublic ? `Make ${asking?.domain.name ?? ''} public?` : `Make ${asking?.domain.name ?? ''} private?`}
        description={
          toPublic
            ? 'Anyone will be able to look up your contact details for this domain in the public WHOIS and RDAP directory.'
            : 'The public directory will show the registrar’s privacy service instead of your contact details. It is free.'
        }
        onClose={() => {
          if (!busy) setAsking(null);
        }}
        footer={
          <div className="pc-row pc-form-actions">
            <Button variant="secondary" onClick={() => setAsking(null)} disabled={busy}>
              Cancel
            </Button>
            <Button onClick={() => void confirm()} disabled={busy || (toPublic && !consent)}>
              {toPublic ? 'Make public' : 'Make private'}
            </Button>
          </div>
        }
      >
        {error && <Alert tone="danger">{error}</Alert>}
        {toPublic && asking && <Checkbox label={publicConsentText(asking.domain.name)} checked={consent} onChange={(e) => setConsent(e.target.checked)} />}
      </Modal>
    </div>
  );
}
