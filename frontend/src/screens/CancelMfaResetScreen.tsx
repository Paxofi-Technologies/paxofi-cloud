import { useEffect, useState } from 'react';
import { Alert, AuthLayout, Button } from '../components';
import { cancelMfaResetByLink, mfaResetProblem } from '../lib/mfaReset';
import { tokenFromHash } from './VerifyEmailScreen';

export interface CancelMfaResetScreenProps {
  /** Injected in tests; the browser's location and fetch otherwise. */
  initialHash?: string;
  fetchImpl?: typeof fetch | undefined;
}

/**
 * The cancel link of a support-led two-step reset (SRS IAM-013;
 * THREAT-MODEL-IDENTITY §6.35, T-79). As with the other email links, the
 * token stays in the fragment, leaves the address bar at once, and is sent
 * only when the customer presses the button, so link scanners cannot use it.
 */
export function CancelMfaResetScreen({ initialHash, fetchImpl }: CancelMfaResetScreenProps) {
  const [token] = useState(() => tokenFromHash(initialHash ?? window.location.hash));
  const [done, setDone] = useState(false);
  const [problem, setProblem] = useState<string | null>(token === null ? 'This link has already been used or has expired.' : null);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (window.location.hash !== '') {
      window.history.replaceState(null, '', window.location.pathname + window.location.search);
    }
    const meta = document.querySelector<HTMLMetaElement>('meta[name="referrer"]');
    const previous = meta?.content;
    if (meta) meta.content = 'no-referrer';
    return () => {
      if (meta && previous !== undefined) meta.content = previous;
    };
  }, []);

  async function submit() {
    if (token === null) return;
    setLoading(true);
    setProblem(null);
    const result = await cancelMfaResetByLink(token, fetchImpl);
    setLoading(false);
    if (result.kind === 'ok') setDone(true);
    else setProblem(mfaResetProblem(result));
  }

  if (done) {
    return (
      <AuthLayout>
        <div className="pc-auth__form" aria-live="polite">
          <h1>Removal cancelled</h1>
          <Alert tone="success">Two-step verification stays on. Nothing on your account changed.</Alert>
          <p className="pc-muted">If you did not ask support for this, change your password and contact us.</p>
          <p className="pc-auth__footer">
            <a href="/sign-in">Continue to sign in</a>
          </p>
        </div>
      </AuthLayout>
    );
  }

  return (
    <AuthLayout>
      <div className="pc-auth__form">
        <div>
          <h1>Keep two-step verification on</h1>
          <p className="pc-muted">Support scheduled the removal of two-step verification from your account. If you did not ask for this, press the button to cancel it.</p>
        </div>
        {problem && <Alert tone="danger">{problem}</Alert>}
        {token !== null && (
          <Button type="button" block loading={loading} onClick={() => void submit()}>
            Cancel the removal
          </Button>
        )}
        <p className="pc-auth__footer">
          <a href="/sign-in">Back to sign in</a>
        </p>
      </div>
    </AuthLayout>
  );
}
