import { useEffect, useState, type ReactNode } from 'react';
import { Alert, Badge, Button, Card, TextField } from '../components';
import { GlobeIcon } from '../components/icons';
import { fetchMyDomains, type OwnedDomain } from '../lib/myDomains';
import { nameServerChangeOpen, nameServerProblem } from '../lib/nameServers';
import { changesClosed, renewalState } from '../lib/renewal';
import { DnsDialog } from './DnsDialog';
import { NameServersDialog } from './NameServersDialog';
import { OutsideDomains } from './OutsideDomains';

export interface DnsScreenProps {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  /** Whether the role may change DNS records and name servers (§6.33); the server refuses otherwise. */
  canManage: boolean;
  /** Whether two-step verification is on, so the name server step-up asks for a code up front (PV-166). */
  mfaEnabled: boolean;
  /** Opens domain search; left out when the role cannot place orders. */
  onBilling?: (() => void) | undefined;
  onFindDomains?: (() => void) | undefined;
}

/** From this many domains on, a search box is shown above, as on My domains. */
const SEARCH_FROM = 4;

/** Where visitors look for the domain's records now (PV-397). */
function place(d: OwnedDomain): { tone: 'success' | 'warning' | 'neutral'; badge: string; note: ReactNode } {
  if (nameServerChangeOpen(d.nameServers)) return { tone: 'warning', badge: 'Changing', note: 'Its name servers are being changed. This usually takes a few minutes.' };
  const problem = nameServerProblem(d.nameServers);
  if (d.nameServers.ours) return { tone: 'success', badge: 'Managed here', note: problem ?? 'Uses PaxofiCloud name servers.' };
  const hosts = d.nameServers.current;
  return { tone: 'neutral', badge: 'Managed elsewhere', note: problem ?? (hosts ? `Uses ${hosts.join(', ')}.` : 'Uses the name servers it came with.') };
}

/**
 * The customer's DNS in one place (THREAT-MODEL-PROVISIONING.md PV-399):
 * every domain, where its records are kept, and a button to manage them. The
 * records and the name server change are the same dialogs as on My domains.
 */
export function DnsScreen({ csrfToken, fetchImpl, canManage, mfaEnabled, onFindDomains, onBilling }: DnsScreenProps) {
  const [domains, setDomains] = useState<OwnedDomain[] | null>(null);
  const [failed, setFailed] = useState(false);
  const [search, setSearch] = useState('');
  const [notice, setNotice] = useState<string | null>(null);
  const [recordsFor, setRecordsFor] = useState<{ id: string; name: string } | null>(null);
  const [moving, setMoving] = useState<OwnedDomain | null>(null);

  useEffect(() => {
    let active = true;
    void fetchMyDomains(fetchImpl).then((list) => {
      if (!active) return;
      setDomains(list);
      setFailed(list === null);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  // A domain that is no longer registered to the customer has no DNS to manage.
  const held = (domains ?? []).filter((d) => renewalState(d) !== 'expired');
  const wanted = search.trim().toLowerCase();
  const listed = held.filter((d) => d.name.toLowerCase().includes(wanted));

  return (
    <div className="pc-stack">
      <div className="pc-page-header">
        <div>
          <h1>DNS</h1>
          <p className="pc-muted">DNS records decide where a domain's website, email and other services point.</p>
        </div>
      </div>

      {notice && <Alert tone="success">{notice}</Alert>}
      {failed && <Alert tone="danger">We could not load your domains. Please refresh the page.</Alert>}
      {domains === null && !failed && (
        <p className="pc-muted" role="status">
          Loading…
        </p>
      )}
      {domains !== null && held.length === 0 && (
        <Card title="No domains yet" icon={<GlobeIcon />} subtitle="Once you have a domain, you manage its DNS records here.">
          {onFindDomains && (
            <Button variant="secondary" onClick={onFindDomains}>
              Find a domain
            </Button>
          )}
        </Card>
      )}
      {held.length >= SEARCH_FROM && (
        <div className="pc-filter" role="search">
          <TextField label="Search your domains" type="search" value={search} onChange={(e) => setSearch(e.target.value)} />
          <p className="pc-small pc-muted" role="status">
            {listed.length} of {held.length} domains
          </p>
        </div>
      )}
      {listed.length > 0 && (
        <div className="pc-records pc-records--lines">
          {listed.map((d) => {
            const where = place(d);
            const mayMove = canManage && !d.nameServers.ours && d.nameServers.changeable && !nameServerChangeOpen(d.nameServers) && !changesClosed(d) && d.suspended === null;
            return (
              <Card
                key={d.id}
                as="article"
                className="pc-record pc-record--line"
                icon={<GlobeIcon />}
                title={d.name}
                subtitle={where.note}
                actions={
                  <>
                    <Badge tone={where.tone}>{where.badge}</Badge>
                    {mayMove && (
                      <Button
                        size="sm"
                        variant="ghost"
                        aria-label={`Manage the DNS of ${d.name} here`}
                        onClick={() => {
                          setNotice(null);
                          setMoving(d);
                        }}
                      >
                        Manage it here
                      </Button>
                    )}
                    <Button size="sm" variant="secondary" aria-label={`DNS records for ${d.name}`} onClick={() => setRecordsFor(d)}>
                      DNS records
                    </Button>
                  </>
                }
              />
            );
          })}
        </div>
      )}

      <OutsideDomains csrfToken={csrfToken} fetchImpl={fetchImpl} canManage={canManage} canOrder={onFindDomains !== undefined} onBilling={onBilling} onRecords={setRecordsFor} />

      <DnsDialog domain={recordsFor} csrfToken={csrfToken} canManage={canManage} fetchImpl={fetchImpl} onClose={() => setRecordsFor(null)} />
      <NameServersDialog
        domain={moving}
        toOurs
        csrfToken={csrfToken}
        mfaEnabled={mfaEnabled}
        fetchImpl={fetchImpl}
        onClose={() => setMoving(null)}
        onDone={(updated) => {
          if (updated) setDomains((list) => list?.map((d) => (d.id === updated.id ? updated : d)) ?? list);
          setNotice(`We are changing the name servers for ${moving?.name ?? 'your domain'}. Add its DNS records now, so its website and email keep working. The change can take up to 48 hours to reach everyone.`);
          setMoving(null);
        }}
      />
    </div>
  );
}
