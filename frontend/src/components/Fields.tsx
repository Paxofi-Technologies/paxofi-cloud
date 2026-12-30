import { useId, type ReactNode } from 'react';

interface FieldProps {
  label: string;
  value: string;
  onChange: (value: string) => void;
  hint?: string | undefined;
  error?: string | undefined;
}

function Field({ id, label, hint, error, children }: Pick<FieldProps, 'label' | 'hint' | 'error'> & { id: string; children: ReactNode }) {
  return (
    <div className={`pc-field${error ? ' pc-field--invalid' : ''}`}>
      <label className="pc-field__label" htmlFor={id}>
        {label}
      </label>
      {children}
      {hint && (
        <p id={`${id}-hint`} className="pc-field__hint">
          {hint}
        </p>
      )}
      {error && (
        <p id={`${id}-error`} className="pc-field__error">
          {error}
        </p>
      )}
    </div>
  );
}

const describedBy = (id: string, hint?: string, error?: string) => [hint && `${id}-hint`, error && `${id}-error`].filter(Boolean).join(' ') || undefined;

/** A text field with several lines. */
export function TextAreaField({ label, value, onChange, hint, error, rows = 5, maxLength }: FieldProps & { rows?: number; maxLength: number }) {
  const id = useId();
  return (
    <Field id={id} label={label} hint={hint} error={error}>
      <textarea
        id={id}
        className="pc-input"
        rows={rows}
        maxLength={maxLength}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        aria-invalid={error ? true : undefined}
        aria-describedby={describedBy(id, hint, error)}
      />
    </Field>
  );
}

export function SelectField({ label, value, onChange, hint, error, options }: FieldProps & { options: readonly (readonly [value: string, label: string])[] }) {
  const id = useId();
  return (
    <Field id={id} label={label} hint={hint} error={error}>
      <select id={id} className="pc-input" value={value} onChange={(e) => onChange(e.target.value)} aria-invalid={error ? true : undefined} aria-describedby={describedBy(id, hint, error)}>
        {options.map(([option, text]) => (
          <option key={option} value={option}>
            {text}
          </option>
        ))}
      </select>
    </Field>
  );
}
