import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, Modal, TextField } from '../components';
import type { Tone } from '../components/Badge';
import { formatWhen } from '../lib/activity';
import { describeWait, type ApiResult } from '../lib/api';
import {
  approveSwitchOn,
  cancelSwitchRequest,
  fetchOperatingSwitches,
  requestSwitchOn,
  setOrderLevel,
  turnSwitchOff,
  type OperatingSwitchChange,
  type OperatingSwitchRow,
  type OperatingSwitchesResult,
  type OrderLevel,
  type StaffSession,
} from './adminApi';
import { ORDER_LEVEL_NAMES } from './orderLevels';
import { isStepUpCode, STEP_UP_CODE_MISSING, STEP_UP_CODE_WRONG, StepUpCodeField } from './StepUpCode';

export const SWITCHES_MANAGE = 'operations.switches.manage';

const REGISTRAR_NAMES: Record<string, string> = {
  domainnameapi: 'DomainNameAPI',
  namecheap: 'Namecheap',
  dynadot: 'Dynadot',
  go54: 'go54 (Whogohost)',
  spaceship: 'Spaceship',
};

/** go54 has two settings for new orders: Nigerian extensions, and every other one (OS-15). */
function registrarName(scope: string, leveled = false): string {
  if (scope === '') return 'Everywhere';
  if (scope === 'go54-ng') return 'go54: Nigerian extensions';
  if (scope === 'go54' && leveled) return 'go54: all other extensions';
  return REGISTRAR_NAMES[scope] ?? scope;
}

const LEVEL_TONES: Record<OrderLevel, Tone> = { on: 'success', backup: 'info', off: 'neutral', paused: 'warning' };

const LEVEL_HELP: Record<OrderLevel, string> = {
  on: 'Takes new orders. If several registrars are on, the cheapest gets the order.',
  backup: 'Gets an order only when the registrar that was due to take it is down.',
  off: 'Gets no new orders, not even as a backup. Orders already paid for still complete.',
  paused: 'Gets no new orders, and paid orders not yet sent wait until the pause ends.',
};

/** Who changed something, without showing staff ids. */
function who(staffId: string | null, session: StaffSession): string {
  if (staffId === null) return '—';
  if (staffId === session.id) return 'You';
  if (staffId === 'migration') return 'Carried over at set-up';
  if (staffId === 'system') return 'PaxofiCloud';
  return 'Another staff member';
}

const HISTORY_STATES: Record<OperatingSwitchChange['state'], { label: string; tone: Tone }> = {
  open: { label: 'Waiting for approval', tone: 'warning' },
  approved: { label: 'Approved, turned on', tone: 'success' },
  cancelled: { label: 'Cancelled', tone: 'neutral' },
  expired: { label: 'Expired', tone: 'neutral' },
  done: { label: 'Turned off', tone: 'danger' },
};

/** Plain-language text for a refused switch action. */
export function switchRefusal(result: ApiResult): string {
  switch (result.kind) {
    case 'throttled':
      return `Too many attempts. Try again in ${describeWait(result.retryAfterSeconds)}.`;
    case 'invalid':
      return 'Write a short reason (up to 500 characters, one line).';
    case 'rejected':
      switch (result.code) {
        case 'step_up_required':
          return STEP_UP_CODE_WRONG;
        case 'second_person_required':
          return 'You asked for this, so a different staff member must approve it.';
        case 'not_requester':
          return 'Only the person who asked can withdraw this request.';
        case 'already_on':
          return 'This switch is already on.';
        case 'already_off':
          return 'This switch is already off.';
        case 'already_set':
          return 'This registrar already has that setting.';
        case 'request_pending':
          return 'Someone has already asked for a change here. Approve or wait for that request instead.';
        case 'request_expired':
          return 'This request is more than 24 hours old and has expired. Ask again if it is still needed.';
        case 'request_not_found':
          return 'This request is no longer waiting: it was approved, cancelled or cancelled by a turn-off.';
        case 'switch_unavailable':
          return 'This registrar is not ready for this yet, so the switch cannot be turned on.';
        case 'switch_not_ready':
          return 'First add the emails that belong to Paxofi or are shared, on the Existing domains page. Then ask again.';
        case 'permission_denied':
          return 'Your roles do not include changing switches.';
        default:
          return 'Something went wrong. Please try again.';
      }
    default:
      return 'We could not reach PaxofiCloud. Check your connection and try again.';
  }
}

type Action =
  | { kind: 'request'; row: OperatingSwitchRow }
  | { kind: 'approve'; row: OperatingSwitchRow }
  | { kind: 'cancel'; row: OperatingSwitchRow }
  | { kind: 'off'; row: OperatingSwitchRow }
  | { kind: 'level'; row: OperatingSwitchRow };

const ACTION_TEXT: Record<
  Action['kind'],
  {
    title: string;
    description: string;
    button: string;
    danger: boolean;
    reason: boolean;
  }
> = {
  request: {
    title: 'Ask to turn on',
    description: 'Nothing changes yet. A different staff member who can change switches must approve within 24 hours.',
    button: 'Ask to turn on',
    danger: false,
    reason: true,
  },
  approve: {
    title: 'Approve and turn on',
    description: 'The switch is on as soon as you approve. Every staff member who can change switches is emailed.',
    button: 'Approve and turn on',
    danger: false,
    reason: false,
  },
  cancel: {
    title: 'Withdraw your request',
    description: 'The switch stays off.',
    button: 'Withdraw request',
    danger: true,
    reason: false,
  },
  off: {
    title: 'Turn off now',
    description: 'Takes effect within 30 seconds. Work already sent to a registrar is not recalled; new work waits until the switch is on again.',
    button: 'Turn off now',
    danger: true,
    reason: true,
  },
  level: {
    title: 'Change new domain orders',
    description: 'Domains customers already own are not affected.',
    button: 'Save setting',
    danger: false,
    reason: true,
  },
};

/** Approving or withdrawing a setting change reads differently from an on/off switch. */
function actionText(action: Action) {
  const text = ACTION_TEXT[action.kind];
  const level = action.row.request?.level;
  if (action.kind === 'approve' && level) {
    const name = ORDER_LEVEL_NAMES[level];
    return { ...text, title: `Approve and set to ${name}`, description: 'It applies as soon as you approve. Every staff member who can change switches is emailed.', button: `Approve and set to ${name}` };
  }
  if (action.kind === 'cancel' && level) return { ...text, description: 'The setting stays as it is.' };
  return text;
}

/**
 * Operating switches (THREAT-MODEL-OPERATING-SWITCHES.md). Every switch in the
 * catalogue appears here, built from the server's list, so a new switch shows
 * up without a change to this page (OS-1). Turning on takes two people; turning
 * off takes one; both need a fresh code.
 */
export function SwitchesPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const [result, setResult] = useState<OperatingSwitchesResult | 'loading'>('loading');
  const [reload, setReload] = useState(0);
  const [action, setAction] = useState<Action | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const canManage = session.permissions.includes(SWITCHES_MANAGE);

  useEffect(() => {
    let active = true;
    void fetchOperatingSwitches(fetchImpl).then((next) => {
      if (active) setResult(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, reload]);

  const groups: Array<{
    key: string;
    label: string;
    help: string;
    rows: OperatingSwitchRow[];
  }> = [];
  if (result !== 'loading' && result.kind === 'loaded') {
    for (const row of result.switches) {
      const group = groups.find((g) => g.key === row.switch);
      if (group) group.rows.push(row);
      else
        groups.push({
          key: row.switch,
          label: row.label,
          help: row.help,
          rows: [row],
        });
    }
  }
  const labels: Record<string, string> = Object.fromEntries(groups.map((g) => [g.key, g.label]));

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Switches</h1>
          <p className="pc-muted">
            Turn selling and registrar work on or off without a deploy. Turning a switch <strong>on</strong> needs two people: one asks, a different person approves within 24
            hours. Turning a switch <strong>off</strong> takes one person and works within 30 seconds. Every change asks for your code and is emailed to everyone who can change
            switches. New domain orders have four settings instead: a stricter one takes one person, a less strict one needs two.
          </p>
          <p className="pc-muted pc-small">
            Registrar writes and DNS writes also have a launch setting that is changed only by a deploy. While that setting is off, nothing is sent to a registrar or to our name
            servers, even when a switch here is on. It is set once, at launch, and stays as the emergency stop.
          </p>
        </div>
      </div>
      {notice && <Alert tone="success">{notice}</Alert>}
      {result === 'loading' && <p className="pc-muted">Loading switches…</p>}
      {result !== 'loading' && result.kind === 'forbidden' && <Alert tone="danger">Your roles do not include the switches page.</Alert>}
      {result !== 'loading' && result.kind === 'failed' && <Alert tone="danger">The switches could not be loaded. Try again shortly.</Alert>}
      {result !== 'loading' && result.kind === 'loaded' && (
        <>
          {!canManage && <Alert tone="info">You can see the switches but not change them. Ask a Security Admin.</Alert>}
          {groups.map((group) => (
            <Card key={group.key} title={group.label}>
              <p className="pc-muted pc-small">{group.help}</p>
              <div className="pc-table-scroll">
                <table className="pc-table">
                  <caption className="pc-visually-hidden">{group.label}</caption>
                  <thead>
                    <tr>
                      <th scope="col">{group.rows[0]?.perRegistrar ? 'Registrar' : 'Applies to'}</th>
                      <th scope="col">State</th>
                      <th scope="col">Last change</th>
                      {canManage && <th scope="col">Action</th>}
                    </tr>
                  </thead>
                  <tbody>
                    {group.rows.map((row) => (
                      <SwitchRow key={`${row.switch}:${row.scope}`} row={row} session={session} canManage={canManage} onAction={setAction} />
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          ))}
          <Card title="Recent changes">
            {result.history.length === 0 && <p className="pc-muted">No changes yet.</p>}
            {result.history.length > 0 && (
              <div className="pc-table-scroll">
                <table className="pc-table">
                  <caption className="pc-visually-hidden">Recent switch changes, newest first</caption>
                  <thead>
                    <tr>
                      <th scope="col">Switch</th>
                      <th scope="col">Asked</th>
                      <th scope="col">Reason</th>
                      <th scope="col">Outcome</th>
                    </tr>
                  </thead>
                  <tbody>
                    {result.history.map((h) => (
                      <tr key={h.id}>
                        <td>
                          <span className="pc-table__primary">{labels[h.switch] ?? h.switch}</span>
                          {h.scope !== '' && (
                            <>
                              <br />
                              <span className="pc-small pc-muted">{registrarName(h.scope, h.level !== null)}</span>
                            </>
                          )}
                        </td>
                        <td>
                          {h.level ? `Set to ${ORDER_LEVEL_NAMES[h.level]}` : h.action === 'turn_on' ? 'Turn on' : 'Turn off'} — {who(h.requestedBy, session)}
                          <br />
                          <span className="pc-small pc-muted">{formatWhen(h.requestedAt)}</span>
                        </td>
                        <td className="pc-small">{h.reason}</td>
                        <td>
                          {h.level && (h.state === 'done' || h.state === 'approved') ? (
                            <Badge tone={LEVEL_TONES[h.level]}>{h.state === 'done' ? 'Done' : 'Approved'}</Badge>
                          ) : (
                            <Badge tone={HISTORY_STATES[h.state].tone}>{HISTORY_STATES[h.state].label}</Badge>
                          )}
                          {h.decidedAt && h.state !== 'done' && (
                            <>
                              <br />
                              <span className="pc-small pc-muted">
                                {who(h.decidedBy, session)}, {formatWhen(h.decidedAt)}
                              </span>
                            </>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </Card>
        </>
      )}
      <Modal
        open={action !== null}
        title={action ? actionText(action).title : ''}
        description={action ? actionText(action).description : ''}
        onClose={() => setAction(null)}
      >
        {action && (
          <ActionForm
            action={action}
            session={session}
            fetchImpl={fetchImpl}
            onDone={(message) => {
              setAction(null);
              setNotice(message);
              setReload((n) => n + 1);
            }}
          />
        )}
      </Modal>
    </>
  );
}

function SwitchRow({ row, session, canManage, onAction }: { row: OperatingSwitchRow; session: StaffSession; canManage: boolean; onAction: (action: Action) => void }) {
  const mine = row.request !== null && row.request.requestedBy === session.id;
  let state: { label: string; tone: Tone };
  if (row.level) state = { label: ORDER_LEVEL_NAMES[row.level], tone: LEVEL_TONES[row.level] };
  else if (row.on) state = { label: 'On', tone: 'success' };
  else if (row.request) state = { label: 'Waiting for approval', tone: 'warning' };
  else state = { label: 'Off', tone: 'neutral' };

  return (
    <tr>
      <td>
        <span className="pc-table__primary">{registrarName(row.scope, row.level !== null)}</span>
      </td>
      <td>
        <Badge tone={state.tone}>{state.label}</Badge>
        {row.request && (
          <p className="pc-small pc-muted">
            {mine ? 'You asked' : 'Another staff member asked'}
            {row.request.level && ` for ${ORDER_LEVEL_NAMES[row.request.level]}`}: “{row.request.reason}”{row.request.expiresAt && <> Expires {formatWhen(row.request.expiresAt)}.</>}
          </p>
        )}
      </td>
      <td className="pc-small">
        {row.changedAt ? (
          <>
            {who(row.changedBy, session)}
            <br />
            <span className="pc-muted">{formatWhen(row.changedAt)}</span>
          </>
        ) : (
          'Never turned on'
        )}
      </td>
      {canManage && (
        <td>
          <div className="pc-stack">
          {row.level && (
            <Button variant="secondary" onClick={() => onAction({ kind: 'level', row })}>
              Change
            </Button>
          )}
          {row.on && !row.level && (
            <Button variant="danger" onClick={() => onAction({ kind: 'off', row })}>
              Turn off
            </Button>
          )}
          {(!row.on || row.level) && row.request && !mine && <Button onClick={() => onAction({ kind: 'approve', row })}>Approve</Button>}
          {(!row.on || row.level) && row.request && mine && (
            <span className="pc-stack">
              <span className="pc-small pc-muted">Needs a second person.</span>
              <button type="button" className="pc-link-button" onClick={() => onAction({ kind: 'cancel', row })}>
                Withdraw request
              </button>
            </span>
          )}
          {!row.on && !row.level && !row.request && (
            <Button variant="secondary" onClick={() => onAction({ kind: 'request', row })}>
              Ask to turn on
            </Button>
          )}
          </div>
        </td>
      )}
    </tr>
  );
}

function ActionForm({ action, session, fetchImpl, onDone }: { action: Action; session: StaffSession; fetchImpl?: typeof fetch | undefined; onDone: (message: string) => void }) {
  const text = actionText(action);
  const [level, setLevel] = useState<OrderLevel | null>(null);
  const [reason, setReason] = useState('');
  const [code, setCode] = useState('');
  const [errors, setErrors] = useState<{ level?: string; reason?: string; code?: string }>({});
  const [problem, setProblem] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);
  const { row } = action;
  const where = row.scope === '' ? row.label : `${row.label} at ${registrarName(row.scope, row.level !== null)}`;
  // OS-16: a looser setting needs a second person; the server decides, this only says so in advance.
  const looser = level !== null && row.level !== null && row.levels.indexOf(level) < row.levels.indexOf(row.level);

  async function submit(event: FormEvent) {
    event.preventDefault();
    const next: { level?: string; reason?: string; code?: string } = {};
    if (action.kind === 'level' && level === null) next.level = 'Choose a setting.';
    if (text.reason && reason.trim() === '') next.reason = 'Write why, so the other staff can see it.';
    if (!isStepUpCode(code)) next.code = STEP_UP_CODE_MISSING;
    setErrors(next);
    if (Object.keys(next).length > 0) return;
    setLoading(true);
    setProblem(null);
    const id = row.request?.id ?? '';
    const result =
      action.kind === 'level' && level !== null
        ? await setOrderLevel(session.csrfToken, { switch: row.switch, scope: row.scope, level, reason: reason.trim(), code }, fetchImpl)
        : action.kind === 'request'
        ? await requestSwitchOn(
            session.csrfToken,
            {
              switch: row.switch,
              scope: row.scope,
              reason: reason.trim(),
              code,
            },
            fetchImpl,
          )
        : action.kind === 'off'
          ? await turnSwitchOff(
              session.csrfToken,
              {
                switch: row.switch,
                scope: row.scope,
                reason: reason.trim(),
                code,
              },
              fetchImpl,
            )
          : action.kind === 'approve'
            ? await approveSwitchOn(session.csrfToken, { id, code }, fetchImpl)
            : await cancelSwitchRequest(session.csrfToken, { id, code }, fetchImpl);
    setLoading(false);
    setCode('');
    if (result.kind !== 'ok') {
      setProblem(switchRefusal(result));
      return;
    }
    const messages: Record<Action['kind'], string> = {
      request: `Asked to turn on ${where}. A different staff member must approve it within 24 hours.`,
      approve: `${where} is ${row.request?.level ? `now set to ${ORDER_LEVEL_NAMES[row.request.level]}` : 'on'}.`,
      cancel: `Your request for ${where} was withdrawn.`,
      off: `${where} is off.`,
      level: level === null ? '' : looser ? `Asked to set ${where} to ${ORDER_LEVEL_NAMES[level]}. A different staff member must approve it within 24 hours.` : `${where} is now set to ${ORDER_LEVEL_NAMES[level]}.`,
    };
    onDone(messages[action.kind]);
  }

  return (
    <form className="pc-stack" onSubmit={(e) => void submit(e)} noValidate>
      <p>
        <strong>{where}</strong>
      </p>
      {action.kind === 'approve' && row.request && <p className="pc-small">Reason given: “{row.request.reason}”</p>}
      {action.kind === 'level' && (
        <fieldset className="pc-form-section">
          <legend>New setting</legend>
          {row.levels
            .filter((l) => l !== row.level)
            .map((l) => (
              <div key={l} className="pc-check">
                <input id={`order-level-${l}`} type="radio" className="pc-check__input" name="order-level" value={l} checked={level === l} onChange={() => setLevel(l)} />
                <label className="pc-check__label" htmlFor={`order-level-${l}`}>
                  <strong>{ORDER_LEVEL_NAMES[l]}</strong>: {LEVEL_HELP[l]}
                </label>
              </div>
            ))}
          {errors.level && (
            <p role="alert" className="pc-field__error">
              {errors.level}
            </p>
          )}
          {level !== null && (
            <p className="pc-small pc-muted">
              {looser ? 'This needs a second person: a different staff member must approve it within 24 hours.' : 'This applies within 30 seconds. No approval is needed.'}
            </p>
          )}
        </fieldset>
      )}
      {problem && <Alert tone="danger">{problem}</Alert>}
      {text.reason && (
        <TextField label="Reason" hint="One line, seen by staff only." value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} error={errors.reason} required />
      )}
      <StepUpCodeField value={code} onChange={setCode} error={errors.code} />
      <div>
        <Button type="submit" variant={text.danger ? 'danger' : 'primary'} loading={loading}>
          {text.button}
        </Button>
      </div>
    </form>
  );
}
