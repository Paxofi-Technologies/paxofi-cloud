import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, Modal, TextField } from '../components';
import type { Tone } from '../components/Badge';
import { GlobeIcon } from '../components/icons';
import { formatWhen } from '../lib/activity';
import { TransferInDialog } from './TransferInDialog';
import { addOutside, checkOutside, fetchOutside, removeOutside, type OutsideDomain, type OutsideDomains as Data, type OutsideResult } from '../lib/outsideDomains';

export interface OutsideDomainsProps {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  canManage: boolean;
  /** Whether this person may place orders, which a transfer to us is. */
  canOrder?: boolean;
  onBilling?: (() => void) | undefined;
  onRecords: (domain: { id: string; name: string }) => void;
  /** Polling interval while a TXT record is being read; tests shorten it. */
  pollMs?: number;
}

/** How many times the page asks for the result before the customer has to press the button again. */
const MAX_POLLS = 30;

function describe(d: OutsideDomain): { tone: Tone; badge: string; note: string } {
  switch (d.state) {
    case 'waiting':
      return { tone: 'neutral', badge: 'Not confirmed yet', note: 'Add the record below where its DNS is managed today, then check it here.' };
    case 'checking':
      return { tone: 'info', badge: 'Checking…', note: 'We are reading the record. This takes a few seconds.' };
    case 'record_missing':
      return { tone: 'warning', badge: 'Record not found', note: 'A new record can take up to an hour to show. Check the name and value, then try again.' };
    case 'no_answer':
      return { tone: 'warning', badge: "Couldn't check", note: 'The check did not get an answer. Please try again in a minute.' };
    case 'held_here':
      return { tone: 'warning', badge: 'Cannot be added', note: 'We cannot manage the DNS of this domain here. Please contact support if it is yours.' };
    case 'suspended':
      return { tone: 'danger', badge: 'Suspended', note: 'Its DNS is switched off. Please contact support.' };
    case 'registered_here':
      return { tone: 'info', badge: 'Now registered with us', note: 'If it is in your list above, its records move there in a few minutes. Choose “Manage it here” there to change them.' };
    case 'verified':
      if (d.usesOurs === true) return { tone: 'success', badge: 'Managed here', note: 'Uses PaxofiCloud name servers.' };
      return {
        tone: 'warning',
        badge: 'Change its name servers',
        note: d.usesOurs === null ? 'Add its records here first, then change its name servers.' : 'It does not use PaxofiCloud name servers yet, so the records here are not in use.',
      };
  }
}

/** Domains registered with another company whose DNS the customer keeps here (THREAT-MODEL-PROVISIONING.md §4.51). */
export function OutsideDomains({ csrfToken, fetchImpl, canManage, canOrder = false, onBilling, onRecords, pollMs = 3000 }: OutsideDomainsProps) {
  const [data, setData] = useState<Data | null>(null);
  const [polls, setPolls] = useState(0);
  const [adding, setAdding] = useState(false);
  const [name, setName] = useState('');
  const [transferring, setTransferring] = useState(false);
  const [ordered, setOrdered] = useState<string | null>(null);
  const [removing, setRemoving] = useState<OutsideDomain | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    void fetchOutside(fetchImpl).then((next) => {
      if (active) setData(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  const checking = data?.domains.some((d) => d.state === 'checking') === true;
  useEffect(() => {
    if (!checking || polls >= MAX_POLLS) return;
    let active = true;
    const timer = setTimeout(() => {
      void fetchOutside(fetchImpl).then((next) => {
        if (!active) return;
        if (next) setData(next);
        setPolls((n) => n + 1);
      });
    }, pollMs);
    return () => {
      active = false;
      clearTimeout(timer);
    };
  }, [checking, polls, pollMs, fetchImpl]);

  // Switched off and nothing added: the page is as it was.
  if (data === null || (!data.canAdd && data.domains.length === 0)) return null;
  const mayAdd = canManage && data.canAdd;

  async function run(key: string, call: () => Promise<OutsideResult>): Promise<boolean> {
    setBusy(key);
    setError(null);
    const result = await call();
    setBusy(null);
    if (result.kind === 'error') {
      setError(result.message);
      return false;
    }
    setPolls(0);
    setData(result.data);
    return true;
  }

  async function add(event: FormEvent) {
    event.preventDefault();
    if (name.trim() === '') {
      setError('Enter a domain name, such as example.com.');
      return;
    }
    if (await run('add', () => addOutside(name.trim(), csrfToken, fetchImpl))) {
      setAdding(false);
      setName('');
    }
  }

  async function remove(domain: OutsideDomain) {
    if (await run('remove', () => removeOutside(domain.id, csrfToken, fetchImpl))) setRemoving(null);
  }

  const inDialog = adding || removing !== null;

  return (
    <section className="pc-stack" aria-labelledby="outside-domains">
      <div className="pc-page-header">
        <div>
          <h2 id="outside-domains">Domains registered elsewhere</h2>
          <p className="pc-muted">Keep a domain with the company you bought it from and manage its DNS records here, free, for up to {data.limit} domains.</p>
        </div>
        {mayAdd && (
          <Button
            variant="secondary"
            disabled={data.domains.length >= data.limit}
            onClick={() => {
              setError(null);
              setAdding(true);
            }}
          >
            Add a domain
          </Button>
        )}
      </div>
      {ordered && (
        <Alert
          tone="success"
          action={
            onBilling && (
              <Button size="sm" onClick={onBilling}>
                Go to Billing
              </Button>
            )
          }
        >
          {ordered}
        </Alert>
      )}
      {error && !inDialog && <Alert tone="danger">{error}</Alert>}
      {data.domains.length > 0 && (
        <div className="pc-records pc-records--lines">
          {data.domains.map((d) => {
            const now = describe(d);
            const proven = d.state === 'verified';
            const unproven = ['waiting', 'checking', 'record_missing', 'no_answer', 'held_here'].includes(d.state);
            const check = canManage && ((unproven && d.state !== 'checking' && data.canAdd) || (proven && d.usesOurs !== true));
            return (
              <Card
                key={d.id}
                as="article"
                className="pc-record pc-record--line"
                icon={<GlobeIcon />}
                title={d.name}
                subtitle={now.note}
                actions={
                  <>
                    <Badge tone={now.tone}>{now.badge}</Badge>
                    {check && (
                      <Button size="sm" variant="ghost" aria-label={`Check ${d.name} now`} loading={busy === d.id} disabled={busy !== null} onClick={() => void run(d.id, () => checkOutside(d.id, csrfToken, fetchImpl))}>
                        Check now
                      </Button>
                    )}
                    {canManage && d.state !== 'suspended' && (
                      <Button
                        size="sm"
                        variant="ghost"
                        aria-label={`Remove ${d.name}`}
                        disabled={busy !== null}
                        onClick={() => {
                          setError(null);
                          setRemoving(d);
                        }}
                      >
                        Remove
                      </Button>
                    )}
                    {!unproven && (
                      <Button size="sm" variant="secondary" aria-label={`DNS records for ${d.name}`} onClick={() => onRecords({ id: d.id, name: d.name })}>
                        DNS records
                      </Button>
                    )}
                  </>
                }
              >
                {unproven && d.state !== 'held_here' && (
                  <div className="pc-stack pc-stack--sm">
                    <dl className="pc-facts">
                      <div>
                        <dt>Type</dt>
                        <dd>TXT</dd>
                      </div>
                      <div>
                        <dt>Name</dt>
                        <dd>{d.recordName}</dd>
                      </div>
                      <div>
                        <dt>Value</dt>
                        <dd>{d.recordValue}</dd>
                      </div>
                    </dl>
                    <p className="pc-small pc-muted">Some companies add the domain to the name by themselves. If yours does, enter only _paxoficloud as the name.</p>
                  </div>
                )}
                {proven && d.usesOurs !== true && (
                  <div className="pc-stack pc-stack--sm">
                    <ol className="pc-small">
                      <li>Choose DNS records and add every record the domain uses today, so its website and email keep working.</li>
                      <li>At the company you bought the domain from, replace its name servers with: {data.nameServers.join(', ')}.</li>
                      <li>Wait. The change can take up to 48 hours to reach everyone.</li>
                    </ol>
                    {d.removedAfter && <p className="pc-small pc-muted">If it does not use our name servers by {formatWhen(d.removedAfter)}, we remove it and its records from here.</p>}
                  </div>
                )}
              </Card>
            );
          })}
        </div>
      )}

      <Modal open={adding} title="Add a domain registered elsewhere" description="You stay with the company you bought it from. Only its DNS moves here." onClose={() => busy === null && setAdding(false)}>
        <form className="pc-stack" onSubmit={(e) => void add(e)}>
          <TextField label="Domain name" hint="For example example.com" value={name} onChange={(e) => setName(e.target.value)} autoCapitalize="none" autoComplete="off" spellCheck={false} maxLength={254} />
          <p className="pc-small pc-muted">
            Do you only need to add one record, such as a Google Search Console code? Add it where the domain&apos;s DNS is managed today. You do not need to add the domain here.
          </p>
          {canOrder && data.canTransfer && (
            <Alert
              tone="info"
              title="Or bring the whole domain to us"
              action={
                <Button
                  type="button"
                  size="sm"
                  disabled={busy !== null}
                  onClick={() => {
                    setAdding(false);
                    setOrdered(null);
                    setTransferring(true);
                  }}
                >
                  Transfer now
                </Button>
              }
            >
              Transfer it to PaxofiCloud and keep its renewal, billing and DNS in one place. The transfer adds one more year to the domain.
            </Alert>
          )}
          {error && adding && <Alert tone="danger">{error}</Alert>}
          <div className="pc-modal__actions">
            <Button variant="secondary" onClick={() => setAdding(false)} disabled={busy !== null}>
              Cancel
            </Button>
            <Button type="submit" loading={busy === 'add'}>
              Add domain
            </Button>
          </div>
        </form>
      </Modal>
      <TransferInDialog
        open={transferring}
        csrfToken={csrfToken}
        fetchImpl={fetchImpl}
        startWith={name.trim()}
        onClose={() => setTransferring(false)}
        onPlaced={(domain, invoice) => {
          setTransferring(false);
          setName('');
          setOrdered(`Your transfer of ${domain} is ordered. Pay invoice ${invoice} in Billing to start it.`);
        }}
      />
      <Modal
        open={removing !== null}
        title={`Remove ${removing?.name ?? ''}?`}
        description="Its DNS records here are deleted. If it uses our name servers, its website and email stop working until you change them at the company you bought it from."
        onClose={() => busy === null && setRemoving(null)}
      >
        {error && removing && <Alert tone="danger">{error}</Alert>}
        <div className="pc-modal__actions">
          <Button variant="secondary" onClick={() => setRemoving(null)} disabled={busy !== null}>
            Keep it
          </Button>
          <Button variant="danger" loading={busy === 'remove'} onClick={() => removing && void remove(removing)}>
            Remove domain
          </Button>
        </div>
      </Modal>
    </section>
  );
}
