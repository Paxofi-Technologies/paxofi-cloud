import { ABUSE_KINDS, ADDRESS_MAX, DETAILS_MAX, type AbuseFailure, type NewAbuseReport } from '../lib/abuseReports';
import { SelectField, TextAreaField } from './Fields';
import { TextField } from './TextField';

/** The questions of an abuse report, for the public form and for staff who type in one that came by email (THREAT-MODEL-ABUSE-REPORTS.md AB-2, AB-13). */
export function AbuseReportFields({ value, errors, onChange, forStaff = false }: { value: NewAbuseReport; errors: AbuseFailure['fields']; onChange: (value: NewAbuseReport) => void; forStaff?: boolean }) {
  const set = (change: Partial<NewAbuseReport>) => onChange({ ...value, ...change });
  return (
    <>
      <TextField
        label="Address to report"
        placeholder="https://example.com/page"
        hint="A web address, a domain or an email address."
        value={value.address}
        onChange={(e) => set({ address: e.target.value })}
        maxLength={ADDRESS_MAX}
        autoCapitalize="none"
        autoComplete="off"
        spellCheck={false}
        error={errors.address}
      />
      <SelectField label="What is it about?" value={value.kind} onChange={(kind) => set({ kind })} options={[['', 'Choose one'], ...ABUSE_KINDS]} error={errors.kind} />
      <TextAreaField
        label="What happened?"
        hint={forStaff ? 'The words of the email.' : 'Say what you saw and when. Do not send passwords, card numbers or pictures.'}
        value={value.details}
        onChange={(details) => set({ details })}
        maxLength={DETAILS_MAX}
        error={errors.details}
      />
      <TextField label={forStaff ? 'Who sent it' : 'Your name'} value={value.name} onChange={(e) => set({ name: e.target.value })} maxLength={100} autoComplete={forStaff ? 'off' : 'name'} error={errors.name} />
      <TextField label={forStaff ? 'Their email address' : 'Your email address'} type="email" inputMode="email" value={value.email} onChange={(e) => set({ email: e.target.value })} maxLength={254} autoComplete={forStaff ? 'off' : 'email'} error={errors.email} />
    </>
  );
}
