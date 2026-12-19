import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Modal, TextField } from '../components';
import { describeWait } from '../lib/api';
import type { StepUp } from '../lib/sessions';
import {
  fetchTransferOut,
  LOCK_LABELS,
  parseTransferOut,
  requestTransferCode,
  setDomainLock,
  TRANSFER_OUT_ERRORS,
  type TransferOutInfo,
} from '../lib/transferOut';

export interface TransferOutDialogProps {
  domain: { id: string; name: string } | null;
  csrfToken: string;
  mfaEnabled: boolean;
  canManage: boolean;
  fetchImpl?: typeof fetch | undefined;
  onClose: () => void;
}

type Action = 'unlock' | 'code';

const dateText = (iso: string): string => new Date(iso).toLocaleDateString('en-NG', { dateStyle: 'medium', timeZone: 'Africa/Lagos' });

/**
 * Lock, unlock and the transfer code for one domain (THREAT-MODEL-PROVISIONING.md
 * PV-273 to PV-276, PV-285). Unlocking and the code ask for the password (and
 * code) again; the transfer code is emailed to the account owner and never
 * shown here.
 */
export function TransferOutDialog({ domain, csrfToken, mfaEnabled, canManage, fetchImpl, onClose }: TransferOutDialogProps) {
  const [info, setInfo] = useState<TransferOutInfo | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);
  const [action, setAction] = useState<Action | null>(null);
  const [password, setPassword] = useState('');
  const [factor, setFactor] = useState('');
  const [needsCode, setNeedsCode] = useState(mfaEnabled);
  const [useRecovery, setUseRecovery] = useState(false);
  const [errors, setErrors] = useState<{ password?: string | undefined; factor?: string | undefined }>({});
  const [problem, setProblem] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const domainId = domain?.id ?? null;

  useEffect(() => {
    let active = true;
    if (domainId === null) return;
    void fetchTransferOut(domainId, fetchImpl).then((view) => {
      if (!active) return;
      setInfo(view);
      setLoadFailed(view === null);
    });
    return () => {
      active = false;
    };
  }, [domainId, fetchImpl]);

  function reset() {
    setInfo(null);
    setLoadFailed(false);
    setAction(null);
    setPassword('');
    setFactor('');
    setErrors({});
    setProblem(null);
    setNotice(null);
    setNeedsCode(mfaEnabled);
    setUseRecovery(false);
  }

  function close() {
    if (busy) return;
    reset();
    onClose();
  }

  function handle(result: Awaited<ReturnType<typeof setDomainLock>>, done: string) {
    if (result.kind === 'ok') {
      const updated = parseTransferOut(result.data);
      if (updated) setInfo(updated);
      setAction(null);
      setNotice(done);
      return;
    }
    if (result.kind === 'invalid') {
      const codeError = result.errors.code ?? result.errors.recovery_code;
      if (codeError === 'required') setNeedsCode(true);
      setErrors({
        password: result.errors.password === 'incorrect' ? 'That password is not right.' : result.errors.password ? 'Enter your password.' : undefined,
        factor: codeError === 'incorrect' ? 'That code is not right.' : codeError ? 'Enter the code from your app.' : undefined,
      });
      return;
    }
    if (result.kind === 'throttled') setProblem(`Too many attempts. Please try again in ${describeWait(result.retryAfterSeconds)}.`);
    else if (result.kind === 'rejected') {
      if (result.code === 'not_signed_in' || result.code === 'csrf_token_invalid') setProblem('Your session has ended. Please sign in again.');
      else setProblem(TRANSFER_OUT_ERRORS[result.code] ?? 'We could not do that. Please try again.');
    } else setProblem('We could not reach PaxofiCloud. Check your connection and try again.');
  }

  async function lock() {
    if (!info) return;
    setBusy(true);
    setProblem(null);
    setNotice(null);
    const result = await setDomainLock(info.domainId, true, null, csrfToken, fetchImpl);
    setBusy(false);
    handle(result, `We are locking ${info.domain}. This usually takes a few minutes.`);
  }

  async function confirm(event: FormEvent) {
    event.preventDefault();
    if (!info || !action) return;
    const next: typeof errors = {};
    if (password === '') next.password = 'Enter your password.';
    if (needsCode && (useRecovery ? factor.trim() === '' : !/^\d{6}$/.test(factor))) next.factor = useRecovery ? 'Enter a recovery code.' : 'Enter the 6-digit code from your app.';
    setErrors(next);
    setProblem(null);
    if (Object.keys(next).length > 0) return;
    const proof: StepUp = { password, factor: needsCode ? { kind: useRecovery ? 'recovery' : 'code', value: factor.trim() } : undefined };
    setBusy(true);
    const result = action === 'unlock' ? await setDomainLock(info.domainId, false, proof, csrfToken, fetchImpl) : await requestTransferCode(info.domainId, proof, csrfToken, fetchImpl);
    setBusy(false);
    setPassword('');
    setFactor('');
    handle(
      result,
      action === 'unlock'
        ? `We are unlocking ${info.domain}. It will be locked again automatically after 7 days unless a transfer has started. We have emailed you about it.`
        : `We will email the transfer code for ${info.domain} to the account owner in a few minutes. Give it only to the registrar you are moving to.`,
    );
  }

  const waiting = info !== null && (info.pendingLock !== null || info.codePending);

  return (
    <Modal open={domain !== null} title={`Transfer ${domain?.name ?? ''} to another registrar`} description="To move a domain away, unlock it and give its transfer code to the new registrar." onClose={close}>
      <div className="pc-stack">
        {loadFailed && <Alert tone="danger">We could not load this domain. Please try again.</Alert>}
        {problem && <Alert tone="danger">{problem}</Alert>}
        {notice && <Alert tone="success">{notice}</Alert>}
        {info && !info.available && <Alert tone="info">{TRANSFER_OUT_ERRORS.transfer_out_unavailable}</Alert>}
        {info && info.available && (
          <>
            <p>
              Transfer lock: <Badge tone={info.lock === 'unlocked' ? 'warning' : 'success'}>{LOCK_LABELS[info.lock]}</Badge>
            </p>
            {info.pendingLock && <p className="pc-small pc-muted">{info.pendingLock === 'lock' ? 'Locking…' : 'Unlocking…'}</p>}
            {info.relockAt && <p className="pc-small pc-muted">It will be locked again on {dateText(info.relockAt)} unless a transfer has started.</p>}
            {info.transferPending && (
              <Alert tone="warning">A transfer to another registrar is under way. The domain keeps working until it moves. If you did not ask for this, lock it now.</Alert>
            )}
            {info.codePending && <p className="pc-small pc-muted">The transfer code is being emailed to the account owner.</p>}
            <p className="pc-small pc-muted">
              {info.codeEmailsLeft} transfer code {info.codeEmailsLeft === 1 ? 'email' : 'emails'} left today. The code goes to the account owner’s email address only.
            </p>
            {canManage && action === null && (
              <div className="pc-row pc-form-actions">
                {info.lock === 'unlocked' ? (
                  <Button variant="secondary" onClick={() => void lock()} disabled={busy || waiting} loading={busy}>
                    Lock
                  </Button>
                ) : (
                  <Button variant="secondary" onClick={() => setAction('unlock')} disabled={busy || waiting}>
                    Unlock
                  </Button>
                )}
                <Button onClick={() => setAction('code')} disabled={busy || info.codePending || info.codeEmailsLeft === 0}>
                  Email the transfer code to the account owner
                </Button>
              </div>
            )}
            {action !== null && (
              <form className="pc-stack" onSubmit={(e) => void confirm(e)} noValidate aria-label="Confirm it's you">
                <p className="pc-small pc-muted">
                  To keep your domain safe, confirm it's you with your password{needsCode ? ' and a code from your authenticator app' : ''}. We'll email you and the account owner about this.
                </p>
                <TextField label="Password" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} error={errors.password} required />
                {needsCode && (
                  <>
                    <TextField
                      label={useRecovery ? 'Recovery code' : 'Verification code'}
                      inputMode={useRecovery ? 'text' : 'numeric'}
                      autoComplete="one-time-code"
                      maxLength={useRecovery ? 24 : 6}
                      value={factor}
                      onChange={(e) => setFactor(useRecovery ? e.target.value : e.target.value.replace(/\D/g, ''))}
                      error={errors.factor}
                      required
                    />
                    <div>
                      <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => {
                          setUseRecovery((v) => !v);
                          setFactor('');
                        }}
                      >
                        {useRecovery ? 'Use a code from my app instead' : 'Use a recovery code instead'}
                      </Button>
                    </div>
                  </>
                )}
                <div className="pc-row pc-form-actions">
                  <Button type="button" variant="secondary" onClick={() => setAction(null)} disabled={busy}>
                    Back
                  </Button>
                  <Button type="submit" loading={busy}>
                    {action === 'unlock' ? 'Unlock domain' : 'Email the code'}
                  </Button>
                </div>
              </form>
            )}
          </>
        )}
      </div>
    </Modal>
  );
}
