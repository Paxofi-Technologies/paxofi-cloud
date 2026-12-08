import { createContext, useContext, useState, type ReactNode } from "react";
import { Button, TextField } from "../components";
import { describeWait } from "../lib/api";
import {
  ceremony,
  finishStepUpPasskey,
  readStepUpToken,
  stepUpPasskeyOptions,
} from "./adminApi";
import { getPasskey, type CredentialsApi } from "./webauthn";

/**
 * The code every staff step-up asks for (THREAT-MODEL-IDENTITY.md §6.28,
 * §6.29): a current 6-digit authenticator code, one unused recovery code when
 * the phone is not to hand, or a passkey. A passkey gives a step-up token that
 * works once, within 2 minutes, and is sent in the same field.
 */

/** Six digits, a recovery code (16 base32 characters; case, dashes and spaces ignored), or a passkey step-up token. */
export function isStepUpCode(code: string): boolean {
  return (
    /^\d{6}$/.test(code) ||
    /^[A-Za-z2-7]{16}$/.test(code.replace(/[\s-]/g, "")) ||
    isStepUpToken(code)
  );
}

function isStepUpToken(code: string): boolean {
  return /^[A-Za-z0-9_-]{43}$/.test(code);
}

export const STEP_UP_CODE_MISSING =
  "Enter the 6-digit code from your authenticator app, or one of your recovery codes, or confirm with a passkey.";
export const STEP_UP_CODE_WRONG =
  "That code is not right, that recovery code was already used, or the passkey confirmation expired. Use the newest code from your app, or confirm with your passkey again.";

/** What the field needs to run a passkey ceremony; given once for the signed-in console. */
export interface StepUpPasskeyAccess {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  credentials?: CredentialsApi | null | undefined;
}

const StepUpContext = createContext<StepUpPasskeyAccess | null>(null);

export function StepUpPasskeyProvider({
  value,
  children,
}: {
  value: StepUpPasskeyAccess;
  children: ReactNode;
}) {
  return (
    <StepUpContext.Provider value={value}>{children}</StepUpContext.Provider>
  );
}

type Mode = "app" | "recovery" | "passkey";

export function StepUpCodeField({
  value,
  onChange,
  label = "Authenticator code",
  hint = "From your authenticator app.",
  error,
}: {
  value: string;
  onChange: (code: string) => void;
  label?: string;
  hint?: string;
  error?: string | undefined;
}) {
  const access = useContext(StepUpContext);
  const [mode, setMode] = useState<Mode>("app");

  function switchTo(next: Mode) {
    setMode(next);
    onChange("");
  }

  return (
    <div className="pc-stack">
      {mode === "passkey" && access !== null ? (
        <PasskeyConfirm
          access={access}
          confirmed={isStepUpToken(value)}
          onToken={onChange}
          error={error}
        />
      ) : (
        <TextField
          label={mode === "recovery" ? "Recovery code" : label}
          hint={
            mode === "recovery"
              ? "One of the recovery codes you saved. Each works once, and we email you when one is used."
              : hint
          }
          inputMode={mode === "recovery" ? "text" : "numeric"}
          autoComplete={mode === "recovery" ? "off" : "one-time-code"}
          spellCheck={false}
          maxLength={mode === "recovery" ? 24 : 6}
          value={value}
          onChange={(e) =>
            onChange(
              mode === "recovery"
                ? e.target.value
                : e.target.value.replace(/\D/g, ""),
            )
          }
          error={error}
        />
      )}
      <div className="pc-row">
        {mode !== "app" && (
          <button
            type="button"
            className="pc-link-button"
            onClick={() => switchTo("app")}
          >
            Use a code from my app instead
          </button>
        )}
        {mode !== "recovery" && (
          <button
            type="button"
            className="pc-link-button"
            onClick={() => switchTo("recovery")}
          >
            {mode === "app"
              ? "Phone not with you? Use a recovery code"
              : "Use a recovery code instead"}
          </button>
        )}
        {mode !== "passkey" && access !== null && (
          <button
            type="button"
            className="pc-link-button"
            onClick={() => switchTo("passkey")}
          >
            Use a passkey instead
          </button>
        )}
      </div>
    </div>
  );
}

function PasskeyConfirm({
  access,
  confirmed,
  onToken,
  error,
}: {
  access: StepUpPasskeyAccess;
  confirmed: boolean;
  onToken: (token: string) => void;
  error?: string | undefined;
}) {
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  async function confirm() {
    if (busy) return;
    setBusy(true);
    setProblem(null);
    onToken("");
    try {
      const started = await stepUpPasskeyOptions(
        access.csrfToken,
        access.fetchImpl,
      );
      const begun = ceremony(started);
      if (begun === null) {
        setProblem(
          started.kind === "throttled"
            ? `Too many attempts. Try again in ${describeWait(started.retryAfterSeconds)}.`
            : "We could not start the passkey check. Please try again.",
        );
        return;
      }
      const asserted = await getPasskey(
        begun.options,
        access.credentials === undefined ? undefined : access.credentials,
      );
      if (asserted.kind === "unsupported") {
        setProblem(
          "This browser cannot use passkeys. Use a code from your app or a recovery code.",
        );
        return;
      }
      if (asserted.kind === "cancelled") {
        setProblem(
          "The passkey check was cancelled or timed out. Please try again.",
        );
        return;
      }
      const finished = await finishStepUpPasskey(
        access.csrfToken,
        begun.ceremonyId,
        asserted.credential,
        access.fetchImpl,
      );
      const token = readStepUpToken(finished);
      if (token === null) {
        setProblem(
          finished.kind === "throttled"
            ? `Too many attempts. Try again in ${describeWait(finished.retryAfterSeconds)}.`
            : "That passkey could not confirm it is you. Use a passkey you added to your own staff account.",
        );
        return;
      }
      onToken(token);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="pc-stack" role="group" aria-label="Confirm with a passkey">
      <p className="pc-muted">
        {confirmed
          ? "Passkey confirmed. Finish within 2 minutes; the confirmation works once."
          : "Use the fingerprint, face or screen lock of a device that holds one of your passkeys."}
      </p>
      <div className="pc-row">
        <Button
          type="button"
          variant="secondary"
          loading={busy}
          onClick={() => void confirm()}
        >
          {confirmed ? "Confirm again" : "Confirm with passkey"}
        </Button>
      </div>
      {(problem ?? error) && (
        <p className="pc-field__error" role="alert">
          {problem ?? error}
        </p>
      )}
    </div>
  );
}
