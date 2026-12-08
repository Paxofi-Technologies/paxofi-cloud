import { useState } from 'react';
import { TextField } from '../components';

/**
 * The code every staff step-up asks for (THREAT-MODEL-IDENTITY.md §6.28): a
 * current 6-digit authenticator code, or one unused recovery code when the
 * phone is not to hand. A recovery code works once and the member is emailed.
 */

/** Six digits, or a recovery code (16 base32 characters; case, dashes and spaces ignored). */
export function isStepUpCode(code: string): boolean {
  return /^\d{6}$/.test(code) || /^[A-Za-z2-7]{16}$/.test(code.replace(/[\s-]/g, ''));
}

export const STEP_UP_CODE_MISSING = 'Enter the 6-digit code from your authenticator app, or one of your recovery codes.';
export const STEP_UP_CODE_WRONG = 'That code is not right, or that recovery code was already used. Use the newest code from your app.';

export function StepUpCodeField({
  value,
  onChange,
  label = 'Authenticator code',
  hint = 'From your authenticator app.',
  error,
}: {
  value: string;
  onChange: (code: string) => void;
  label?: string;
  hint?: string;
  error?: string | undefined;
}) {
  const [recovery, setRecovery] = useState(false);

  return (
    <div className="pc-stack">
      <TextField
        label={recovery ? 'Recovery code' : label}
        hint={recovery ? 'One of the recovery codes you saved. Each works once, and we email you when one is used.' : hint}
        inputMode={recovery ? 'text' : 'numeric'}
        autoComplete={recovery ? 'off' : 'one-time-code'}
        spellCheck={false}
        maxLength={recovery ? 24 : 6}
        value={value}
        onChange={(e) => onChange(recovery ? e.target.value : e.target.value.replace(/\D/g, ''))}
        error={error}
      />
      <button
        type="button"
        className="pc-link-button"
        onClick={() => {
          setRecovery((v) => !v);
          onChange('');
        }}
      >
        {recovery ? 'Use a code from my app instead' : 'Phone not with you? Use a recovery code'}
      </button>
    </div>
  );
}
