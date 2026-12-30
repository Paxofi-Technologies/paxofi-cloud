import { useState, type FormEvent } from 'react';
import { Alert, Button, Modal, TextField } from '../components';
import { describeWait } from '../lib/api';
import { parseDomain, type OwnedDomain } from '../lib/myDomains';
import { checkHosts, MAX_HOSTS, NAMESERVER_ERRORS, OUR_HOSTS, requestNameServerChange } from '../lib/nameServers';

export interface NameServersDialogProps {
  domain: OwnedDomain | null;
  csrfToken: string;
  /** Whether two-step verification is on; the server asks for a code anyway if this is stale. */
  mfaEnabled: boolean;
  /** Opens with our own name servers filled in, to move the domain's DNS to us. */
  toOurs?: boolean;
  fetchImpl?: typeof fetch | undefined;
  onClose: () => void;
  onDone: (updated: OwnedDomain | null) => void;
}

const fieldsOf = (hosts: readonly string[]): string[] => Array.from({ length: MAX_HOSTS }, (_, i) => hosts[i] ?? '');

const blankFields = (domain: OwnedDomain | null, toOurs: boolean): string[] => fieldsOf(toOurs ? OUR_HOSTS : (domain?.nameServers.current ?? []));

/**
 * Change a domain's name servers (THREAT-MODEL-PROVISIONING.md PV-166,
 * PV-167): 2 to 4 host names, then the member's password (and code) again,
 * because this moves the domain's website and email.
 */
export function NameServersDialog({ domain, csrfToken, mfaEnabled, toOurs = false, fetchImpl, onClose, onDone }: NameServersDialogProps) {
  const [shownFor, setShownFor] = useState<string | null>(null);
  const [fields, setFields] = useState<string[]>(() => blankFields(domain, toOurs));
  const [password, setPassword] = useState('');
  const [factor, setFactor] = useState('');
  const [needsCode, setNeedsCode] = useState(mfaEnabled);
  const [useRecovery, setUseRecovery] = useState(false);
  const [errors, setErrors] = useState<{ hosts?: string | undefined; password?: string | undefined; factor?: string | undefined }>({});
  const [problem, setProblem] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  // A new domain opens a fresh form (state adjusted during render, not in an effect).
  if ((domain?.id ?? null) !== shownFor) {
    setShownFor(domain?.id ?? null);
    setFields(blankFields(domain, toOurs));
    setPassword('');
    setFactor('');
    setErrors({});
    setProblem(null);
    setNeedsCode(mfaEnabled);
    setUseRecovery(false);
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!domain) return;
    const checked = checkHosts(fields, domain.name);
    const next: typeof errors = {};
    if ('error' in checked) next.hosts = checked.error;
    if (password === '') next.password = 'Enter your password.';
    if (needsCode && (useRecovery ? factor.trim() === '' : !/^\d{6}$/.test(factor))) next.factor = useRecovery ? 'Enter a recovery code.' : 'Enter the 6-digit code from your app.';
    setErrors(next);
    setProblem(null);
    if (Object.keys(next).length > 0 || 'error' in checked) return;

    setBusy(true);
    const proof = { password, factor: needsCode ? { kind: useRecovery ? ('recovery' as const) : ('code' as const), value: factor.trim() } : undefined };
    const result = await requestNameServerChange(domain.id, checked.hosts, proof, csrfToken, fetchImpl);
    setBusy(false);
    setPassword('');
    setFactor('');

    if (result.kind === 'ok') {
      onDone(parseDomain((result.data as { domain?: unknown } | null)?.domain));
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
      else setProblem(NAMESERVER_ERRORS[result.code] ?? 'We could not change the name servers. Please try again.');
    } else setProblem('We could not reach PaxofiCloud. Check your connection and try again.');
  }

  return (
    <Modal
      open={domain !== null}
      title={`Change name servers for ${domain?.name ?? ''}`}
      description="Name servers decide where this domain's website and email are served from. Use the ones your hosting or DNS provider gives you. The change can take up to 48 hours to reach everyone."
      onClose={() => {
        if (!busy) onClose();
      }}
    >
      <form className="pc-stack" onSubmit={(e) => void submit(e)} noValidate aria-label="Change name servers">
        {problem && <Alert tone="danger">{problem}</Alert>}
        {errors.hosts && <Alert tone="danger">{errors.hosts}</Alert>}
        {fields.map((value, i) => (
          <TextField
            key={i}
            label={`Name server ${i + 1}${i < 2 ? '' : ' (optional)'}`}
            autoComplete="off"
            spellCheck={false}
            maxLength={253}
            placeholder={`ns${i + 1}.example.net`}
            value={value}
            onChange={(e) => setFields((list) => list.map((f, j) => (j === i ? e.target.value : f)))}
          />
        ))}
        {domain && !domain.nameServers.ours && (
          <div className="pc-stack">
            {!toOurs && (
              <div>
                <Button type="button" variant="ghost" size="sm" onClick={() => setFields(fieldsOf(OUR_HOSTS))}>
                  Use PaxofiCloud name servers
                </Button>
              </div>
            )}
            <p className="pc-small pc-muted">
              Moving to PaxofiCloud name servers lets you manage this domain's DNS records here. Copy your current records first: we cannot copy them for you, and the website and email stop working until the records are added here.
            </p>
          </div>
        )}
        <p className="pc-small pc-muted">
          To keep your domain safe, confirm it's you with your password{needsCode ? ' and a code from your authenticator app' : ''}. We'll email you about this change.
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
          <Button type="button" variant="secondary" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button type="submit" loading={busy}>
            Change name servers
          </Button>
        </div>
      </form>
    </Modal>
  );
}
