import { useEffect, useId, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, TextField } from '../components';
import { MailIcon, SearchIcon } from '../components/icons';
import type { Tone } from '../components/Badge';
import { formatWhen } from '../lib/activity';
import { fetchEmailDeliveries, fetchEmailDeliveryEvents, type EmailDeliveriesResult, type EmailDeliveryEvent, type EmailDeliveryFilters } from './adminApi';

export const DELIVERY_OUTCOME_LABELS: Record<string, string> = {
  delivered: 'Delivered',
  deferred: 'Delayed',
  soft_bounce: 'Soft bounce',
  hard_bounce: 'Hard bounce',
  complaint: 'Marked as spam',
  blocked: 'Blocked',
  failed: 'Failed',
};

const OUTCOME_TONES: Record<string, Tone> = {
  delivered: 'success',
  deferred: 'warning',
  soft_bounce: 'warning',
  hard_bounce: 'danger',
  complaint: 'danger',
  blocked: 'danger',
  failed: 'danger',
};

const REASON_LABELS: Record<string, string> = {
  invalid_address: 'the address does not exist',
  suppressed: 'the provider has stopped sending to this address',
  dns_error: 'the receiving domain could not be found',
  spam_filter: 'a spam filter refused it',
};

const STATUS_LABELS: Record<string, string> = {
  pending: 'Waiting to send',
  sending: 'Sending',
  sent: 'Handed to provider',
  dead: 'Not sent',
};

const PROVIDER_LABELS: Record<string, string> = {
  postmark: 'Postmark',
  resend: 'Resend',
  brevo: 'Brevo API',
  'brevo-smtp': 'Brevo SMTP relay',
  smtp: 'Own mail server',
};

/** Template names are stable codes; show them as words. */
function templateLabel(template: string): string {
  const words = template.replace(/[-_]/g, ' ');
  return words.charAt(0).toUpperCase() + words.slice(1);
}

/**
 * Email delivery (email threat model E-15, M-23): what was sent and what the provider later reported.
 * No address is ever shown. Searching for one address is recorded in the audit log.
 */
export function EmailDeliveriesPage({ fetchImpl }: { fetchImpl?: typeof fetch | undefined }) {
  const statusId = useId();
  const outcomeId = useId();
  const [email, setEmail] = useState('');
  const [status, setStatus] = useState('');
  const [outcome, setOutcome] = useState('');
  const [filters, setFilters] = useState<EmailDeliveryFilters>({});
  const [result, setResult] = useState<EmailDeliveriesResult | 'loading'>('loading');
  const [open, setOpen] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    void fetchEmailDeliveries(filters, fetchImpl).then((next) => {
      if (active) setResult(next);
    });
    return () => {
      active = false;
    };
  }, [filters, fetchImpl]);

  const search = (event: FormEvent) => {
    event.preventDefault();
    setOpen(null);
    setResult('loading');
    setFilters({ email: email.trim(), status, outcome });
  };
  const loaded = result !== 'loading' && result.kind === 'loaded' ? result : null;

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Email delivery</h1>
          <p className="pc-muted">
            Every email PaxofiCloud sends, newest first, with what the email provider reported back: delivered, bounced, delayed or marked as spam. Addresses are never shown.
            Searching for one address is recorded in the audit log.
          </p>
        </div>
      </div>
      <Card title="Find emails" icon={<SearchIcon />}>
        <form className="pc-admin__filters" onSubmit={search}>
          <TextField
            label="Recipient"
            hint="The full email address, exactly. It is not stored."
            type="email"
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            autoComplete="off"
            spellCheck={false}
            maxLength={254}
          />
          <div className="pc-field">
            <label className="pc-field__label" htmlFor={statusId}>
              Sending
            </label>
            <select id={statusId} className="pc-input" value={status} onChange={(e) => setStatus(e.target.value)}>
              <option value="">Any</option>
              {Object.entries(STATUS_LABELS).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </select>
          </div>
          <div className="pc-field">
            <label className="pc-field__label" htmlFor={outcomeId}>
              Delivery report
            </label>
            <select id={outcomeId} className="pc-input" value={outcome} onChange={(e) => setOutcome(e.target.value)}>
              <option value="">Any</option>
              <option value="none">No report yet</option>
              {Object.entries(DELIVERY_OUTCOME_LABELS).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </select>
          </div>
          <Button type="submit">Search</Button>
        </form>
      </Card>
      <Card title="Emails" icon={<MailIcon />}>
        {result === 'loading' && <p className="pc-muted">Loading emails…</p>}
        {result !== 'loading' && result.kind === 'invalid_filter' && <Alert tone="warning">Enter a whole email address, or clear the recipient field.</Alert>}
        {result !== 'loading' && result.kind === 'forbidden' && <Alert tone="danger">Your roles do not include customer records.</Alert>}
        {result !== 'loading' && result.kind === 'failed' && <Alert tone="danger">The emails could not be loaded. Try again shortly.</Alert>}
        {loaded && loaded.messages.length === 0 && <p className="pc-muted">No emails match.</p>}
        {loaded && loaded.messages.length > 0 && (
          <div className="pc-table-scroll pc-table-scroll--stack">
            <table role="table" className="pc-table">
              <caption className="pc-visually-hidden">Emails, newest first</caption>
              <thead role="rowgroup">
                <tr role="row">
                  <th role="columnheader" scope="col">Email</th>
                  <th role="columnheader" scope="col">Queued</th>
                  <th role="columnheader" scope="col">Sending</th>
                  <th role="columnheader" scope="col">Delivery report</th>
                </tr>
              </thead>
              <tbody role="rowgroup">
                {loaded.messages.map((m) => (
                  <tr role="row" key={m.id}>
                    <td role="cell">
                      <span className="pc-table__primary">{templateLabel(m.template)}</span>
                      <br />
                      <span className="pc-small pc-muted">{m.provider !== null ? (PROVIDER_LABELS[m.provider] ?? m.provider) : 'Not sent yet'}</span>
                    </td>
                    <td data-label="Queued" role="cell">{formatWhen(m.createdAt)}</td>
                    <td data-label="Sending" role="cell">
                      {STATUS_LABELS[m.status] ?? m.status}
                      {m.sentAt !== null && <span className="pc-small pc-muted"> · {formatWhen(m.sentAt)}</span>}
                      {m.lastError !== null && <p className="pc-small pc-muted">{m.lastError}</p>}
                    </td>
                    <td data-label="Delivery report" role="cell">
                      {m.outcome === null ? (
                        <span className="pc-muted">{m.status === 'sent' ? 'No report yet' : '—'}</span>
                      ) : (
                        <>
                          <Badge tone={OUTCOME_TONES[m.outcome] ?? 'info'}>{DELIVERY_OUTCOME_LABELS[m.outcome] ?? m.outcome}</Badge>
                          {m.reason !== null && <span className="pc-small"> {REASON_LABELS[m.reason] ?? m.reason}</span>}
                          {m.outcomeAt !== null && <span className="pc-small pc-muted"> · {formatWhen(m.outcomeAt)}</span>}
                        </>
                      )}
                      {m.reports > 1 && (
                        <div>
                          <button type="button" className="pc-link-button" onClick={() => setOpen(open === m.id ? null : m.id)} aria-expanded={open === m.id}>
                            {open === m.id ? 'Hide history' : `All ${m.reports} reports`}
                          </button>
                          {open === m.id && <DeliveryHistory id={m.id} fetchImpl={fetchImpl} />}
                        </div>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {loaded?.nextBefore && (
          <Button variant="secondary" onClick={() => {
              setResult('loading');
              setFilters({ ...filters, before: loaded.nextBefore });
            }}>
            Older emails
          </Button>
        )}
      </Card>
    </>
  );
}

function DeliveryHistory({ id, fetchImpl }: { id: string; fetchImpl?: typeof fetch | undefined }) {
  const [events, setEvents] = useState<EmailDeliveryEvent[] | null | 'loading'>('loading');

  useEffect(() => {
    let active = true;
    void fetchEmailDeliveryEvents(id, fetchImpl).then((next) => {
      if (active) setEvents(next);
    });
    return () => {
      active = false;
    };
  }, [id, fetchImpl]);

  if (events === 'loading') return <p className="pc-small pc-muted">Loading reports…</p>;
  if (events === null) return <p className="pc-small pc-muted">The reports could not be loaded.</p>;
  return (
    <ol className="pc-small">
      {events.map((e, i) => (
        <li key={i}>
          {formatWhen(e.occurredAt)}: {DELIVERY_OUTCOME_LABELS[e.outcome] ?? e.outcome}
          {e.reason !== null ? ` (${REASON_LABELS[e.reason] ?? e.reason})` : ''}
        </li>
      ))}
    </ol>
  );
}
