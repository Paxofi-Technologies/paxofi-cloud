import { useEffect, useRef, useState } from 'react';
import { Alert, Badge, Button, Card, Checkbox, Modal } from '../components';
import { describeWait } from '../lib/api';
import { AUTO_RENEW_TEXT, changeAutoRenew, fetchAutoRenew, lastRunText, type AutoRenewView } from '../lib/autoRenew';
import { formatRate } from '../lib/billing';
import { newIdempotencyKey } from '../lib/checkout';
import { formatMoney, money } from '../lib/money';
import {
  changeFailed,
  changeOpen,
  fetchMyDomains,
  parseDomain,
  PRIVACY_ERRORS,
  publicConsentText,
  requestPrivacyChange,
  NG_STILL_PUBLIC,
  requestRestore,
  RESTORE_ERRORS,
  UNCHANGEABLE_TEXT,
  ABUSE_CATEGORY_TEXT,
  type OwnedDomain,
  type Privacy,
} from '../lib/myDomains';
import { nameServerChangeOpen, nameServerProblem } from '../lib/nameServers';
import { ContactDialog } from './ContactDialog';
import { ExistingDomainDialog } from './ExistingDomainDialog';
import { NameServersDialog } from './NameServersDialog';
import { contactChangeOpen } from '../lib/domainContacts';
import { DnsDialog } from './DnsDialog';
import { TransferInDialog } from './TransferInDialog';
import { TransferOutDialog } from './TransferOutDialog';
import { fetchTransfers, TRANSFER_STATE_HELP, TRANSFER_STATE_LABELS, type TransferItem, type TransferState } from '../lib/transferIn';
import {
  changesClosed,
  fetchRenewalQuote,
  placeRenewal,
  RENEWAL_STATE_LABELS,
  renewalMessage,
  renewalOffered,
  renewalProminent,
  renewalState,
  restoreOffered,
  type RenewalQuote,
  type RenewalState,
} from '../lib/renewal';

export interface MyDomainsScreenProps {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  /** Opens domain search; left out when the role cannot place orders (§6.33). */
  onFindDomains?: (() => void) | undefined;
  /** Whether the role may change WHOIS privacy and DNS records (§6.33); the server refuses otherwise. */
  canManage?: boolean;
  /** Whether the role may place orders, which a renewal is (§6.33, PV-147); the server refuses otherwise. */
  canRenew?: boolean;
  /** Opens Billing, where the renewal invoice is paid. */
  onBilling?: (() => void) | undefined;
  /** Whether two-step verification is on, so the name server step-up asks for a code up front (PV-166). */
  mfaEnabled?: boolean;
  /** Whether the role may spend account credit, which auto-renew does (PV-236, PV-238); the server refuses otherwise. */
  canAutoRenew?: boolean;
}

const label = (p: Privacy): string => (p === 'private' ? 'Private' : 'Public');

const dateText = (iso: string): string => new Date(iso).toLocaleDateString('en-NG', { dateStyle: 'medium', timeZone: 'Africa/Lagos' });

const TRANSFER_TONES: Readonly<Record<TransferState, 'success' | 'warning' | 'danger' | 'neutral'>> = {
  awaiting_payment: 'warning',
  checking: 'neutral',
  starting: 'neutral',
  at_registrar: 'neutral',
  completed: 'success',
  refused: 'danger',
  with_staff: 'warning',
  cancelled: 'neutral',
};

const STATE_TONES: Readonly<Record<RenewalState, 'success' | 'warning' | 'danger'>> = {
  active: 'success',
  expiring: 'warning',
  grace: 'danger',
  redemption: 'danger',
  expired: 'danger',
};

/**
 * The customer's registered domains with a WHOIS privacy switch
 * (THREAT-MODEL-PROVISIONING.md PV-113 to PV-122). Making a domain public
 * needs the consent statement ticked again (PV-115); a change waits for the
 * registrar and is shown as "Changing to …" until it is done.
 */
export function MyDomainsScreen({
  csrfToken,
  fetchImpl,
  onFindDomains,
  canManage = true,
  canRenew = false,
  onBilling,
  mfaEnabled = false,
  canAutoRenew = false,
}: MyDomainsScreenProps) {
  const [domains, setDomains] = useState<OwnedDomain[] | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);
  const [asking, setAsking] = useState<{ domain: OwnedDomain; to: Privacy } | null>(null);
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [renewing, setRenewing] = useState<OwnedDomain | null>(null);
  const [quote, setQuote] = useState<RenewalQuote | null>(null);
  const [renewError, setRenewError] = useState<string | null>(null);
  const [renewTerms, setRenewTerms] = useState(false);
  const [placing, setPlacing] = useState(false);
  const renewKey = useRef('');
  const [nsFor, setNsFor] = useState<OwnedDomain | null>(null);
  const [restoring, setRestoring] = useState<string | null>(null);
  const [dnsFor, setDnsFor] = useState<OwnedDomain | null>(null);
  const [transferOutFor, setTransferOutFor] = useState<OwnedDomain | null>(null);
  const [contactFor, setContactFor] = useState<OwnedDomain | null>(null);
  const [autoRenew, setAutoRenew] = useState<AutoRenewView | null>(null);
  const [autoOn, setAutoOn] = useState<OwnedDomain | null>(null);
  const [autoTerms, setAutoTerms] = useState(false);
  const [autoBusy, setAutoBusy] = useState<string | null>(null);
  const [autoError, setAutoError] = useState<string | null>(null);
  const [transferOpen, setTransferOpen] = useState(false);
  const [existingOpen, setExistingOpen] = useState(false);
  const [transfers, setTransfers] = useState<TransferItem[] | null>(null);

  useEffect(() => {
    let active = true;
    void fetchMyDomains(fetchImpl).then((list) => {
      if (!active) return;
      setDomains(list);
      setLoadFailed(list === null);
    });
    // PV-243: shown only when the server answers; the domains list does not wait for it.
    void fetchAutoRenew(fetchImpl).then((view) => {
      if (active) setAutoRenew(view);
    });
    // PV-270: transfers are shown only when the server answers.
    void fetchTransfers(fetchImpl).then((list) => {
      if (active) setTransfers(list);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  function open(domain: OwnedDomain) {
    setError(null);
    setNotice(null);
    setConsent(false);
    setAsking({ domain, to: domain.privacyKnown && domain.privacy === 'private' ? 'public' : 'private' });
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

  function openRenewal(domain: OwnedDomain) {
    setNotice(null);
    setRenewError(null);
    setRenewTerms(false);
    setQuote(null);
    renewKey.current = newIdempotencyKey();
    setRenewing(domain);
    void fetchRenewalQuote(domain.id, fetchImpl).then((result) => {
      if (result.kind === 'ok') setQuote(result.quote);
      else setRenewError(result.message);
    });
  }

  async function renew() {
    if (!renewing || !quote) return;
    setPlacing(true);
    setRenewError(null);
    const result = await placeRenewal(renewing.id, renewTerms, renewKey.current, csrfToken, fetchImpl);
    setPlacing(false);
    if (result.kind === 'error') {
      setRenewError(result.message);
      return;
    }
    const open = { orderId: result.orderId, orderNumber: result.orderNumber, invoiceNumber: result.invoiceNumber };
    setDomains((list) => list?.map((d) => (d.id === renewing.id ? { ...d, renewalOrder: open } : d)) ?? list);
    setNotice(
      `Renewal ordered for ${renewing.name}${result.invoiceNumber ? ` (invoice ${result.invoiceNumber})` : ''}. Pay the invoice in Billing and we will renew it straight away.`,
    );
    setRenewing(null);
  }

  /** PV-236: off is one click; on opens a dialog with the PV-243 line and the terms. */
  async function setAuto(domain: OwnedDomain, enabled: boolean) {
    setNotice(null);
    setAutoError(null);
    setAutoBusy(domain.id);
    const result = await changeAutoRenew(domain.id, enabled, enabled && autoTerms, csrfToken, fetchImpl);
    setAutoBusy(null);
    if (result.kind === 'error') {
      setAutoError(result.message);
      return;
    }
    setAutoRenew((view) => {
      const row = view?.domains[domain.id];
      return view && row ? { ...view, domains: { ...view.domains, [domain.id]: { ...row, enabled: result.enabled } } } : view;
    });
    setNotice(
      result.enabled
        ? `Auto-renew is on for ${domain.name}. We will renew it from your account credit 30 days before it expires.`
        : `Auto-renew is off for ${domain.name}. Renew it yourself before it expires.`,
    );
    setAutoOn(null);
  }

  /** PV-229: one click asks staff; nothing is charged and the button becomes "Restore requested". */
  async function askRestore(domain: OwnedDomain) {
    setNotice(null);
    setError(null);
    setRestoring(domain.id);
    const result = await requestRestore(domain.id, csrfToken, fetchImpl);
    setRestoring(null);
    if (result.kind === 'ok') {
      const updated = parseDomain((result.data as { domain?: unknown } | null)?.domain);
      if (updated) setDomains((list) => list?.map((d) => (d.id === updated.id ? updated : d)) ?? list);
      setNotice(`We have asked our team to restore ${domain.name}. We will email you the restore price before anything is charged.`);
      return;
    }
    if (result.kind === 'throttled') setError(`Too many requests. Try again in ${describeWait(result.retryAfterSeconds)}.`);
    else if (result.kind === 'rejected') setError(RESTORE_ERRORS[result.code] ?? 'We could not send your request. Please try again.');
    else setError('We could not reach PaxofiCloud. Check your connection and try again.');
  }

  const toPublic = asking?.to === 'public';
  const price = quote?.price ?? null;

  return (
    <div className="pc-stack">
      <div className="pc-page-header">
        <div>
          <h1>My domains</h1>
          <p className="pc-muted">Your registered domains, their name servers, and whether your contact details are hidden from the public WHOIS directory.</p>
        </div>
        {(canManage || canRenew) && (
          <div className="pc-row">
            {canManage && (
              <Button variant="secondary" onClick={() => setExistingOpen(true)}>
                Add my existing domain
              </Button>
            )}
            {canRenew && (
              <Button variant="secondary" onClick={() => setTransferOpen(true)}>
                Transfer a domain to us
              </Button>
            )}
          </div>
        )}
      </div>

      {notice && <Alert tone="success">{notice}</Alert>}
      {autoError && autoOn === null && <Alert tone="danger">{autoError}</Alert>}
      {loadFailed && <Alert tone="danger">We could not load your domains. Please refresh the page.</Alert>}

      {transfers && transfers.length > 0 && (
        <Card title="Transfers">
          <ul className="pc-stack" aria-label="Transfers">
            {transfers.map((t) => (
              <li key={t.orderId}>
                <strong>{t.domain}</strong> <Badge tone={TRANSFER_TONES[t.state]}>{TRANSFER_STATE_LABELS[t.state]}</Badge>
                <p className="pc-small pc-muted">
                  Order {t.orderNumber}, placed {dateText(t.placedAt)}. {TRANSFER_STATE_HELP[t.state]}
                </p>
              </li>
            ))}
          </ul>
        </Card>
      )}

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
        {domains && domains.length > 0 && autoRenew?.credit && (
          <p className="pc-small pc-muted">
            Account credit: <strong>{formatMoney(money(autoRenew.credit.amount, autoRenew.credit.currency))}</strong>
          </p>
        )}
        {domains && domains.length > 0 && (
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table className="pc-table" role="table">
              <thead role="rowgroup">
                <tr role="row">
                  <th scope="col" role="columnheader">Domain</th>
                  <th scope="col" role="columnheader">Expires</th>
                  <th scope="col" role="columnheader">Renewal</th>
                  <th scope="col" role="columnheader">Name servers</th>
                  <th scope="col" role="columnheader">WHOIS privacy</th>
                  <th scope="col" role="columnheader">
                    <span className="pc-visually-hidden">Change</span>
                  </th>
                </tr>
              </thead>
              <tbody role="rowgroup">
                {domains.map((d) => (
                  <tr role="row" key={d.id}>
                    <td role="cell" className="pc-domain-cell">
                      <strong>{d.name}</strong>
                      {renewalState(d) !== 'expired' && (
                        <div>
                          <button type="button" className="pc-link-button pc-small" aria-label={`DNS records for ${d.name}`} onClick={() => setDnsFor(d)}>
                            DNS records
                          </button>
                          {' · '}
                          <button type="button" className="pc-link-button pc-small" aria-label={`Transfer out ${d.name}`} onClick={() => setTransferOutFor(d)}>
                            Transfer out
                          </button>
                          {' · '}
                          <button
                            type="button"
                            className="pc-link-button pc-small"
                            aria-label={`Owner contact for ${d.name}`}
                            onClick={() => {
                              setNotice(null);
                              setContactFor(d);
                            }}
                          >
                            Owner contact
                          </button>
                          {contactChangeOpen(d.contactChange) && <p className="pc-small pc-muted">Owner contact change waiting…</p>}
                        </div>
                      )}
                      {/* PV-331: the registrar's email to the domain owner; ICANN rules let it suspend the domain if the link is not clicked. */}
                      {renewalState(d) !== 'expired' && d.verification?.state === 'confirmed' && <p className="pc-small pc-muted">Owner email confirmed</p>}
                      {renewalState(d) !== 'expired' && d.verification?.state === 'waiting' && (
                        <p className="pc-small">
                          <Badge tone="warning">Confirm owner email</Badge> The registrar emailed the domain owner a link. Click it by {dateText(d.verification.confirmBy)}, or
                          the registrar may suspend the domain. Check the spam folder too.
                        </p>
                      )}
                      {renewalState(d) !== 'expired' && d.verification?.state === 'not_confirmed' && (
                        <p className="pc-small">
                          <Badge tone="danger">Owner email not confirmed</Badge> The registrar may suspend this domain. Contact support and we will send the email again.
                        </p>
                      )}
                    </td>
                    <td role="cell" className="pc-nowrap" data-label="Expires">{dateText(d.expiresAt)}</td>
                    <td role="cell" data-label="Renewal">
                      <Badge tone={STATE_TONES[renewalState(d)]}>{RENEWAL_STATE_LABELS[renewalState(d)]}</Badge>
                      {renewalState(d) === 'grace' && d.restore.renewsAfterExpiry && <p className="pc-small pc-muted">Renew by {dateText(d.graceEndsAt)} to keep it.</p>}
                      {renewalState(d) === 'grace' && !d.restore.renewsAfterExpiry && (
                        <p className="pc-small pc-muted">This domain can no longer be renewed online. Ask us to restore it by {dateText(d.graceEndsAt)}.</p>
                      )}
                      {renewalState(d) === 'redemption' && (
                        <p className="pc-small pc-muted">
                          It can still be restored until {dateText(d.redemptionEndsAt)}. A restore fee applies; we confirm it before you pay.
                        </p>
                      )}
                      {renewalState(d) === 'expired' && <p className="pc-small pc-muted">This domain is no longer registered to you.</p>}
                      {/* PV-339: on abuse hold; renewal stays allowed so the domain is not lost. */}
                      {d.suspended !== null && (
                        <p className="pc-small">
                          <Badge tone="danger">Suspended: contact support</Badge> We received a report that this domain is used for {ABUSE_CATEGORY_TEXT[d.suspended]}. Unlocking,
                          transfer codes, name server and privacy changes are paused while we look into it. You can still renew it.
                        </p>
                      )}
                      {/* PV-306: renewing and transfer codes wait until staff have checked. */}
                      {d.goneAtRegistrar && (
                        <p className="pc-small">
                          <Badge tone="warning">Being checked</Badge> We could not find this domain at its registrar. Our team is checking; renewal and transfer codes are paused until
                          then. Contact support if you moved it yourself.
                        </p>
                      )}
                      {restoreOffered(d) && d.restore.requestedAt !== null && (
                        <p className="pc-small pc-muted">Restore requested on {dateText(d.restore.requestedAt)}. We will email you the price.</p>
                      )}
                      {canManage && restoreOffered(d) && d.restore.requestedAt === null && (
                        <div>
                          <Button variant="secondary" size="sm" disabled={restoring === d.id} onClick={() => void askRestore(d)} aria-label={`Ask us to restore ${d.name}`}>
                            Ask us to restore
                          </Button>
                        </div>
                      )}
                      {d.renewalOrder && (
                        <p className="pc-small pc-muted">
                          Renewal awaiting payment (invoice {d.renewalOrder.invoiceNumber}).{' '}
                          {onBilling && (
                            <Button variant="ghost" onClick={onBilling}>
                              Open Billing
                            </Button>
                          )}
                        </p>
                      )}
                      {canRenew && !d.renewalOrder && !d.goneAtRegistrar && renewalOffered(d) && (
                        <div>
                          {renewalProminent(d) ? (
                            <Button variant="secondary" size="sm" onClick={() => openRenewal(d)}>
                              Renew
                            </Button>
                          ) : (
                            <button type="button" className="pc-link-button pc-small" onClick={() => openRenewal(d)}>
                              Renew early
                            </button>
                          )}
                        </div>
                      )}
                      {(() => {
                        const auto = autoRenew?.domains[d.id];
                        if (!auto || (!auto.enabled && !auto.offered)) return null;
                        const last = lastRunText(auto);
                        return (
                          <div className="pc-small">
                            <p className="pc-muted">
                              Auto-renew: <strong>{auto.enabled ? 'On' : 'Off'}</strong>
                            </p>
                            {last && <p className="pc-muted">{last}</p>}
                            {canAutoRenew && auto.enabled && (
                              <button
                                type="button"
                                className="pc-link-button pc-small"
                                disabled={autoBusy === d.id}
                                aria-label={`Turn off auto-renew for ${d.name}`}
                                onClick={() => void setAuto(d, false)}
                              >
                                Turn off auto-renew
                              </button>
                            )}
                            {canAutoRenew && !auto.enabled && auto.offered && (
                              <button
                                type="button"
                                className="pc-link-button pc-small"
                                aria-label={`Turn on auto-renew for ${d.name}`}
                                onClick={() => {
                                  setNotice(null);
                                  setAutoError(null);
                                  setAutoTerms(false);
                                  setAutoOn(d);
                                }}
                              >
                                Turn on auto-renew
                              </button>
                            )}
                          </div>
                        );
                      })()}
                    </td>
                    <td role="cell" data-label="Name servers">
                      {d.nameServers.current ? (
                        <ul className="pc-plain-list pc-small">
                          {d.nameServers.current.map((host) => (
                            <li key={host}>{host}</li>
                          ))}
                        </ul>
                      ) : (
                        <p className="pc-small pc-muted">Set at registration</p>
                      )}
                      {nameServerChangeOpen(d.nameServers) && <p className="pc-small pc-muted">Changing…</p>}
                      {nameServerProblem(d.nameServers) && <p className="pc-small pc-muted">{nameServerProblem(d.nameServers)}</p>}
                      {!d.nameServers.changeable && <p className="pc-small pc-muted">Name server changes are not available for this domain yet</p>}
                      {canManage && d.nameServers.changeable && !changesClosed(d) && d.suspended === null && (
                        <div>
                          <Button
                            variant="secondary"
                            size="sm"
                            aria-label={`Change name servers for ${d.name}`}
                            disabled={nameServerChangeOpen(d.nameServers)}
                            onClick={() => {
                              setNotice(null);
                              setNsFor(d);
                            }}
                          >
                            Change
                          </Button>
                        </div>
                      )}
                    </td>
                    <td role="cell" data-label="WHOIS privacy">
                      {d.privacyKnown ? <Badge tone={d.privacy === 'private' ? 'success' : 'warning'}>{label(d.privacy)}</Badge> : <Badge tone="neutral">Not known</Badge>}
                      {changeOpen(d) && d.change && <p className="pc-muted">Changing to {label(d.change.privacy)}…</p>}
                      {changeFailed(d) && <p className="pc-muted">We could not change this; our team has been told.</p>}
                      {d.unchangeableReason && <p className="pc-muted">{UNCHANGEABLE_TEXT[d.unchangeableReason]}</p>}
                      {d.unchangeableReason === 'registry' && <p className="pc-small pc-muted">{NG_STILL_PUBLIC}</p>}
                    </td>
                    <td role="cell">
                      {canManage && d.changeable && !changesClosed(d) && d.suspended === null && (
                        <Button variant="secondary" disabled={changeOpen(d)} onClick={() => open(d)}>
                          {d.privacyKnown && d.privacy === 'private' ? 'Make public' : 'Make private'}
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

      <NameServersDialog
        domain={nsFor}
        csrfToken={csrfToken}
        mfaEnabled={mfaEnabled}
        fetchImpl={fetchImpl}
        onClose={() => setNsFor(null)}
        onDone={(updated) => {
          if (updated) setDomains((list) => list?.map((d) => (d.id === updated.id ? updated : d)) ?? list);
          setNotice(`We are changing the name servers for ${nsFor?.name ?? 'your domain'}. This usually takes a few minutes, then up to 48 hours to reach everyone. We have emailed you about it.`);
          setNsFor(null);
        }}
      />

      <ContactDialog
        domain={contactFor}
        csrfToken={csrfToken}
        mfaEnabled={mfaEnabled}
        fetchImpl={fetchImpl}
        onClose={() => setContactFor(null)}
        onDone={(name) => {
          setDomains((list) =>
            list?.map((d) => (d.id === contactFor?.id ? { ...d, contactChange: { state: 'queued', code: null, requestedAt: new Date().toISOString() } } : d)) ?? list,
          );
          setNotice(`We are changing the owner contact for ${name}. This usually takes a few minutes. If you changed the email address, look for the registrar's email and click its link within 15 days. We have emailed you about it.`);
          setContactFor(null);
        }}
      />

      <DnsDialog domain={dnsFor} csrfToken={csrfToken} canManage={canManage} fetchImpl={fetchImpl} onClose={() => setDnsFor(null)} />
      <TransferOutDialog
        domain={transferOutFor}
        csrfToken={csrfToken}
        mfaEnabled={mfaEnabled}
        canManage={canManage}
        fetchImpl={fetchImpl}
        onClose={() => setTransferOutFor(null)}
      />

      <Modal
        open={autoOn !== null}
        title={`Turn on auto-renew for ${autoOn?.name ?? ''}?`}
        description={AUTO_RENEW_TEXT}
        onClose={() => {
          if (autoBusy === null) setAutoOn(null);
        }}
        footer={
          <div className="pc-row pc-form-actions">
            <Button variant="secondary" onClick={() => setAutoOn(null)} disabled={autoBusy !== null}>
              Cancel
            </Button>
            <Button onClick={() => autoOn && void setAuto(autoOn, true)} disabled={autoBusy !== null || !autoTerms}>
              Turn on auto-renew
            </Button>
          </div>
        }
      >
        {autoError && <Alert tone="danger">{autoError}</Alert>}
        <div className="pc-stack">
          {autoRenew?.credit && (
            <p className="pc-muted">
              Your account credit now: <strong>{formatMoney(money(autoRenew.credit.amount, autoRenew.credit.currency))}</strong>. The renewal is paid only if the credit
              covers the whole invoice.
            </p>
          )}
          <p className="pc-small pc-muted">You can turn it off at any time. Only the account owner, admins and billing members can turn it on.</p>
          <Checkbox
            label={`I agree to the PaxofiCloud Terms of Service (version ${autoRenew?.termsVersion ?? ''}).`}
            checked={autoTerms}
            onChange={(e) => setAutoTerms(e.target.checked)}
          />
        </div>
      </Modal>

      <Modal
        open={renewing !== null}
        title={`Renew ${renewing?.name ?? ''} for 1 year`}
        description="The renewal is added to the domain's current expiry, so renewing early loses no time."
        onClose={() => {
          if (!placing) setRenewing(null);
        }}
        footer={
          <div className="pc-row pc-form-actions">
            <Button variant="secondary" onClick={() => setRenewing(null)} disabled={placing}>
              Cancel
            </Button>
            <Button onClick={() => void renew()} disabled={placing || !quote?.renewable || !renewTerms}>
              Place renewal order
            </Button>
          </div>
        }
      >
        {renewError && <Alert tone="danger">{renewError}</Alert>}
        {renewing && quote === null && !renewError && (
          <p className="pc-muted" role="status">
            Getting the price…
          </p>
        )}
        {quote && !quote.renewable && !renewError && <Alert tone="warning">{renewalMessage(quote.reason)}</Alert>}
        {quote && price && quote.renewable && (
          <div className="pc-stack">
            <dl className="pc-totals">
              <div>
                <dt>Renewal, 1 year</dt>
                <dd>{formatMoney(money(price.renew, quote.currency))}</dd>
              </div>
              {price.graceFee > 0 && (
                <div>
                  <dt>Late renewal fee (grace period)</dt>
                  <dd>{formatMoney(money(price.graceFee, quote.currency))}</dd>
                </div>
              )}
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
            <p className="pc-muted">
              New expiry: <strong>{dateText(quote.newExpiresAt)}</strong> (now {dateText(quote.expiresAt)}).
            </p>
            <p className="pc-small pc-muted">We create an invoice. The domain is renewed once it is paid.</p>
            <Checkbox
              label={`I agree to the PaxofiCloud Terms of Service (version ${quote.termsVersion}).`}
              checked={renewTerms}
              onChange={(e) => setRenewTerms(e.target.checked)}
            />
          </div>
        )}
      </Modal>
      <ExistingDomainDialog
        open={existingOpen}
        csrfToken={csrfToken}
        fetchImpl={fetchImpl}
        onClose={() => setExistingOpen(false)}
        onConfirmed={(name) => {
          setExistingOpen(false);
          setNotice(`Thank you. We are adding ${name} to your account. It appears here within a few minutes; refresh the page to see it. We will email you too.`);
        }}
      />
      <TransferInDialog
        open={transferOpen}
        csrfToken={csrfToken}
        fetchImpl={fetchImpl}
        onClose={() => setTransferOpen(false)}
        onPlaced={(domain, invoiceNumber) => {
          setTransferOpen(false);
          setNotice(`We created invoice ${invoiceNumber} for the transfer of ${domain}. Pay it in Billing to start the transfer.`);
          void fetchTransfers(fetchImpl).then((list) => setTransfers(list));
        }}
      />
    </div>
  );
}
