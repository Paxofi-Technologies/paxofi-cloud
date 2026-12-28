import { useEffect, useId, useState, type FormEvent } from 'react';
import { Alert, Button, Modal, RegistrantDataConsent, TextField } from '../components';
import { describeWait } from '../lib/api';
import {
  checkContact,
  CONTACT_ERRORS,
  CONTACT_FIELDS,
  CONTACT_LABELS,
  CONTACT_MAX,
  contactChangeOpen,
  contactProblem,
  emptyContact,
  fetchContactPage,
  OPTIONAL_FIELDS,
  parseContactPage,
  requestContactChange,
  TRANSFER_LOCK_WARNING,
  VERIFICATION_NOTE,
  type ContactField,
  type ContactPage,
  type DomainContactValues,
} from '../lib/domainContacts';
import type { OwnedDomain } from '../lib/myDomains';

export interface ContactDialogProps {
  domain: OwnedDomain | null;
  csrfToken: string;
  /** Whether two-step verification is on; the server asks for a code anyway if this is stale. */
  mfaEnabled: boolean;
  fetchImpl?: typeof fetch | undefined;
  onClose: () => void;
  onDone: (name: string) => void;
}

const AUTOCOMPLETE: Readonly<Partial<Record<ContactField, string>>> = {
  full_name: 'name',
  company: 'organization',
  email: 'email',
  phone: 'tel',
  address_line1: 'address-line1',
  address_line2: 'address-line2',
  city: 'address-level2',
  region: 'address-level1',
  postcode: 'postal-code',
};

type Errors = { [K in ContactField | 'password' | 'factor']?: string | undefined };

/**
 * The owner contact of a domain (THREAT-MODEL-PROVISIONING.md §4.38): read by
 * members who manage domains (PV-389), changed by the owner or an admin after
 * their password (and code) again (PV-322, PV-323). The transfer-lock
 * warning is shown before the confirm button (PV-326).
 */
export function ContactDialog({ domain, csrfToken, mfaEnabled, fetchImpl, onClose, onDone }: ContactDialogProps) {
  const countryId = useId();
  const [page, setPage] = useState<ContactPage | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);
  const [editing, setEditing] = useState(false);
  const [values, setValues] = useState<DomainContactValues>(emptyContact);
  const [password, setPassword] = useState('');
  const [factor, setFactor] = useState('');
  const [needsCode, setNeedsCode] = useState(mfaEnabled);
  const [useRecovery, setUseRecovery] = useState(false);
  const [errors, setErrors] = useState<Errors>({});
  const [problem, setProblem] = useState<string | null>(null);
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState(false);
  const domainId = domain?.id ?? null;

  // A new domain opens a fresh dialog (state adjusted during render, not in an effect).
  const [shownFor, setShownFor] = useState<string | null>(null);
  if (domainId !== shownFor) {
    setShownFor(domainId);
    setPage(null);
    setLoadFailed(false);
    setEditing(false);
    setConsent(false);
    setErrors({});
    setProblem(null);
    setPassword('');
    setFactor('');
    setNeedsCode(mfaEnabled);
    setUseRecovery(false);
  }

  useEffect(() => {
    let active = true;
    if (domainId === null) return;
    void fetchContactPage(domainId, fetchImpl).then((loaded) => {
      if (!active) return;
      setPage(loaded);
      setLoadFailed(loaded === null);
      setValues(loaded?.contact ?? emptyContact());
    });
    return () => {
      active = false;
    };
  }, [domainId, fetchImpl]);

  const set = (field: ContactField) => (value: string) => setValues((v) => ({ ...v, [field]: value }));

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!page) return;
    const next: Errors = checkContact(values);
    if (password === '') next.password = 'Enter your password.';
    if (needsCode && (useRecovery ? factor.trim() === '' : !/^\d{6}$/.test(factor))) next.factor = useRecovery ? 'Enter a recovery code.' : 'Enter the 6-digit code from your app.';
    setErrors(next);
    setProblem(null);
    if (Object.keys(next).length > 0) return;

    setBusy(true);
    const proof = { password, factor: needsCode ? { kind: useRecovery ? ('recovery' as const) : ('code' as const), value: factor.trim() } : undefined };
    const result = await requestContactChange(page.domainId, values, consent, proof, csrfToken, fetchImpl);
    setBusy(false);
    setPassword('');
    setFactor('');

    if (result.kind === 'ok') {
      const updated = parseContactPage({ contact: (result.data as { contact?: unknown } | null)?.contact, countries: page.countries });
      if (updated) setPage(updated);
      onDone(page.name);
      return;
    }
    if (result.kind === 'invalid') {
      const codeError = result.errors.code ?? result.errors.recovery_code;
      if (codeError === 'required') setNeedsCode(true);
      const fieldErrors: Errors = {};
      for (const field of CONTACT_FIELDS) {
        const message = result.errors[field];
        if (message) fieldErrors[field] = message;
      }
      setErrors({
        ...fieldErrors,
        password: result.errors.password === 'incorrect' ? 'That password is not right.' : result.errors.password ? 'Enter your password.' : undefined,
        factor: codeError === 'incorrect' ? 'That code is not right.' : codeError ? 'Enter the code from your app.' : undefined,
      });
      if (result.errors.form) setProblem(result.errors.form);
      return;
    }
    if (result.kind === 'throttled') setProblem(`Too many attempts. Please try again in ${describeWait(result.retryAfterSeconds)}.`);
    else if (result.kind === 'rejected') {
      if (result.code === 'not_signed_in' || result.code === 'csrf_token_invalid') setProblem('Your session has ended. Please sign in again.');
      else setProblem(CONTACT_ERRORS[result.code] ?? 'We could not change the contact. Please try again.');
    } else setProblem('We could not reach PaxofiCloud. Check your connection and try again.');
  }

  const open = page !== null && contactChangeOpen(page.change);
  const failure = page ? contactProblem(page.change) : null;

  return (
    <Modal
      open={domain !== null}
      title={`Owner contact for ${domain?.name ?? ''}`}
      description="The registrar keeps these details as the domain's owner, and uses the same details as its admin, technical and billing contact."
      onClose={() => {
        if (!busy) onClose();
      }}
    >
      {!page && !loadFailed && <p className="pc-muted">Loading…</p>}
      {loadFailed && <Alert tone="danger">We could not load the contact details. Please try again.</Alert>}
      {page && !editing && (
        <div className="pc-stack">
          {open && <Alert tone="info">A change is waiting for the registrar. This usually takes a few minutes.</Alert>}
          {failure && <Alert tone="warning">{failure}</Alert>}
          {page.contact ? (
            <dl className="pc-details pc-small" aria-label="Current owner contact">
              {CONTACT_FIELDS.filter((f) => page.contact?.[f]).map((field) => (
                <div key={field}>
                  <dt>{CONTACT_LABELS[field].replace(' (optional)', '')}</dt>
                  <dd>{field === 'country' ? (page.countries.find((c) => c.code === page.contact?.country)?.name ?? page.contact?.country) : page.contact?.[field]}</dd>
                </div>
              ))}
            </dl>
          ) : (
            <p className="pc-muted">We have no contact details to show for this domain.</p>
          )}
          {page.fromInvoice && page.contact && <p className="pc-small pc-muted">These are the details from your invoice when the domain was registered.</p>}
          {page.unchangeableReason === 'contact_support' && <p className="pc-small">Contact support to change this.</p>}
          {page.unchangeableReason === 'recently_linked' && <p className="pc-small">{CONTACT_ERRORS.recently_linked}</p>}
          {page.unchangeableReason === 'domain_suspended' && <p className="pc-small">{CONTACT_ERRORS.domain_suspended}</p>}
          {page.unchangeableReason === null && !page.mayChange && <p className="pc-small pc-muted">{CONTACT_ERRORS.owner_or_admin_only}</p>}
          {page.mayChange && page.changeable && (
            <div className="pc-row pc-form-actions">
              <Button type="button" onClick={() => {
                  setConsent(false);
                  setEditing(true);
                }}>
                Change contact
              </Button>
            </div>
          )}
        </div>
      )}
      {page && editing && (
        <form className="pc-stack" onSubmit={(e) => void submit(e)} noValidate aria-label="Change owner contact">
          {problem && <Alert tone="danger">{problem}</Alert>}
          <div className="pc-form-grid">
            {CONTACT_FIELDS.filter((f) => f !== 'country').map((field) => (
              <TextField
                key={field}
                label={CONTACT_LABELS[field]}
                value={values[field]}
                onChange={(e) => set(field)(e.target.value)}
                error={errors[field]}
                autoComplete={AUTOCOMPLETE[field]}
                maxLength={CONTACT_MAX[field]}
                required={!OPTIONAL_FIELDS.has(field)}
                {...(field === 'phone' ? { type: 'tel', hint: 'International format, e.g. +2348012345678' } : {})}
                {...(field === 'email' ? { type: 'email' } : {})}
                className={field === 'address_line1' || field === 'address_line2' ? 'pc-form-grid__wide' : undefined}
              />
            ))}
            <div className={['pc-field', errors.country ? 'pc-field--invalid' : ''].filter(Boolean).join(' ')}>
              <label className="pc-field__label" htmlFor={countryId}>
                {CONTACT_LABELS.country}
              </label>
              <select id={countryId} className="pc-input" value={values.country} onChange={(e) => set('country')(e.target.value)} autoComplete="country" required>
                <option value="">Choose a country</option>
                {page.countries.map((c) => (
                  <option key={c.code} value={c.code}>
                    {c.name}
                  </option>
                ))}
              </select>
              {errors.country && <p className="pc-field__error">{errors.country}</p>}
            </div>
          </div>
          <RegistrantDataConsent checked={consent} onChange={setConsent} />
          <Alert tone="warning">{TRANSFER_LOCK_WARNING}</Alert>
          <p className="pc-small pc-muted">{VERIFICATION_NOTE}</p>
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
            <Button type="button" variant="secondary" onClick={() => setEditing(false)} disabled={busy}>
              Back
            </Button>
            <Button type="submit" loading={busy} disabled={!consent}>
              Change contact
            </Button>
          </div>
        </form>
      )}
    </Modal>
  );
}
