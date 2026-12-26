export interface SwitchProps {
  /** Says what it switches, and for which domain or service. */
  label: string;
  checked: boolean;
  disabled?: boolean;
  /** A change of it is under way. */
  busy?: boolean;
  /** Set when switching opens a dialog that asks first. */
  asks?: boolean;
  onChange: (next: boolean) => void;
}

/** An on/off switch. It shows the real state: when the change needs a confirmation, it moves only once that is done. */
export function Switch({ label, checked, disabled = false, busy = false, asks = false, onChange }: SwitchProps) {
  return (
    <button
      type="button"
      role="switch"
      className="pc-switch"
      aria-checked={checked}
      aria-label={label}
      aria-busy={busy || undefined}
      aria-haspopup={asks ? 'dialog' : undefined}
      disabled={disabled || busy}
      onClick={() => onChange(!checked)}
    >
      <span className="pc-switch__knob" aria-hidden="true" />
    </button>
  );
}
