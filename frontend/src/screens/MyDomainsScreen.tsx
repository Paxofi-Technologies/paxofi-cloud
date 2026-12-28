import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Alert, Badge, Button, Card, Checkbox, CreditCard, Modal, SettingList, SettingRow, Switch, TextField } from '../components';
import { GlobeIcon, ListIcon, RenewIcon, TransferIcon, UserIcon } from '../components/icons';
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

/** From this many domains on, each is a short line that opens, with a search box above. */
const COMPACT_FROM = 4;

type Filter = 'all' | 'active' | 'attention';

/** Something the customer should look at: not simply active and settled. */
const needsAttention = (d: OwnedDomain): boolean =>
  renewalState(d) !== 'active' || d.suspended !== null || d.goneAtRegistrar || d.renewalOrder !== null || (d.verification !== null && d.verification.state !== 'confirmed');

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

/** What the renewal state means for the customer, and until when. */
function stateNote(d: OwnedDomain, state: RenewalState): ReactNode {
  const asked = restoreOffered(d) && d.restore.requestedAt !== null ? ` Restore requested on ${dateText(d.restore.requestedAt)}. We will email you the price.` : '';
  if (state === 'grace') {
    return (d.restore.renewsAfterExpiry ? `Renew by ${dateText(d.graceEndsAt)} to keep it.` : `This domain can no longer be renewed online. Ask us to restore it by ${dateText(d.graceEndsAt)}.`) + asked;
  }
  if (state === 'redemption') return `It can still be restored until ${dateText(d.redemptionEndsAt)}. A restore fee applies; we confirm it before you pay.${asked}`;
  return state === 'expired' ? 'This domain is no longer registered to you.' : undefined;
}

function privacyNote(d: OwnedDomain): ReactNode {
  if (changeOpen(d) && d.change) return `Changing to ${label(d.change.privacy)}…`;
  if (changeFailed(d)) return 'We could not change this; our team has been told.';
  if (d.unchangeableReason) return `${UNCHANGEABLE_TEXT[d.unchangeableReason]}${d.unchangeableReason === 'registry' ? `. ${NG_STILL_PUBLIC}` : ''}`;
  if (!d.privacyKnown) return 'We do not know how it is set now. Switch it on to make your details private.';
  return d.privacy === 'private' ? undefined : 'Anyone can look up your contact details.';
}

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
  const [search, setSearch] = useState('');
  const [filter, setFilter] = useState<Filter>('all');
  const [opened, setOpened] = useState<string | null>(null);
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
  const compact = (domains?.length ?? 0) >= COMPACT_FROM;
  const wanted = search.trim().toLowerCase();
  const listed = (domains ?? []).filter((d) => !compact || (d.name.toLowerCase().includes(wanted) && (filter === 'all' || needsAttention(d) === (filter === 'attention'))));

  /** One domain: its state, a line for each setting, then what can be opened for it. */
  function domainCard(d: OwnedDomain) {
    const state = renewalState(d);
    const gone = state === 'expired';
    const auto = autoRenew?.domains[d.id];
    const last = auto ? lastRunText(auto) : null;
    const lock = d.transferLock;
    const mayRenew = canRenew && !d.renewalOrder && !d.goneAtRegistrar && renewalOffered(d);
    const mayChangePrivacy = canManage && d.changeable && !changesClosed(d) && d.suspended === null;
    const isPrivate = d.privacyKnown && d.privacy === 'private';

    const expanded = !compact || opened === d.id;

    return (
      <Card
        key={d.id}
        as="article"
        className={`pc-record${compact ? ' pc-record--line' : ''}`}
        icon={<GlobeIcon />}
        title={d.name}
        subtitle={`${gone ? 'Expired' : 'Expires'} ${dateText(d.expiresAt)}${compact && auto && !gone ? ` · Auto-renew ${auto.enabled ? 'on' : 'off'}` : ''}`}
        actions={
          compact && (
            <>
              {!expanded && <Badge tone={STATE_TONES[state]}>{RENEWAL_STATE_LABELS[state]}</Badge>}
              <Button size="sm" variant="secondary" aria-expanded={expanded} aria-label={`${expanded ? 'Close' : 'Manage'} ${d.name}`} onClick={() => setOpened(expanded ? null : d.id)}>
                {expanded ? 'Close' : 'Manage'}
              </Button>
            </>
          )
        }
      >
        {/* PV-339: on abuse hold; renewal stays allowed so the domain is not lost. */}
        {d.suspended !== null && (
          <Alert tone="danger" title="Suspended: contact support">
            We received a report that this domain is used for {ABUSE_CATEGORY_TEXT[d.suspended]}. Unlocking, transfer codes, name server and privacy changes are paused while we look into it. You can still
            renew it.
          </Alert>
        )}
        {/* PV-306: renewing and transfer codes wait until staff have checked. */}
        {d.goneAtRegistrar && (
          <Alert tone="warning" title="Being checked">
            We could not find this domain at its registrar. Our team is checking; renewal and transfer codes are paused until then. Contact support if you moved it yourself.
          </Alert>
        )}
        {/* PV-331: the registrar's email to the domain owner; ICANN rules let it suspend the domain if the link is not clicked. */}
        {!gone && d.verification?.state === 'waiting' && (
          <Alert tone="warning" title="Confirm owner email">
            The registrar emailed the domain owner a link. Click it by {dateText(d.verification.confirmBy)}, or the registrar may suspend the domain. Check the spam folder too.
          </Alert>
        )}
        {!gone && d.verification?.state === 'not_confirmed' && (
          <Alert tone="danger" title="Owner email not confirmed">
            The registrar may suspend this domain. Contact support and we will send the email again.
          </Alert>
        )}
        {d.renewalOrder && (
          <Alert
            tone="info"
            action={
              onBilling && (
                <Button size="sm" onClick={onBilling}>
                  Open Billing
                </Button>
              )
            }
          >
            Renewal awaiting payment (invoice {d.renewalOrder.invoiceNumber}).
          </Alert>
        )}

        {expanded && (
          <>
            <SettingList>
              <SettingRow label="Status" note={stateNote(d, state)}>
                <Badge tone={STATE_TONES[state]}>{RENEWAL_STATE_LABELS[state]}</Badge>
              </SettingRow>
              {auto && (auto.enabled || auto.offered) && (
                <SettingRow label="Auto-renew" note={last ?? (auto.enabled ? 'From your account credit, 30 days before it expires.' : undefined)}>
                  {canAutoRenew ? (
                    <Switch
                      label={`Auto-renew for ${d.name}`}
                      checked={auto.enabled}
                      busy={autoBusy === d.id}
                      asks={!auto.enabled}
                      onChange={(on) => {
                        if (!on) {
                          void setAuto(d, false);
                          return;
                        }
                        setNotice(null);
                        setAutoError(null);
                        setAutoTerms(false);
                        setAutoOn(d);
                      }}
                    />
                  ) : (
                    <span>{auto.enabled ? 'On' : 'Off'}</span>
                  )}
                </SettingRow>
              )}
              {!gone && (lock.state !== 'unknown' || lock.pending !== null) && (
                <SettingRow
                  label="Transfer lock"
                  note={lock.pending === 'lock' ? 'Locking…' : lock.pending === 'unlock' ? 'Unlocking…' : lock.state === 'unlocked' ? 'Unlocked, so the domain can be moved to another registrar.' : undefined}
                >
                  {canManage ? (
                    <Switch label={`Transfer lock for ${d.name}`} checked={lock.state === 'locked'} busy={lock.pending !== null} asks onChange={() => setTransferOutFor(d)} />
                  ) : (
                    <span>{lock.state === 'locked' ? 'On' : 'Off'}</span>
                  )}
                </SettingRow>
              )}
              <SettingRow label="WHOIS privacy" note={privacyNote(d)}>
                {mayChangePrivacy ? (
                  <Switch label={`WHOIS privacy for ${d.name}`} checked={isPrivate} busy={changeOpen(d)} asks onChange={() => open(d)} />
                ) : d.privacyKnown ? (
                  <Badge tone={d.privacy === 'private' ? 'success' : 'warning'}>{label(d.privacy)}</Badge>
                ) : (
                  <Badge tone="neutral">Not known</Badge>
                )}
              </SettingRow>
              <SettingRow
                label="Name servers"
                note={
                  nameServerChangeOpen(d.nameServers)
                    ? 'Changing…'
                    : (nameServerProblem(d.nameServers) ?? (d.nameServers.changeable ? undefined : 'Name server changes are not available for this domain yet'))
                }
              >
                <div className="pc-setting__stack">
                  {d.nameServers.current ? (
                    <ul className="pc-plain-list">
                      {d.nameServers.current.map((host) => (
                        <li key={host}>{host}</li>
                      ))}
                    </ul>
                  ) : (
                    <span>Set at registration</span>
                  )}
                  {canManage && d.nameServers.changeable && !changesClosed(d) && d.suspended === null && (
                    <button
                      type="button"
                      className="pc-link-button"
                      aria-label={`Change name servers for ${d.name}`}
                      disabled={nameServerChangeOpen(d.nameServers)}
                      onClick={() => {
                        setNotice(null);
                        setNsFor(d);
                      }}
                    >
                      Change
                    </button>
                  )}
                </div>
              </SettingRow>
            </SettingList>

            {mayRenew && renewalProminent(d) && (
              <Button block onClick={() => openRenewal(d)}>
                Renew
              </Button>
            )}
            {canManage && restoreOffered(d) && d.restore.requestedAt === null && (
              <Button variant="secondary" block disabled={restoring === d.id} onClick={() => void askRestore(d)} aria-label={`Ask us to restore ${d.name}`}>
                Ask us to restore
              </Button>
            )}
            {!gone && (
              <div className="pc-tools">
                <button type="button" className="pc-tool" aria-label={`DNS records for ${d.name}`} onClick={() => setDnsFor(d)}>
                  <ListIcon /> DNS records
                </button>
                {canManage && (
                  <button
                    type="button"
                    className="pc-tool"
                    aria-label={`Owner contact for ${d.name}`}
                    onClick={() => {
                      setNotice(null);
                      setContactFor(d);
                    }}
                  >
                    <UserIcon /> Owner contact
                  </button>
                )}
                <button type="button" className="pc-tool" aria-label={`Transfer out ${d.name}`} onClick={() => setTransferOutFor(d)}>
                  <TransferIcon /> Transfer out
                </button>
                {mayRenew && !renewalProminent(d) && (
                  <button type="button" className="pc-tool" onClick={() => openRenewal(d)}>
                    <RenewIcon /> Renew early
                  </button>
                )}
              </div>
            )}
            {!gone && contactChangeOpen(d.contactChange) && <p className="pc-small pc-muted">Owner contact change waiting…</p>}
            {!gone && d.verification?.state === 'confirmed' && <p className="pc-small pc-muted">Owner email confirmed</p>}
          </>
        )}
      </Card>
    );
  }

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
        <Card title="Transfers" icon={<TransferIcon />}>
          <ul className="pc-lines" aria-label="Transfers">
            {transfers.map((t) => (
              <li key={t.orderId}>
                <div className="pc-row-between">
                  <strong>{t.domain}</strong> <Badge tone={TRANSFER_TONES[t.state]}>{TRANSFER_STATE_LABELS[t.state]}</Badge>
                </div>
                <p className="pc-small pc-muted">
                  Order {t.orderNumber}, placed {dateText(t.placedAt)}. {TRANSFER_STATE_HELP[t.state]}
                </p>
              </li>
            ))}
          </ul>
        </Card>
      )}

      {domains === null && !loadFailed && (
        <p className="pc-muted" role="status">
          Loading…
        </p>
      )}
      {domains?.length === 0 && (
        <Card title="No domains yet" icon={<GlobeIcon />} subtitle="You have no registered domains yet.">
          {onFindDomains && (
            <Button variant="secondary" onClick={onFindDomains}>
              Find a domain
            </Button>
          )}
        </Card>
      )}
      {domains && domains.length > 0 && autoRenew?.credit && (
        <CreditCard wide onHold={autoRenew.credit.onHold} credit={money(autoRenew.credit.amount, autoRenew.credit.currency)} />
      )}
      {compact && (
        <div className="pc-filter" role="search">
          <TextField label="Search your domains" type="search" value={search} onChange={(e) => setSearch(e.target.value)} />
          <div className="pc-field">
            <label className="pc-field__label" htmlFor="domain-filter">
              Show
            </label>
            <select id="domain-filter" className="pc-input" value={filter} onChange={(e) => setFilter(e.target.value as Filter)}>
              <option value="all">All domains</option>
              <option value="active">Active</option>
              <option value="attention">Needs attention</option>
            </select>
          </div>
          <p className="pc-small pc-muted" role="status">
            {listed.length} of {domains?.length} domains
          </p>
        </div>
      )}
      {listed.length > 0 && <div className={compact ? 'pc-records pc-records--lines' : 'pc-records'}>{listed.map(domainCard)}</div>}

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
        onClose={() => {
          setTransferOutFor(null);
          // The lock may have been changed there.
          void fetchMyDomains(fetchImpl).then((list) => {
            if (list) setDomains(list);
          });
        }}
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
          {autoRenew?.credit?.onHold && <Alert tone="warning">Your credit is on hold, so nothing renews from it for now. Please contact our support team.</Alert>}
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
