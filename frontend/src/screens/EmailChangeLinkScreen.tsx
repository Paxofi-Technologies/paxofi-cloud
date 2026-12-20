import { useEffect, useState } from 'react';
import { Alert, AuthLayout, Button } from '../components';
import { confirmEmailChange, emailChangeProblem, revertEmailChange } from '../lib/emailChange';
import { tokenFromHash } from './VerifyEmailScreen';

export interface EmailChangeLinkScreenProps {
  mode: 'confirm' | 'revert';
  /** Injected in tests; the browser's location and fetch otherwise. */
  initialHash?: string;
  fetchImpl?: typeof fetch | undefined;
}

const TEXT = {
  confirm: {
    title: 'Confirm your new sign-in email',
    intro: 'Press the button to start using this address to sign in. Your old address gets a link to undo the change for 48 hours.',
    button: 'Confirm new email',
    doneTitle: 'Sign-in email changed',
    done: 'Use your new address the next time you sign in. Your other details and devices are unchanged.',
  },
  revert: {
    title: 'Undo the change of sign-in email',
    intro: 'If you did not ask for this change, press the button. Your old address comes back, everyone is signed out and your password stops working, so you choose a new one.',
    button: 'Undo the change',
    doneTitle: 'Change undone',
    done: 'Your old sign-in email is back and every device has been signed out. Choose a new password to sign in again.',
  },
} as const;

/**
 * The confirm and undo links of a change of sign-in email (SRS IAM-015;
 * THREAT-MODEL-IDENTITY §6.34). As with password reset, the token stays in
 * the fragment, leaves the address bar at once, and is sent only when the
 * customer presses the button, so link scanners cannot use it up (T-25).
 */
export function EmailChangeLinkScreen({ mode, initialHash, fetchImpl }: EmailChangeLinkScreenProps) {
  const [token] = useState(() => tokenFromHash(initialHash ?? window.location.hash));
  const [state, setState] = useState<'ready' | 'done'>('ready');
  const [problem, setProblem] = useState<string | null>(token === null ? 'This link has already been used or has expired.' : null);
  const [loading, setLoading] = useState(false);
  const text = TEXT[mode];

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
    const result = mode === 'confirm' ? await confirmEmailChange(token, fetchImpl) : await revertEmailChange(token, fetchImpl);
    setLoading(false);
    if (result.kind === 'ok') setState('done');
    else setProblem(emailChangeProblem(result));
  }

  if (state === 'done') {
    return (
      <AuthLayout>
        <div className="pc-auth__form" aria-live="polite">
          <h1>{text.doneTitle}</h1>
          <Alert tone="success">{text.done}</Alert>
          <p className="pc-auth__footer">{mode === 'revert' ? <a href="/reset-password">Choose a new password</a> : <a href="/sign-in">Continue to sign in</a>}</p>
        </div>
      </AuthLayout>
    );
  }

  return (
    <AuthLayout>
      <div className="pc-auth__form">
        <div>
          <h1>{text.title}</h1>
          <p className="pc-muted">{text.intro}</p>
        </div>
        {problem && <Alert tone="danger">{problem}</Alert>}
        {token !== null && (
          <Button type="button" block loading={loading} onClick={() => void submit()}>
            {text.button}
          </Button>
        )}
        <p className="pc-auth__footer">
          <a href="/sign-in">Back to sign in</a>
        </p>
      </div>
    </AuthLayout>
  );
}
