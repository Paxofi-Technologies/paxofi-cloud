import { useState } from 'react';
import { Alert, Badge, Button, SettingList, SettingRow } from '../components';
import type { Tone } from '../components/Badge';
import { formatWhen } from '../lib/activity';
import type { MyHosting } from '../lib/hosting';
import { DKIM_NAME, used, type HostingSite } from '../lib/hostingSite';
import { HostingDnsPanel } from './HostingDnsPanel';

const DNS: Record<HostingSite['dns'], { tone: Tone; label: string }> = {
  here: { tone: 'success', label: 'Points here' },
  elsewhere: { tone: 'warning', label: 'Points somewhere else' },
  none: { tone: 'warning', label: 'Not set up yet' },
};
const day = (iso: string): string => new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'Africa/Lagos' }).format(new Date(iso));

function certificate(site: HostingSite): { tone: Tone; label: string; note: string | null } {
  if (site.dns !== 'here') return { tone: 'neutral', label: 'Waiting for the domain', note: null };
  if (site.certificate === 'valid') return { tone: 'success', label: 'Working', note: site.certificateExpiresAt === null ? null : `Valid until ${day(site.certificateExpiresAt)}. It is free and renews by itself.` };
  if (site.certificate === 'not_valid') return { tone: 'info', label: 'Being set up', note: 'The free certificate is usually ready within a few hours after the domain points here. Until then browsers show a warning.' };
  return { tone: 'warning', label: 'Could not be checked', note: 'The website did not answer when we last looked. We look again by ourselves.' };
}

/** How much of a limit is used. The text says the numbers; the bar only shows them. */
function Meter({ label, text, value, limit }: { label: string; text: string; value: number; limit: number | null }) {
  const part = limit === null || limit <= 0 ? null : Math.min(1, value / limit);
  return (
    <div className="pc-meter">
      <p className="pc-meter__text">
        <span>{label}</span> <strong>{text}</strong>
      </p>
      {part !== null && (
        <svg className={`pc-meter__bar${part >= 0.9 ? ' pc-meter__bar--full' : ''}`} viewBox="0 0 100 1" preserveAspectRatio="none" aria-hidden="true" focusable="false">
          <rect className="pc-meter__track" width="100" height="1" />
          <rect className="pc-meter__fill" width={Math.max(value > 0 ? 1 : 0, Math.round(part * 100))} height="1" />
        </svg>
      )}
    </div>
  );
}

export interface HostingSiteFactsProps {
  service: MyHosting;
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  /** Whether the role may change DNS records; the server refuses otherwise. */
  canPoint: boolean;
}

/** What an active hosting uses, where its domain points and its certificate (THREAT-MODEL-HOSTING.md HO-19 to HO-21, HO-38, HO-79, HO-80). */
export function HostingSiteFacts({ service, csrfToken, fetchImpl, canPoint }: HostingSiteFactsProps) {
  const [pointing, setPointing] = useState(false);
  const [done, setDone] = useState(false);
  const { usage, site, domain, dnsDomainId } = service;
  if (usage === null) return <p className="pc-small pc-muted">Usage and domain checks appear here within a few minutes.</p>;
  const cert = site === null ? null : certificate(site);
  const oursToPoint = dnsDomainId !== null && canPoint;

  return (
    <div className="pc-stack pc-stack--sm pc-dns-setup pc-hosting-facts">
      <h3>Usage</h3>
      <div className="pc-meters">
        <Meter label="Disk space" text={used(usage.diskMb, usage.diskLimitMb)} value={usage.diskMb} limit={usage.diskLimitMb} />
        <Meter label="Traffic this month" text={used(usage.bandwidthMb, usage.bandwidthLimitMb)} value={usage.bandwidthMb} limit={usage.bandwidthLimitMb} />
      </div>
      <dl className="pc-counts">
        {usage.websites !== null && (
          <div>
            <dt>Websites</dt>
            <dd>{usage.websites}</dd>
          </div>
        )}
        <div>
          <dt>Mailboxes</dt>
          <dd>{usage.mailboxes}</dd>
        </div>
        <div>
          <dt>Databases</dt>
          <dd>{usage.databases}</dd>
        </div>
      </dl>
      <p className="pc-small pc-muted">
        Last read {formatWhen(usage.readAt)}.{usage.old && ' The server has not answered since, so these numbers may be out of date.'}
      </p>
      {site !== null && cert !== null && (
        <>
          <h3>Website address</h3>
          <SettingList>
            <SettingRow label="Domain">
              <Badge tone={DNS[site.dns].tone}>{DNS[site.dns].label}</Badge>
            </SettingRow>
            <SettingRow label="Security certificate (https)" note={cert.note ?? undefined}>
              <Badge tone={cert.tone}>{cert.label}</Badge>
            </SettingRow>
          </SettingList>
          {done && <Alert tone="success">The records are saved. We check the domain again in a few minutes. It can take a few hours before everyone sees the change.</Alert>}
          {site.dns !== 'here' && !done && !pointing && (
            <>
              <p>{oursToPoint ? `Visitors to ${domain} do not reach this hosting yet. We can set the records for you, and you see every change first.` : `Visitors to ${domain} do not reach this hosting yet. Set these records where the domain’s DNS is managed:`}</p>
              {oursToPoint ? (
                <div className="pc-row">
                  <Button variant="secondary" onClick={() => setPointing(true)} aria-label={`Point ${domain} here`}>
                    Point domain here
                  </Button>
                </div>
              ) : (
                <>
                  <ul className="pc-dns-plan" aria-label={`Records to set for ${domain}`}>
                    {[domain, `www.${domain}`].map((name) => (
                      <li key={name}>
                        <strong>A</strong> {name}
                        <span className="pc-dns-value">{site.address}</span>
                      </li>
                    ))}
                  </ul>
                  <p className="pc-small pc-muted">Remove other A and AAAA records at these two names. If a service such as Cloudflare stands in front of your website, this message stays and you can ignore it.</p>
                </>
              )}
            </>
          )}
          {site.dns === 'here' && oursToPoint && !done && !pointing && (
            <div className="pc-row">
              <Button variant="secondary" onClick={() => setPointing(true)} aria-label={`Check the records of ${domain}`}>
                Check domain and email records
              </Button>
            </div>
          )}
          {!oursToPoint && site.mail !== null && (
            <details>
              <summary>Email records for {domain}</summary>
              <div className="pc-stack pc-stack--sm">
                <p>Using the mailboxes of this hosting? Set these where the domain’s DNS is managed, so that your emails reach people and are less likely to be marked as spam. If your email is with another service, leave its records as they are.</p>
                <ul className="pc-dns-plan" aria-label={`Email records for ${domain}`}>
                  <li>
                    <strong>MX</strong> {domain}
                    <span className="pc-dns-value">{domain} (priority 0)</span>
                  </li>
                  <li>
                    <strong>TXT</strong> {domain}
                    <span className="pc-dns-value">{site.mail.spf}</span>
                  </li>
                  {site.mail.dkim !== null && (
                    <li>
                      <strong>TXT</strong> {DKIM_NAME}.{domain}
                      <span className="pc-dns-value">{site.mail.dkim}</span>
                    </li>
                  )}
                </ul>
                <p className="pc-small pc-muted">A domain may have only one record that starts v=spf1. If there is one already, add {site.mail.spf.split(' ')[1]} to it instead of making a second.</p>
              </div>
            </details>
          )}
          {pointing && dnsDomainId !== null && (
            <HostingDnsPanel
              domain={{ id: dnsDomainId, name: domain }}
              csrfToken={csrfToken}
              fetchImpl={fetchImpl}
              onCancel={() => setPointing(false)}
              onDone={() => {
                setPointing(false);
                setDone(true);
              }}
            />
          )}
          {site.checkedAt !== null && <p className="pc-small pc-muted">Domain last checked {formatWhen(site.checkedAt)}.</p>}
        </>
      )}
    </div>
  );
}
