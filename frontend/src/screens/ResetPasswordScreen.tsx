import { useEffect, useState, type FormEvent } from 'react';
import { Alert, AuthLayout, Button, TextField, Turnstile } from '../components';
import { describeWait, postJson } from '../lib/api';
import { challengeProblem, useChallengeSiteKey } from '../lib/challenge';
import { fromServerErrors, passwordProblem } from '../lib/registration';
import { tokenFromHash } from './VerifyEmailScreen';

export interface ResetPasswordScreenProps {
  /** Injected in tests; the browser's location and fetch otherwise. */
  initialHash?: string;
  fetchImpl?: typeof fetch | undefined;
}

export const RESET_COOLDOWN_SECONDS = 60;

/**
 * Password reset (SRS IAM-012; threat model §6.5).
 *
 * Without a token the page asks for the email address; the API answers the
 * same for every address (D-7). With `#token=…` from the email it asks for
 * the new password. The token stays in the fragment, so it never reaches a
 * server log or a Referer header, and it is sent only when the customer
 * submits, so link scanners that open the page cannot use it up (T-25).
 */
export function ResetPasswordScreen({ initialHash, fetchImpl }: ResetPasswordScreenProps) {
  // Read once, without side effects (StrictMode may run initialisers twice).
  const [token] = useState(() => tokenFromHash(initialHash ?? window.location.hash));
  // A link that carried something other than a well-formed token is a bad link, not a fresh visit.
  const [hadToken] = useState(() => (initialHash ?? window.location.hash).includes('token='));
  const [linkFailed, setLinkFailed] = useState(false);

  useEffect(() => {
    // The token must not linger in the address bar or history.
    if (window.location.hash !== '') {
      window.history.replaceState(null, '', window.location.pathname + window.location.search);
    }
    // T-25: no Referer at all while this page is open.
    const meta = document.querySelector<HTMLMetaElement>('meta[name="referrer"]');
    const previous = meta?.content;
    if (meta) meta.content = 'no-referrer';
    return () => {
      if (meta && previous !== undefined) meta.content = previous;
    };
  }, []);

  return (
    <AuthLayout>
      {token !== null && !linkFailed ? (
        <NewPasswordForm token={token} fetchImpl={fetchImpl} onLinkFailed={() => setLinkFailed(true)} />
      ) : (
        <RequestLinkForm fetchImpl={fetchImpl} linkFailed={linkFailed || (token === null && hadToken)} />
      )}
    </AuthLayout>
  );
}

type Notice = { tone: 'success' | 'warning' | 'danger'; text: string } | null;

function RequestLinkForm({ fetchImpl, linkFailed }: { fetchImpl?: typeof fetch | undefined; linkFailed: boolean }) {
  const [email, setEmail] = useState('');
  const [fieldError, setFieldError] = useState<string | undefined>(undefined);
  const [notice, setNotice] = useState<Notice>(null);
  const [loading, setLoading] = useState(false);
  const [cooldown, setCooldown] = useState(0);
  const siteKey = useChallengeSiteKey(fetchImpl);
  const [challengeToken, setChallengeToken] = useState<string | null>(null);
  const [resetSignal, setResetSignal] = useState(0);

  useEffect(() => {
    if (cooldown <= 0) return undefined;
    const timer = window.setTimeout(() => setCooldown((s) => s - 1), 1000);
    return () => window.clearTimeout(timer);
  }, [cooldown]);

  async function submit(event: FormEvent) {
    event.preventDefault();
    const address = email.trim();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(address)) {
      setFieldError('Enter the email address you registered with.');
      return;
    }
    setFieldError(undefined);
    setNotice(null);
    if (typeof siteKey === 'string' && challengeToken === null) {
      setNotice({ tone: 'warning', text: 'Please complete the security check.' });
      return;
    }

    setLoading(true);
    const body = challengeToken === null ? { email: address } : { email: address, turnstile_token: challengeToken };
    const result = await postJson('/api/v1/auth/password-reset/request', body, fetchImpl);
    setLoading(false);
    setResetSignal((n) => n + 1);
    setChallengeToken(null);

    switch (result.kind) {
      case 'ok':
        setCooldown(RESET_COOLDOWN_SECONDS);
        setNotice({
          tone: 'success',
          text: 'If an account uses that address, we have sent it a link to choose a new password. The link works once and lasts 30 minutes.',
        });
        return;
      case 'invalid':
        setFieldError('Enter the email address you registered with.');
        return;
      case 'throttled':
        setCooldown(result.retryAfterSeconds);
        setNotice({ tone: 'warning', text: `Too many reset emails requested. Please try again in ${describeWait(result.retryAfterSeconds)}.` });
        return;
      case 'rejected':
        setNotice({ tone: 'danger', text: challengeProblem(result.code) ?? 'We could not send the email right now. Please try again in a few minutes.' });
        return;
      case 'unavailable':
        setNotice({ tone: 'danger', text: 'We could not send the email right now. Please try again in a few minutes.' });
    }
  }

  return (
    <form className="pc-auth__form" onSubmit={submit} noValidate>
      <div>
        <h1>{linkFailed ? 'This link can’t be used' : 'Reset your password'}</h1>
        <p className="pc-muted">
          {linkFailed
            ? 'This link has already been used or has expired. Links work once and last 30 minutes. Enter your email to get a new one.'
            : 'Enter the email address you registered with and we will send you a link to choose a new password.'}
        </p>
      </div>
      {notice && <Alert tone={notice.tone}>{notice.text}</Alert>}
      <TextField
        label="Email address"
        type="email"
        autoComplete="username"
        inputMode="email"
        value={email}
        onChange={(e) => setEmail(e.target.value)}
        error={fieldError}
        required
      />
      {typeof siteKey === 'string' && <Turnstile siteKey={siteKey} action="password_reset" onToken={setChallengeToken} resetSignal={resetSignal} />}
      <Button type="submit" block loading={loading} disabled={cooldown > 0}>
        {cooldown > 0 ? `Send reset link (${cooldown}s)` : 'Send reset link'}
      </Button>
      <p className="pc-auth__footer">
        Remembered it? <a href="/sign-in">Sign in</a>
      </p>
    </form>
  );
}

function NewPasswordForm({ token, fetchImpl, onLinkFailed }: { token: string; fetchImpl?: typeof fetch | undefined; onLinkFailed: () => void }) {
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [errors, setErrors] = useState<{ password?: string | undefined; confirm?: string | undefined }>({});
  const [notice, setNotice] = useState<Notice>(null);
  const [loading, setLoading] = useState(false);
  const [state, setState] = useState<'form' | 'done'>('form');

  async function submit(event: FormEvent) {
    event.preventDefault();
    const next: typeof errors = { password: passwordProblem(password) };
    if (next.password === undefined && confirm !== password) next.confirm = 'The two passwords do not match.';
    setErrors(next);
    setNotice(null);
    if (next.password !== undefined || next.confirm !== undefined) return;

    setLoading(true);
    const result = await postJson('/api/v1/auth/password-reset', { token, password }, fetchImpl);
    setLoading(false);

    switch (result.kind) {
      case 'ok':
        setPassword('');
        setConfirm('');
        setState('done');
        return;
      case 'invalid':
        setErrors({ password: fromServerErrors(result.errors).fields.password ?? 'Please choose a different password.' });
        return;
      case 'throttled':
        setNotice({ tone: 'warning', text: `Too many attempts. Please try again in ${describeWait(result.retryAfterSeconds)}.` });
        return;
      case 'rejected':
        onLinkFailed();
        return;
      case 'unavailable':
        setNotice({ tone: 'danger', text: 'We could not change your password right now. Please try again in a few minutes.' });
    }
  }

  if (state === 'done') {
    return (
      <div className="pc-auth__form" aria-live="polite">
        <div>
          <h1>Password changed</h1>
          <p className="pc-muted">You have been signed out everywhere.</p>
        </div>
        <Alert tone="success">Sign in with your new password. If you use two-step verification, you will still need your authenticator app or a recovery code.</Alert>
        <p className="pc-auth__footer">
          <a href="/sign-in">Continue to sign in</a>
        </p>
      </div>
    );
  }

  return (
    <form className="pc-auth__form" onSubmit={submit} noValidate>
      <div>
        <h1>Choose a new password</h1>
        <p className="pc-muted">Use at least 12 characters. A short phrase works well. Changing it signs you out everywhere.</p>
      </div>
      {notice && <Alert tone={notice.tone}>{notice.text}</Alert>}
      <TextField
        label="New password"
        type="password"
        autoComplete="new-password"
        value={password}
        onChange={(e) => setPassword(e.target.value)}
        error={errors.password}
        required
      />
      <TextField
        label="Confirm new password"
        type="password"
        autoComplete="new-password"
        value={confirm}
        onChange={(e) => setConfirm(e.target.value)}
        error={errors.confirm}
        required
      />
      <Button type="submit" block loading={loading}>
        Change password
      </Button>
    </form>
  );
}
