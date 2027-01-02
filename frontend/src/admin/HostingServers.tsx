import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, Modal, TextField } from '../components';
import { ServerIcon } from '../components/icons';
import { formatDay, formatWhen } from '../lib/activity';
import { fetchHostingServers, moveHostingServer, saveHostingServer, type HostingServer, type HostingServers, type StaffSession } from './adminApi';
import { hostingFailure } from './hostingFailure';
import { ConfirmForm } from './HostingPlans';
import { isStepUpCode, STEP_UP_CODE_MISSING, StepUpCodeField } from './StepUpCode';

const STATES: Record<string, { label: string; tone: 'neutral' | 'success' | 'warning'; action: string; explain: string }> = {
  open: { label: 'Open', tone: 'success', action: 'Open', explain: 'New hosting accounts may be placed on this server while it has room.' },
  full: { label: 'Full', tone: 'warning', action: 'Mark as full', explain: 'No new accounts. Accounts already on the server are not touched.' },
  draining: { label: 'No new accounts', tone: 'neutral', action: 'Stop new accounts', explain: 'No new accounts. Accounts already on the server are not touched.' },
  off: { label: 'Off', tone: 'neutral', action: 'Turn off', explain: 'No new accounts, and we stop checking the server. This does not shut the server down.' },
};

const PROBLEMS: Record<string, string> = {
  unreachable: 'The server did not answer the last check.',
  refused: 'The server refused our key at the last check.',
  bad_answer: 'The server gave an answer we could not use at the last check.',
  no_token: 'This server has no API token yet. Enter one under API providers, Server providers.',
  no_disk_size: 'Set the disk space for accounts under Edit, so the server can be checked.',
};

/**
 * Hosting servers (THREAT-MODEL-HOSTING.md HO-2 to HO-4): the pool new hosting
 * accounts are placed on, with limits and the last reading. Text only.
 */
export function HostingServersPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const [data, setData] = useState<HostingServers | 'loading' | 'failed'>('loading');
  const [version, setVersion] = useState(0);
  const [editing, setEditing] = useState<HostingServer | 'new' | null>(null);
  const [moving, setMoving] = useState<{ server: HostingServer; to: string } | null>(null);

  useEffect(() => {
    let live = true;
    void fetchHostingServers(fetchImpl).then((result) => {
      if (live) setData(result.kind === 'ok' ? result.data : 'failed');
    });
    return () => {
      live = false;
    };
  }, [fetchImpl, version]);

  if (data === 'loading') return <Card title="Hosting servers" icon={<ServerIcon />}>Loading hosting servers…</Card>;
  if (data === 'failed') return <Card title="Hosting servers" icon={<ServerIcon />}><Alert tone="danger">The hosting servers could not be loaded. Refresh to try again.</Alert></Card>;

  const done = () => {
    setEditing(null);
    setMoving(null);
    setVersion((v) => v + 1);
  };

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Hosting servers</h1>
          <p className="pc-muted">The servers web hosting accounts live on. Each is checked about every 10 minutes. A new account goes to the open server with the lowest disk use.</p>
        </div>
        <Button onClick={() => setEditing('new')} aria-haspopup="dialog" disabled={data.hostSuffix === ''}>
          Add a server
        </Button>
      </div>
      {data.simulated && <Alert tone="info">This is a test site. Servers here are simulated: nothing is called, and the readings are made up.</Alert>}
      {!data.simulated && data.hostSuffix === '' && <Alert tone="warning">No server address ending is set for this site, so no server can be added.</Alert>}
      {data.servers.length === 0 ? (
        <Card title="No servers yet" icon={<ServerIcon />}>
          <p>Add a server to give hosting plans somewhere to run.</p>
        </Card>
      ) : (
        data.servers.map((server) => <ServerCard key={server.id} server={server} simulated={data.simulated} onEdit={() => setEditing(server)} onMove={(to) => setMoving({ server, to })} />)
      )}
      <Modal
        open={editing !== null}
        title={editing === 'new' || editing === null ? 'Add a hosting server' : `Edit ${editing.name}`}
        description={editing === 'new' ? 'It takes no accounts until it has been checked and you open it.' : 'The server address cannot be changed.'}
        onClose={() => setEditing(null)}
      >
        {editing !== null && (
          <ServerForm server={editing === 'new' ? null : editing} suffix={data.hostSuffix} session={session} fetchImpl={fetchImpl} onCancel={() => setEditing(null)} onSaved={done} />
        )}
      </Modal>
      <Modal open={moving !== null} title={moving === null ? '' : `${STATES[moving.to]?.action ?? 'Change'}: ${moving.server.name}`} description={moving === null ? '' : STATES[moving.to]?.explain} onClose={() => setMoving(null)}>
        {moving !== null && (
          <ConfirmForm
            label={STATES[moving.to]?.action ?? 'Change'}
            onCancel={() => setMoving(null)}
            onSaved={done}
            send={(code) => moveHostingServer(session.csrfToken, { id: moving.server.id, state: moving.to, code }, fetchImpl)}
          />
        )}
      </Modal>
    </>
  );
}

const daysUntil = (day: string): number => (Date.parse(`${day}T00:00:00Z`) - Date.now()) / 86_400_000;

function ServerCard({ server, simulated, onEdit, onMove }: { server: HostingServer; simulated: boolean; onEdit: () => void; onMove: (to: string) => void }) {
  const state = STATES[server.state] ?? { label: server.state, tone: 'neutral' as const };
  return (
    <Card title={server.name} icon={<ServerIcon />}>
      <p>
        <Badge tone={state.tone}>{state.label}</Badge> {server.state === 'open' && !server.hasRoom && <Badge tone="warning">Cannot take new accounts now</Badge>}{' '}
        <span className="pc-muted">{server.hostName}</span>
      </p>
      <dl className="pc-facts">
        <div>
          <dt>Accounts</dt>
          <dd>{server.accounts === null ? 'Not checked yet' : `${server.accounts} of ${server.maxAccounts}`}</dd>
        </div>
        <div>
          <dt>Disk used</dt>
          <dd>
            {server.diskPercent === null ? 'Not checked yet' : `${server.diskPercent}% (limit ${server.maxDiskPercent}%)`}
            {server.diskGb === null ? ' · disk space for accounts not set' : ` of ${server.diskGb} GB for accounts`}
          </dd>
        </div>
        <div>
          <dt>Packages</dt>
          <dd>{server.packages.length === 0 ? 'None found' : server.packages.join(', ')}</dd>
        </div>
        <div>
          <dt>Last good check</dt>
          <dd>
            {server.readAt === null ? 'Never' : formatWhen(server.readAt)} {server.readAt !== null && !server.readingFresh && <Badge tone="warning">Too old</Badge>}
          </dd>
        </div>
        {!simulated && (
          <div>
            <dt>API token</dt>
            <dd>
              {server.tokenExpiresOn === null ? 'Not entered yet' : `Runs out on ${formatDay(server.tokenExpiresOn)}`} {server.tokenExpiresOn !== null && daysUntil(server.tokenExpiresOn) <= 30 && <Badge tone="warning">Replace it</Badge>}
            </dd>
          </div>
        )}
      </dl>
      {server.lastCode !== null && <Alert tone="warning">{PROBLEMS[server.lastCode] ?? 'The last check failed.'}</Alert>}
      <div className="pc-row">
        <Button variant="secondary" onClick={onEdit} aria-haspopup="dialog" aria-label={`Edit ${server.name}`}>
          Edit
        </Button>
        {Object.entries(STATES)
          .filter(([to]) => to !== server.state)
          .map(([to, s]) => (
            <Button key={to} variant="secondary" onClick={() => onMove(to)} aria-haspopup="dialog" aria-label={`${s.action}: ${server.name}`} disabled={to === 'open' && !server.readingFresh}>
              {s.action}
            </Button>
          ))}
      </div>
    </Card>
  );
}

const whole = (text: string, min: number, max: number): number | null => {
  const value = /^\d{1,5}$/.test(text.trim()) ? Number(text.trim()) : null;
  return value !== null && value >= min && value <= max ? value : null;
};

function ServerForm({
  server,
  suffix,
  session,
  fetchImpl,
  onCancel,
  onSaved,
}: {
  server: HostingServer | null;
  suffix: string;
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onSaved: () => void;
}) {
  const [name, setName] = useState(server?.name ?? '');
  const [host, setHost] = useState('');
  const [accounts, setAccounts] = useState(String(server?.maxAccounts ?? 200));
  const [disk, setDisk] = useState(String(server?.maxDiskPercent ?? 80));
  const [space, setSpace] = useState(server?.diskGb === null || server?.diskGb === undefined ? '' : String(server.diskGb));
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    const maxAccounts = whole(accounts, 1, 5000);
    const maxDisk = whole(disk, 10, 95);
    const diskGb = whole(space, 10, 60000);
    const hostName = host.trim().toLowerCase();
    if (name.trim() === '') return setError('Enter a name for the server.');
    if (server === null && !hostName.endsWith(`.${suffix}`)) return setError(`The server address must end in .${suffix}`);
    if (maxAccounts === null) return setError('Enter the most accounts, from 1 to 5000.');
    if (maxDisk === null) return setError('Enter the most disk use, from 10 to 95 per cent.');
    if (diskGb === null) return setError('Enter the disk space for accounts, from 10 to 60000 GB.');
    if (!isStepUpCode(code)) return setError(STEP_UP_CODE_MISSING);
    setSaving(true);
    setError(null);
    const result = await saveHostingServer(
      session.csrfToken,
      { id: server?.id ?? null, name: name.trim(), ...(server === null ? { host_name: hostName } : {}), max_accounts: maxAccounts, max_disk_percent: maxDisk, disk_gb: diskGb, code },
      fetchImpl,
    );
    setSaving(false);
    setCode('');
    if (result.kind === 'ok') onSaved();
    else setError(hostingFailure(result));
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label="Hosting server">
      <fieldset className="pc-form-section">
        <legend>Server</legend>
        <TextField label="Name" hint="For staff only, for example Web 1." maxLength={40} value={name} onChange={(e) => setName(e.target.value)} />
        {server === null && (
          <TextField label="Server address" hint={`Must end in .${suffix}`} maxLength={190} autoComplete="off" spellCheck={false} value={host} onChange={(e) => setHost(e.target.value)} />
        )}
      </fieldset>
      <fieldset className="pc-form-section">
        <legend>Limits for new accounts</legend>
        <div className="pc-form-grid">
          <TextField label="Most accounts" inputMode="numeric" value={accounts} onChange={(e) => setAccounts(e.target.value)} />
          <TextField label="Most disk use (%)" inputMode="numeric" value={disk} onChange={(e) => setDisk(e.target.value)} />
          <TextField
            label="Disk space for accounts (GB)"
            hint="The server's disk less about 20 GB for the system and backups, for example 140 on a 160 GB server. Disk use is the accounts' own use against this."
            inputMode="numeric"
            value={space}
            onChange={(e) => setSpace(e.target.value)}
          />
        </div>
      </fieldset>
      <fieldset className="pc-form-section">
        <legend>Confirm</legend>
        <StepUpCodeField value={code} onChange={setCode} />
      </fieldset>
      {error && <Alert tone="danger">{error}</Alert>}
      <div className="pc-modal__actions">
        <Button variant="secondary" onClick={onCancel}>
          Cancel
        </Button>
        <Button type="submit" loading={saving}>
          Save server
        </Button>
      </div>
    </form>
  );
}
