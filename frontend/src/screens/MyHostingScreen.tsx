import { useEffect, useState } from 'react';
import { Alert, Badge, Button, Card, Modal, SettingList, SettingRow, Switch } from '../components';
import { ServerIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { chooseHostingRenewal, fetchMyHosting, hostingLabel, openHosting, type HostingApp, type MyHosting } from '../lib/hosting';
import { CREDIT_OUTCOMES, fetchHostingCredit, type HostingCredit } from '../lib/hostingCredit';
import { formatMoney, money } from '../lib/money';
import { HostingComebackDialog } from './HostingComebackDialog';
import { HostingCreditDialog } from './HostingCreditDialog';
import { HostingPlanDialog } from './HostingPlanDialog';
import { HostingSiteFacts } from './HostingSiteFacts';

export interface MyHostingScreenProps {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  /** Whether the role may open cPanel; the server refuses otherwise. */
  canManage: boolean;
  /** Whether the role may change DNS records. */
  canPoint: boolean;
  /** Whether the role may pay, and so spend account credit. */
  canPay?: boolean;
  /** Undefined when the role may not order. */
  onOrder?: (() => void) | undefined;
  /** Opens Billing; undefined when the role may not see it. */
  onBilling?: (() => void) | undefined;
  pollMs?: number;
}

const STATES: Record<MyHosting['state'], { tone: Tone; label: string; note: string | null }> = {
  creating: { tone: 'info', label: 'Being set up', note: 'We are setting up your hosting. A new domain is registered first, so this can take a few minutes. Refresh the page to check.' },
  active: { tone: 'success', label: 'Active', note: null },
  suspended: { tone: 'warning', label: 'Suspended', note: null },
  terminated: { tone: 'neutral', label: 'Ended', note: null },
};
const APPS: Record<HostingApp, string> = { cpanel: 'cPanel', email: 'your mailboxes' };

const day = (iso: string): string => new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'Africa/Lagos' }).format(new Date(iso));

/**
 * The account's hosting (THREAT-MODEL-HOSTING.md HO-16, HO-18, HO-33). cPanel
 * opens in a new tab through a link that works once, for a minute.
 */
export function MyHostingScreen({ csrfToken, fetchImpl, canManage, canPoint, canPay = false, onOrder, onBilling, pollMs }: MyHostingScreenProps) {
  const [services, setServices] = useState<MyHosting[] | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [opening, setOpening] = useState<{ id: string; app: HostingApp } | null>(null);
  const [answer, setAnswer] = useState<{ id: string; tone: 'info' | 'danger'; text: string; link?: string } | null>(null);

  const [changing, setChanging] = useState<MyHosting | null>(null);
  const [version, setVersion] = useState(0);
  const [renewing, setRenewing] = useState<MyHosting | null>(null);
  const [credit, setCredit] = useState<HostingCredit | null>(null);
  const [crediting, setCrediting] = useState<MyHosting | null>(null);
  const [returning, setReturning] = useState<MyHosting | null>(null);

  useEffect(() => {
    let active = true;
    void fetchMyHosting(fetchImpl).then((r) => {
      if (!active) return;
      if (r.kind === 'error') setLoadError(r.message);
      else setServices(r.services);
    });
    if (canPay) {
      void fetchHostingCredit(fetchImpl).then((view) => {
        if (active) setCredit(view);
      });
    }
    return () => {
      active = false;
    };
  }, [fetchImpl, canPay, version]);

  async function open(service: MyHosting, app: HostingApp) {
    const id = service.id;
    if (id === null) return;
    setAnswer(null);
    setOpening({ id, app });
    // Browsers only allow a new tab during the click itself, so it is opened now and sent on when the link arrives.
    const tab = service.simulated ? null : window.open('', '_blank');
    if (tab) tab.opener = null;
    const r = await openHosting(id, app, csrfToken, fetchImpl, pollMs);
    setOpening(null);
    if (r.kind === 'error') {
      tab?.close();
      setAnswer({ id, tone: 'danger', text: r.message });
    } else if (service.simulated) {
      setAnswer({ id, tone: 'info', text: `This is a test site, so there is no real server to show. For customers, ${APPS[app]} opens here in a new tab.` });
    } else if (tab) {
      tab.location.replace(r.url);
    } else {
      setAnswer({ id, tone: 'info', text: 'Your browser blocked the new tab. The link works once, for one minute.', link: r.url });
    }
  }

  if (loadError !== null) return <Alert tone="danger">{loadError}</Alert>;
  if (services === null) {
    return (
      <p className="pc-loading" role="status">
        Loading…
      </p>
    );
  }

  return (
    <div className="pc-stack">
      <div className="pc-page-header">
        <div>
          <h1>My hosting</h1>
          <p className="pc-muted">Your web hosting, one card for each domain.</p>
        </div>
        {onOrder && services.length > 0 && (
          <Button variant="secondary" onClick={onOrder}>
            Order hosting
          </Button>
        )}
      </div>
      {services.length === 0 && (
        <Card title="No hosting yet" icon={<ServerIcon />} subtitle="Hosting you order appears here, usually a few minutes after you pay.">
          {onOrder && (
            <div className="pc-row">
              <Button onClick={onOrder}>See hosting plans</Button>
            </div>
          )}
        </Card>
      )}
      {services.map((s) => {
        const state = STATES[s.state];
        const fromCredit = s.id !== null && s.renews && (s.state === 'active' || s.state === 'suspended') ? credit?.services[s.id] : undefined;
        const busy = (app: HostingApp) => opening !== null && opening.id === s.id && opening.app === app;
        return (
          <Card key={s.id ?? s.domain} as="article" className="pc-record" icon={<ServerIcon />} title={s.domain} subtitle={hostingLabel(s.plan, s.cycle)} actions={s.simulated ? <Badge tone="neutral">Test</Badge> : undefined}>
            {s.state === 'suspended' && (
              <p className="pc-small pc-muted">
                {s.stoppedFor === 'unpaid'
                  ? 'The website and mailboxes do not work because the renewal is not paid. Nothing has been deleted. Once it is paid, the hosting comes back by itself, usually within a few minutes.'
                  : `We suspended this hosting${s.stopText === null ? '' : ` because ${s.stopText}`}. The website and mailboxes do not work; nothing has been deleted. Contact support and quote the domain name. If you think this is a mistake, tell us why.`}
              </p>
            )}
            {s.change !== null && (
              <p className="pc-small" role="status">
                {s.change.state === 'ordered' ? `Waiting for payment to change to ${s.change.plan}.` : s.change.state === 'applying' ? `Being changed to ${s.change.plan}.` : `Now on ${s.change.plan}. Your credit is being worked out.`}
              </p>
            )}
            {!s.renews && s.canChooseRenewal && s.paidUntil !== null && (
              <Alert tone="warning">
                This hosting ends on {day(s.paidUntil)} and nothing more is charged. The website and mailboxes stop working then, so save a copy of anything you need. To keep it, turn renewal on before that day.
              </Alert>
            )}
            {s.state === 'terminated' && <EndedNote service={s} now={new Date()} canPay={canPay} onReturn={() => setReturning(s)} onBilling={onBilling} />}
            {s.renewal !== null && s.state !== 'terminated' && (
              <Alert
                tone={s.overdue ? 'warning' : 'info'}
                action={
                  onBilling && !s.renewal.paying ? (
                    <Button size="sm" onClick={onBilling} aria-label={`Pay the renewal of ${s.domain} in Billing`}>
                      Pay in Billing
                    </Button>
                  ) : undefined
                }
              >
                {s.renewal.paying
                  ? `Your payment for renewal invoice ${s.renewal.invoiceNumber} is being processed.`
                  : `${s.overdue ? 'The paid period is over.' : 'Time to renew.'} Pay invoice ${s.renewal.invoiceNumber}, ${formatMoney(money(s.renewal.total, s.renewal.currency))} with tax, to ${s.state === 'suspended' ? 'bring this hosting back' : 'keep this hosting running'}.`}
                {!s.renewal.paying && s.overdue && s.suspendsOn !== null && ` If it is not paid, the hosting is suspended on ${day(s.suspendsOn)}.`}
                {s.renewal.price !== s.renewal.lastPrice && ` The price is ${formatMoney(money(s.renewal.price, s.renewal.currency))} before tax; the last period was ${formatMoney(money(s.renewal.lastPrice, s.renewal.currency))}.`}
              </Alert>
            )}
            <SettingList>
              <SettingRow label="Status" note={state.note ?? undefined}>
                <Badge tone={state.tone}>{state.label}</Badge>
              </SettingRow>
              {s.paidUntil !== null && (
                <SettingRow label="Paid until">
                  <strong>{day(s.paidUntil)}</strong>
                </SettingRow>
              )}
              {s.canChooseRenewal && (
                <SettingRow label="Renewal" note={s.renews ? 'We send an invoice before the period ends.' : undefined}>
                  {onOrder && canManage && s.state === 'active' ? (
                    <Switch label={`Renewal for ${s.domain}`} checked={s.renews} asks onChange={() => setRenewing(s)} />
                  ) : (
                    <span>{s.renews ? 'On' : 'Off'}</span>
                  )}
                </SettingRow>
              )}
              {fromCredit !== undefined && (
                <SettingRow
                  label="Renew from account credit"
                  note={fromCredit.enabled && s.renewal !== null && fromCredit.lastOutcome !== null ? CREDIT_OUTCOMES[fromCredit.lastOutcome] : undefined}
                >
                  <Switch label={`Renew ${s.domain} from account credit`} checked={fromCredit.enabled} asks onChange={() => setCrediting(s)} />
                </SettingRow>
              )}
            </SettingList>
            {s.state === 'active' && canManage && (
              <div className="pc-row">
                <Button onClick={() => void open(s, 'cpanel')} loading={busy('cpanel')} disabled={opening !== null} aria-label={`Open cPanel for ${s.domain}`}>
                  Open cPanel
                </Button>
                <Button variant="secondary" onClick={() => void open(s, 'email')} loading={busy('email')} disabled={opening !== null} aria-label={`Mailboxes for ${s.domain}`}>
                  Mailboxes
                </Button>
                {onOrder && (
                  <Button variant="secondary" onClick={() => setChanging(s)} aria-label={`Change plan for ${s.domain}`}>
                    Change plan
                  </Button>
                )}
              </div>
            )}
            {s.state === 'active' && <HostingSiteFacts service={s} csrfToken={csrfToken} fetchImpl={fetchImpl} canPoint={canPoint} />}
            {answer !== null && answer.id === s.id && (
              <Alert tone={answer.tone}>
                {answer.text}{' '}
                {answer.link !== undefined && (
                  <a href={answer.link} target="_blank" rel="noopener noreferrer" onClick={() => setAnswer(null)}>
                    Open it now
                  </a>
                )}
              </Alert>
            )}
          </Card>
        );
      })}
      <RenewalDialog
        service={renewing}
        csrfToken={csrfToken}
        fetchImpl={fetchImpl}
        onClose={(changed) => {
          setRenewing(null);
          if (changed) setVersion((v) => v + 1);
        }}
      />
      <HostingCreditDialog
        service={crediting}
        view={credit}
        csrfToken={csrfToken}
        fetchImpl={fetchImpl}
        onClose={(changed) => {
          setCrediting(null);
          if (changed) setVersion((v) => v + 1);
        }}
      />
      <HostingComebackDialog
        service={returning}
        csrfToken={csrfToken}
        fetchImpl={fetchImpl}
        onClose={(asked) => {
          setReturning(null);
          if (asked) setVersion((v) => v + 1);
        }}
      />
      <HostingPlanDialog
        service={changing}
        csrfToken={csrfToken}
        fetchImpl={fetchImpl}
        onBilling={onBilling}
        onClose={() => {
          setChanging(null);
          setVersion((v) => v + 1);
        }}
        {...(pollMs === undefined ? {} : { pollMs })}
      />
    </div>
  );
}

/** HO-82, HO-85: until when the files of ended hosting are kept, and how to get it back. */
function EndedNote({ service, now, canPay, onReturn, onBilling }: { service: MyHosting; now: Date; canPay: boolean; onReturn: () => void; onBilling?: (() => void) | undefined }) {
  const { closure, renewal } = service;
  if (service.deletedAt !== null) return <Alert tone="info">This hosting has ended, and its files, mailboxes and databases were deleted on {day(service.deletedAt)}. You can order hosting for {service.domain} again at any time.</Alert>;
  if (closure?.comeback === 'paid') return <Alert tone="info">Your payment has arrived. We are switching this hosting on again, usually within a few minutes.</Alert>;
  if (closure?.comeback === 'invoiced' && renewal !== null) {
    if (renewal.paying) return <Alert tone="info">Your payment for invoice {renewal.invoiceNumber} is being processed.</Alert>;
    return (
      <Alert
        tone="warning"
        action={
          onBilling && (
            <Button size="sm" onClick={onBilling} aria-label={`Pay to get ${service.domain} back in Billing`}>
              Pay in Billing
            </Button>
          )
        }
      >
        Pay invoice {renewal.invoiceNumber}, {formatMoney(money(renewal.total, renewal.currency))} with tax{closure.payUntil !== null && `, by ${day(closure.payUntil)}`} to get this hosting back. Nothing is deleted while the invoice is open.
      </Alert>
    );
  }
  if (closure === null || new Date(closure.keptUntil) <= now) {
    return (
      <Alert tone="warning" action={closure?.canAsk && canPay ? <ReturnButton domain={service.domain} onReturn={onReturn} /> : undefined}>
        This hosting has ended and its files may be deleted at any time. {closure?.canAsk ? 'It can still be brought back now.' : 'If you still need them, contact support today.'}
      </Alert>
    );
  }
  return (
    <Alert tone="warning" action={closure.canAsk && canPay ? <ReturnButton domain={service.domain} onReturn={onReturn} /> : undefined}>
      This hosting has ended and the website and mailboxes are off. We keep the files, mailboxes and databases until {day(closure.keptUntil)}; after that they are deleted for good.{' '}
      {closure.comeback === 'lapsed'
        ? 'The invoice to get it back was not paid in time. If you still want it, contact support before then.'
        : !closure.canAsk
          ? 'If you want it back or need a copy, contact support before then.'
          : canPay
            ? 'You can get it back as it was.'
            : 'An owner or billing member of this account can get it back as it was.'}
    </Alert>
  );
}

const ReturnButton = ({ domain, onReturn }: { domain: string; onReturn: () => void }) => (
  <Button size="sm" onClick={onReturn} aria-haspopup="dialog" aria-label={`Get the hosting for ${domain} back`}>
    Get this hosting back
  </Button>
);

/** HO-56: says what turning renewal off or on does before it is done. */
function RenewalDialog({ service, csrfToken, fetchImpl, onClose }: { service: MyHosting | null; csrfToken: string; fetchImpl?: typeof fetch | undefined; onClose: (changed: boolean) => void }) {
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [shownFor, setShownFor] = useState(service);
  if (shownFor !== service) {
    setShownFor(service);
    setError(null);
  }
  const off = service?.renews === true;
  const end = service?.paidUntil == null ? '' : day(service.paidUntil);

  async function save() {
    if (service?.id == null) return;
    setSaving(true);
    setError(null);
    const r = await chooseHostingRenewal(service.id, !service.renews, csrfToken, fetchImpl);
    setSaving(false);
    if (r.kind === 'ok') onClose(true);
    else setError(r.message);
  }

  return (
    <Modal
      open={service !== null}
      title={`${off ? 'Turn off' : 'Turn on'} renewal`}
      description={service?.domain}
      onClose={() => onClose(false)}
      footer={
        <>
          <Button variant="secondary" onClick={() => onClose(false)}>
            Cancel
          </Button>
          <Button variant={off ? 'danger' : 'primary'} onClick={() => void save()} loading={saving}>
            {off ? 'Turn off renewal' : 'Turn on renewal'}
          </Button>
        </>
      }
    >
      {off ? (
        <ul>
          <li>The hosting keeps working until {end}.</li>
          <li>On that day it ends: the website and mailboxes stop working.</li>
          <li>An unpaid renewal invoice is cancelled and nothing more is charged.</li>
          <li>You can turn renewal on again until then.</li>
        </ul>
      ) : (
        <p>We send you a renewal invoice before {end}. Nothing is charged until you pay it.</p>
      )}
      {error !== null && <Alert tone="danger">{error}</Alert>}
    </Modal>
  );
}
