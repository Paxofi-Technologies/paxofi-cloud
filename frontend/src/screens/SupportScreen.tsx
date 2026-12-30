import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, RichTextField, SelectField, SupportMessages, TextField } from '../components';
import { LifebuoyIcon, ListIcon, MailIcon } from '../components/icons';
import { formatWhen } from '../lib/activity';
import {
  closeTicket,
  DEPARTMENTS,
  fetchTicket,
  fetchTickets,
  labelOf,
  MESSAGE_MAX,
  openTicket,
  PRIORITIES,
  replyToTicket,
  STATUSES,
  SUBJECT_MAX,
  type SupportFailure,
  type SupportService,
  type SupportWrite,
  type Ticket,
  type TicketDetail,
} from '../lib/support';

export interface SupportScreenProps {
  csrfToken: string;
  fetchImpl?: typeof fetch | undefined;
  /** Whether the role may open, answer and close tickets; the server refuses otherwise. */
  canManage: boolean;
}

const NEVER_SEND = 'Never send us a password, a card number, a sign-in code or a transfer code. We will never ask for one.';

function Status({ status }: { status: string }) {
  const known = STATUSES[status];
  return <Badge tone={known?.tone ?? 'neutral'}>{known?.label ?? status}</Badge>;
}

/** A customer's support tickets (THREAT-MODEL-SUPPORT.md): the list, a new one, and one with its messages. */
export function SupportScreen({ csrfToken, fetchImpl, canManage }: SupportScreenProps) {
  const [view, setView] = useState<'list' | 'new' | { id: string }>('list');
  const [data, setData] = useState<{ tickets: Ticket[]; services: SupportService[] } | null>(null);
  const [failed, setFailed] = useState(false);
  // A ticket just opened is shown from the answer, without asking for it again.
  const [opened, setOpened] = useState<TicketDetail | null>(null);

  useEffect(() => {
    if (view !== 'list') return;
    let active = true;
    void fetchTickets(fetchImpl).then((next) => {
      if (!active) return;
      setData(next);
      setFailed(next === null);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl, view]);

  if (typeof view === 'object') {
    return <TicketView key={view.id} id={view.id} initial={opened} csrfToken={csrfToken} fetchImpl={fetchImpl} canManage={canManage} onBack={() => setView('list')} />;
  }
  if (view === 'new') {
    return (
      <NewTicketForm
        services={data?.services ?? []}
        csrfToken={csrfToken}
        fetchImpl={fetchImpl}
        onCancel={() => setView('list')}
        onOpened={(ticket) => {
          setOpened(ticket);
          setView({ id: ticket.ticket.id });
        }}
      />
    );
  }

  return (
    <div className="pc-stack">
      <div className="pc-page-header">
        <div>
          <h1>Support</h1>
          <p className="pc-muted">Write to our team about your domains, hosting or payments. We answer here and tell you by email.</p>
        </div>
        {canManage && <Button onClick={() => setView('new')}>New ticket</Button>}
      </div>
      {failed && <Alert tone="danger">Your tickets could not be loaded. Try again in a moment.</Alert>}
      {data === null && !failed && (
        <p className="pc-muted" role="status">
          Loading…
        </p>
      )}
      {data !== null && (
        <Card title="Your tickets" icon={<LifebuoyIcon />}>
          {data.tickets.length === 0 ? (
            <p className="pc-muted">You have no tickets yet.</p>
          ) : (
            <ul className="pc-lines">
              {data.tickets.map((t) => (
                <li key={t.id} className="pc-row-between">
                  <div>
                    <button
                      type="button"
                      className="pc-link-button pc-ticket-title"
                      onClick={() => {
                        setOpened(null);
                        setView({ id: t.id });
                      }}
                    >
                      {t.subject}
                    </button>
                    <p className="pc-small pc-muted">
                      {t.reference}, {labelOf(DEPARTMENTS, t.department)}
                      {t.service && `, ${t.service.name}`}. Last message {formatWhen(t.lastMessageAt)}
                    </p>
                  </div>
                  <Status status={t.status} />
                </li>
              ))}
            </ul>
          )}
        </Card>
      )}
    </div>
  );
}

function NewTicketForm({ services, csrfToken, fetchImpl, onCancel, onOpened }: { services: SupportService[]; csrfToken: string; fetchImpl?: typeof fetch | undefined; onCancel: () => void; onOpened: (ticket: TicketDetail) => void }) {
  const [department, setDepartment] = useState('technical');
  const [priority, setPriority] = useState('normal');
  const [service, setService] = useState('');
  const [subject, setSubject] = useState('');
  const [message, setMessage] = useState('');
  const [problem, setProblem] = useState<SupportFailure | null>(null);
  const [sending, setSending] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    const about = services.find((s) => `${s.type}:${s.id}` === service);
    setSending(true);
    const result = await openTicket({ department, priority, subject, message, service_type: about?.type ?? null, service_id: about?.id ?? null }, csrfToken, fetchImpl);
    setSending(false);
    if (result.kind === 'ok') onOpened(result.data);
    else setProblem(result.failure);
  }

  return (
    <div className="pc-stack">
      <div className="pc-page-header">
        <div>
          <h1>New ticket</h1>
          <p className="pc-muted">Tell us what happened and what you expected. The more exact, the faster we can help.</p>
        </div>
      </div>
      <Card title="Your message" icon={<MailIcon />}>
        <form className="pc-stack" onSubmit={(e) => void submit(e)} noValidate>
          <Alert tone="info">{NEVER_SEND}</Alert>
          <div className="pc-form-grid">
            <SelectField label="Department" value={department} onChange={setDepartment} options={DEPARTMENTS} error={problem?.fields.department} />
            <SelectField label="How urgent is it?" value={priority} onChange={setPriority} options={PRIORITIES} hint="Urgent is for a website or email that does not work." error={problem?.fields.priority} />
          </div>
          {services.length > 0 && (
            <SelectField
              label="What is it about? (optional)"
              value={service}
              onChange={setService}
              options={[['', 'Nothing in particular'], ...services.map((s) => [`${s.type}:${s.id}`, `${s.name} (${s.type === 'hosting' ? 'hosting' : 'domain'})`] as const)]}
              error={problem?.fields.service}
            />
          )}
          <TextField label="Subject" value={subject} onChange={(e) => setSubject(e.target.value)} maxLength={SUBJECT_MAX} autoComplete="off" error={problem?.fields.subject} />
          <RichTextField label="Message" value={message} onChange={setMessage} size="long" maxLength={MESSAGE_MAX} error={problem?.fields.message} />
          {problem && <Alert tone="danger">{problem.message}</Alert>}
          <div className="pc-row">
            <Button type="submit" loading={sending}>
              Send
            </Button>
            <Button variant="secondary" onClick={onCancel}>
              Cancel
            </Button>
          </div>
        </form>
      </Card>
    </div>
  );
}

function TicketView({ id, initial, csrfToken, fetchImpl, canManage, onBack }: { id: string; initial: TicketDetail | null; csrfToken: string; fetchImpl?: typeof fetch | undefined; canManage: boolean; onBack: () => void }) {
  const [data, setData] = useState<TicketDetail | null>(initial);
  const [failed, setFailed] = useState(false);
  const [notice, setNotice] = useState<string | null>(initial === null ? null : 'We received your ticket. We answer here and tell you by email.');
  const [message, setMessage] = useState('');
  const [problem, setProblem] = useState<SupportFailure | null>(null);
  const [busy, setBusy] = useState<'reply' | 'close' | null>(null);

  useEffect(() => {
    if (initial !== null) return;
    let active = true;
    void fetchTicket(id, fetchImpl).then((next) => {
      if (!active) return;
      setData(next);
      setFailed(next === null);
    });
    return () => {
      active = false;
    };
  }, [id, initial, fetchImpl]);

  async function write(what: 'reply' | 'close', action: () => Promise<SupportWrite>, done: string) {
    setBusy(what);
    setProblem(null);
    setNotice(null);
    const result = await action();
    setBusy(null);
    if (result.kind === 'error') {
      setProblem(result.failure);
      return;
    }
    setData(result.data);
    setNotice(done);
    if (what === 'reply') setMessage('');
  }

  const ticket = data?.ticket;
  const closed = ticket?.status === 'closed';

  return (
    <div className="pc-stack">
      <div className="pc-page-header">
        <div>
          <h1>{ticket?.subject ?? 'Ticket'}</h1>
          {ticket && (
            <p className="pc-muted">
              {ticket.reference}, {labelOf(DEPARTMENTS, ticket.department)}
              {ticket.service && `, ${ticket.service.name}`}. Opened {formatWhen(ticket.createdAt)}
            </p>
          )}
        </div>
        <Button variant="secondary" onClick={onBack}>
          All tickets
        </Button>
      </div>
      {failed && <Alert tone="danger">This ticket could not be loaded. Try again in a moment.</Alert>}
      {data === null && !failed && (
        <p className="pc-muted" role="status">
          Loading…
        </p>
      )}
      {notice && <Alert tone="success">{notice}</Alert>}
      {data !== null && (
        <>
          <Card title="Messages" icon={<ListIcon />} actions={<Status status={data.ticket.status} />}>
            <SupportMessages messages={data.messages} label="Messages" />
          </Card>
          {canManage && (
            <Card title={closed ? 'Write again' : 'Your answer'} icon={<MailIcon />}>
              <form
                className="pc-stack"
                noValidate
                onSubmit={(e) => {
                  e.preventDefault();
                  void write('reply', () => replyToTicket(id, message, csrfToken, fetchImpl), 'Your message was sent.');
                }}
              >
                {closed && <p className="pc-muted">This ticket is closed. Writing here opens it again.</p>}
                <RichTextField label="Message" value={message} onChange={setMessage} maxLength={MESSAGE_MAX} hint={NEVER_SEND} error={problem?.fields.message} />
                {problem && <Alert tone="danger">{problem.message}</Alert>}
                <div className="pc-row">
                  <Button type="submit" loading={busy === 'reply'} disabled={busy !== null}>
                    Send
                  </Button>
                  {!closed && (
                    <Button variant="secondary" loading={busy === 'close'} disabled={busy !== null} onClick={() => void write('close', () => closeTicket(id, csrfToken, fetchImpl), 'The ticket is closed. Write in it if you need us again.')}>
                      It is solved, close it
                    </Button>
                  )}
                </div>
              </form>
            </Card>
          )}
        </>
      )}
    </div>
  );
}
