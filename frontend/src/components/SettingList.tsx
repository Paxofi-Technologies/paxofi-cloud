import type { ReactNode } from 'react';

/** One line for each thing about a record: its name on the left, its value or switch on the right. */
export function SettingList({ children }: { children: ReactNode }) {
  return <dl className="pc-settings">{children}</dl>;
}

export interface SettingRowProps {
  label: string;
  /** A short explanation under the name. */
  note?: ReactNode;
  children: ReactNode;
}

export function SettingRow({ label, note, children }: SettingRowProps) {
  return (
    <div className="pc-setting">
      <dt className="pc-setting__label">{label}</dt>
      <dd className="pc-setting__value">{children}</dd>
      {note ? <dd className="pc-setting__note">{note}</dd> : null}
    </div>
  );
}
