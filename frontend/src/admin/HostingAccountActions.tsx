import { useId, useState } from 'react';
import { Modal } from '../components';
import { formatWhen } from '../lib/activity';
import { giveHostingDays, keepHosting, liftHostingStop, stopHosting, type HostingAccount, type StaffSession } from './adminApi';
import { ConfirmForm } from './HostingPlans';

/** HO-54, HO-70: the fixed reasons; the customer's email says the same in full. */
export const STOP_CAUSES: Record<string, string> = {
  phishing: 'Phishing',
  malware: 'Harmful software',
  spam: 'Sending spam',
  content: 'Content our rules do not allow',
  security: 'Somebody else seems to have got in',
  overload: 'Uses too much of the server',
  asked: 'We were asked to stop it',
  other: 'Another reason',
};

const MAX_DAYS = 14;
const DAY = 86_400_000;

export type HostingAction = { kind: 'stop' | 'lift' | 'days' | 'keep' | 'release'; account: HostingAccount };

const TITLES = { stop: 'Stop this hosting', lift: 'Lift the stop', days: 'Give more time to pay', keep: 'Keep the files', release: 'Stop keeping the files' } as const;

const after = (iso: string, days: number): string => formatWhen(new Date(new Date(iso).getTime() + days * DAY).toISOString());

/** Stopping an account, lifting that, giving a late customer more time, and keeping the files of ended hosting (HO-84). The server checks the role, the code and the state again. */
export function HostingActionDialog({ action, session, fetchImpl, onClose }: { action: HostingAction | null; session: StaffSession; fetchImpl?: typeof fetch | undefined; onClose: (saved: boolean) => void }) {
  return (
    <Modal open={action !== null} title={action === null ? '' : TITLES[action.kind]} description={action?.account.domain ?? ''} onClose={() => onClose(false)}>
      {action !== null && <ActionForm key={`${action.kind}-${action.account.id}`} action={action} session={session} fetchImpl={fetchImpl} onClose={onClose} />}
    </Modal>
  );
}

function ActionForm({ action, session, fetchImpl, onClose }: { action: HostingAction; session: StaffSession; fetchImpl?: typeof fetch | undefined; onClose: (saved: boolean) => void }) {
  const { kind, account } = action;
  const [cause, setCause] = useState('');
  const [days, setDays] = useState('7');
  const [note, setNote] = useState('');
  const [causeId, daysId, noteId] = [useId(), useId(), useId()];
  const more = Number(days);

  const missing = kind === 'stop' && cause === '' ? 'Choose a reason.' : note.trim() === '' ? 'Write a note, so a colleague can see why.' : null;

  return (
    <ConfirmForm
      danger={kind === 'stop'}
      label={kind === 'stop' ? 'Stop hosting' : kind === 'lift' ? 'Lift the stop' : kind === 'keep' ? 'Keep the files' : kind === 'release' ? 'Stop keeping' : `Give ${more} more ${more === 1 ? 'day' : 'days'}`}
      problem={missing}
      onCancel={() => onClose(false)}
      onSaved={() => onClose(true)}
      send={(code) => {
        const base = { service_id: account.id, note: note.trim(), code };
        if (kind === 'stop') return stopHosting(session.csrfToken, { ...base, cause }, fetchImpl);
        if (kind === 'lift') return liftHostingStop(session.csrfToken, base, fetchImpl);
        if (kind === 'keep' || kind === 'release') return keepHosting(session.csrfToken, kind === 'keep', base, fetchImpl);
        return giveHostingDays(session.csrfToken, { ...base, days: more }, fetchImpl);
      }}
    >
      {kind === 'stop' && (
        <>
          <p>The website and mailboxes stop working within about a minute, at any time of day. Nothing is deleted. The customer gets an email with the reason you choose and how to object.</p>
          <div className="pc-field">
            <label className="pc-field__label" htmlFor={causeId}>
              Reason the customer is told
            </label>
            <select id={causeId} className="pc-input" value={cause} onChange={(e) => setCause(e.target.value)}>
              <option value="">Choose a reason</option>
              {Object.entries(STOP_CAUSES).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </select>
          </div>
        </>
      )}
      {kind === 'lift' && (
        <p>{account.state === 'terminated' ? 'This hosting has ended, so nothing is switched on. While its files are kept, the customer can then pay to get it back.' : account.stopReasons.includes('billing') ? 'The renewal is not paid either, so the hosting stays suspended until it is.' : 'The website and mailboxes come back within a few minutes, and the customer is told by email.'}</p>
      )}
      {kind === 'keep' && <p>The files of this ended hosting are not deleted until somebody lifts this. Use it for a dispute, a request from an authority, or a customer you are helping. The customer is not told.</p>}
      {kind === 'release' && account.closure !== null && (
        <p>
          The files were to be kept until {formatWhen(account.closure.keptUntil)}. {account.closure.noticedAt === null ? 'The customer first gets a last warning, at least 3 days before anything can be deleted.' : 'The customer has had the last warning.'}
        </p>
      )}
      {kind === 'days' && (
        <>
          <p>This can be done once for each paid period. The invoice stays the same. The customer is told by email.</p>
          <div className="pc-field">
            <label className="pc-field__label" htmlFor={daysId}>
              More days
            </label>
            <select id={daysId} className="pc-input" value={days} onChange={(e) => setDays(e.target.value)}>
              {Array.from({ length: MAX_DAYS }, (_, i) => String(i + 1)).map((d) => (
                <option key={d} value={d}>
                  {d}
                </option>
              ))}
            </select>
            {account.paidUntil !== null && (
              <span className="pc-field__hint">
                Suspended if unpaid from {after(account.paidUntil, 3 + more)}. Ends {after(account.paidUntil, 30 + more)}.
              </span>
            )}
          </div>
        </>
      )}
      <div className="pc-field">
        <label className="pc-field__label" htmlFor={noteId}>
          Note for staff
        </label>
        <textarea id={noteId} className="pc-input" rows={3} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />
        <span className="pc-field__hint">The customer never sees this. For example, the report number or who agreed.</span>
      </div>
    </ConfirmForm>
  );
}
