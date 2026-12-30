import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Badge, Button, Card, Checkbox, Modal, SelectField, SupportMessages, TextAreaField, TextField } from '../components';
import { ClockIcon, LifebuoyIcon, ListIcon, MailIcon, SearchIcon, SlidersIcon, UserIcon } from '../components/icons';
import { formatWhen } from '../lib/activity';
import type { ApiResult } from '../lib/api';
import { DEPARTMENTS, labelOf, MESSAGE_MAX, PRIORITIES, STATUSES, supportFailure, type SupportFailure } from '../lib/support';
import {
  changeTicket,
  fetchAdminTicket,
  fetchAdminTickets,
  parseAdminTicket,
  removeSupportReply,
  saveSupportReply,
  type AdminTicket,
  type AdminTicketDetail,
  type AdminTicketFilters,
  type AdminTicketList,
  type SavedReply,
  type StaffSession,
} from './adminApi';

const REFUSED: Readonly<Record<string, string>> = {
  permission_denied: 'Your roles do not allow this.',
  saved_reply_not_found: 'That saved answer no longer exists. Refresh the page.',
  title_taken: 'There is a saved answer with this name already.',
};

function failure(result: ApiResult): SupportFailure {
  const known = result.kind === 'rejected' ? REFUSED[result.code] : undefined;
  return known === undefined ? supportFailure(result) : { message: known, fields: {} };
}

function Status({ ticket }: { ticket: AdminTicket }) {
  const known = STATUSES[ticket.status];
  return ticket.overdue ? <Badge tone="danger">Past its target</Badge> : <Badge tone={known?.tone ?? 'neutral'}>{known?.label ?? ticket.status}</Badge>;
}

const FIRST: AdminTicketFilters = { status: 'open', department: '', assigned: '', search: '', page: 1 };

/** The support desk (THREAT-MODEL-SUPPORT.md SU-7 to SU-11). The server checks `ticket.reply` again on every request. */
export function SupportPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const [filters, setFilters] = useState(FIRST);
  const [search, setSearch] = useState('');
  const [version, setVersion] = useState(0);
  const [data, setData] = useState<AdminTicketList | null>(null);
  const [failed, setFailed] = useState(false);
  const [open, setOpen] = useState<string | null>(null);

  useEffect(() => {
    if (open !== null) return;
    let active = true;
    void fetchAdminTickets(filters, fetchImpl).then((next) => {
      if (!active) return;
      if (next !== null) setData(next);
      setFailed(next === null);
    });
    return () => {
      active = false;
    };
  }, [filters, fetchImpl, version, open]);

  const filter = (change: Partial<AdminTicketFilters>) => setFilters((f) => ({ ...f, page: 1, ...change }));

  if (open !== null) {
    return <TicketPage key={open} id={open} session={session} members={data?.members ?? []} savedReplies={data?.savedReplies ?? []} fetchImpl={fetchImpl} onBack={() => setOpen(null)} />;
  }

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Support</h1>
          <p className="pc-muted">Customers’ tickets, the one whose answer is due first at the top. Tickets you open are recorded in the audit log.</p>
        </div>
      </div>
      {data && (
        <Card title="Waiting for us" icon={<ClockIcon />}>
          <dl className="pc-counts">
            <div>
              <dt>Open</dt>
              <dd>{data.counts.open}</dd>
            </div>
            <div>
              <dt>Nobody responsible</dt>
              <dd>{data.counts.unassigned}</dd>
            </div>
            <div>
              <dt>Past their target</dt>
              <dd>{data.counts.overdue}</dd>
            </div>
          </dl>
        </Card>
      )}
      <Card title="Find tickets" icon={<SearchIcon />}>
        <form
          className="pc-admin__filters"
          onSubmit={(e) => {
            e.preventDefault();
            filter({ search: search.trim() });
          }}
        >
          <SelectField label="State" value={filters.status} onChange={(status) => filter({ status })} options={Object.entries(STATUSES).map(([value, s]) => [value, s.label] as const)} />
          <SelectField label="Department" value={filters.department} onChange={(department) => filter({ department })} options={[['', 'All'], ...DEPARTMENTS]} />
          <SelectField
            label="Responsible"
            value={filters.assigned}
            onChange={(assigned) => filter({ assigned })}
            options={[
              ['', 'Anybody'],
              ['me', 'Me'],
              ['nobody', 'Nobody yet'],
            ]}
          />
          <TextField label="Search" hint="A ticket number such as S-ABCD2345, or the customer’s full email address" value={search} onChange={(e) => setSearch(e.target.value)} maxLength={254} autoComplete="off" spellCheck={false} />
          <Button type="submit">Search</Button>
        </form>
      </Card>
      <Card title="Tickets" icon={<LifebuoyIcon />}>
        {failed && <Alert tone="danger">The tickets could not be loaded. Try again shortly.</Alert>}
        {data === null && !failed && <p className="pc-muted">Loading tickets…</p>}
        {data !== null && (
          <>
            {data.tickets.length === 0 ? (
              <p className="pc-muted">No tickets match.</p>
            ) : (
              <div className="pc-table-scroll pc-table-scroll--stack">
                <table role="table" className="pc-table">
                  <caption className="pc-visually-hidden">Tickets</caption>
                  <thead role="rowgroup">
                    <tr role="row">
                      <th role="columnheader" scope="col">Ticket</th>
                      <th role="columnheader" scope="col">Customer</th>
                      <th role="columnheader" scope="col">Department</th>
                      <th role="columnheader" scope="col">Priority</th>
                      <th role="columnheader" scope="col">First answer due</th>
                      <th role="columnheader" scope="col">State</th>
                    </tr>
                  </thead>
                  <tbody role="rowgroup">
                    {data.tickets.map((t) => (
                      <tr role="row" key={t.id}>
                        <td role="cell">
                          <button type="button" className="pc-link-button pc-ticket-title" onClick={() => setOpen(t.id)}>
                            {t.subject}
                          </button>
                          <br />
                          <span className="pc-muted">{t.reference}</span>
                        </td>
                        <td data-label="Customer" role="cell">{t.customer}</td>
                        <td data-label="Department" role="cell">{labelOf(DEPARTMENTS, t.department)}</td>
                        <td data-label="Priority" role="cell">{labelOf(PRIORITIES, t.priority)}</td>
                        <td data-label="First answer due" role="cell">{t.firstAnsweredAt === null ? formatWhen(t.answerDueAt) : 'Answered'}</td>
                        <td data-label="State" role="cell">
                          <Status ticket={t} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
            <nav className="pc-admin__row" aria-label="Ticket pages">
              <Button variant="secondary" disabled={filters.page <= 1} onClick={() => setFilters((f) => ({ ...f, page: f.page - 1 }))}>
                Previous
              </Button>
              <Button variant="secondary" disabled={!data.more} onClick={() => setFilters((f) => ({ ...f, page: f.page + 1 }))}>
                Next
              </Button>
            </nav>
          </>
        )}
      </Card>
      {data && <SavedReplies replies={data.savedReplies} csrfToken={session.csrfToken} fetchImpl={fetchImpl} onChanged={() => setVersion((v) => v + 1)} />}
    </>
  );
}

function SavedReplies({ replies, csrfToken, fetchImpl, onChanged }: { replies: SavedReply[]; csrfToken: string; fetchImpl?: typeof fetch | undefined; onChanged: () => void }) {
  const [editing, setEditing] = useState<{ id: string | null; title: string; body: string } | null>(null);
  const [problem, setProblem] = useState<SupportFailure | null>(null);
  const [busy, setBusy] = useState(false);

  async function write(action: () => Promise<ApiResult>) {
    setBusy(true);
    const result = await action();
    setBusy(false);
    if (result.kind !== 'ok') {
      setProblem(failure(result));
      return;
    }
    setEditing(null);
    onChanged();
  }

  function edit(reply: { id: string | null; title: string; body: string } | null) {
    setProblem(null);
    setEditing(reply);
  }

  return (
    <Card
      title="Saved answers"
      icon={<ListIcon />}
      subtitle="Texts every member can put into an answer and change before sending."
      actions={
        <Button size="sm" variant="secondary" onClick={() => edit({ id: null, title: '', body: '' })}>
          Add
        </Button>
      }
    >
      {replies.length === 0 ? (
        <p className="pc-muted">None yet.</p>
      ) : (
        <ul className="pc-lines">
          {replies.map((r) => (
            <li key={r.id} className="pc-row-between">
              <span>{r.title}</span>
              <Button size="sm" variant="secondary" aria-label={`Change ${r.title}`} onClick={() => edit(r)}>
                Change
              </Button>
            </li>
          ))}
        </ul>
      )}
      <Modal open={editing !== null} title={editing?.id === null ? 'New saved answer' : 'Change saved answer'} onClose={() => edit(null)}>
        {editing && (
          <form
            className="pc-stack"
            noValidate
            onSubmit={(e) => {
              e.preventDefault();
              void write(() => saveSupportReply(editing, csrfToken, fetchImpl));
            }}
          >
            <TextField label="Name" value={editing.title} onChange={(e) => setEditing({ ...editing, title: e.target.value })} maxLength={80} autoComplete="off" error={problem?.fields.title} />
            <TextAreaField label="Text" value={editing.body} onChange={(body) => setEditing({ ...editing, body })} rows={8} maxLength={MESSAGE_MAX} error={problem?.fields.body} />
            {problem && <Alert tone="danger">{problem.message}</Alert>}
            <div className="pc-modal__actions">
              {editing.id !== null && (
                <Button variant="danger" disabled={busy} onClick={() => void write(() => removeSupportReply(editing.id ?? '', csrfToken, fetchImpl))}>
                  Remove
                </Button>
              )}
              <Button type="submit" loading={busy}>
                Save
              </Button>
            </div>
          </form>
        )}
      </Modal>
    </Card>
  );
}

type Write = (action: 'reply' | 'note' | 'sort' | 'close', body: Record<string, unknown>, done: string) => Promise<boolean>;

function TicketPage({ id, session, members, savedReplies, fetchImpl, onBack }: { id: string; session: StaffSession; members: { id: string; name: string }[]; savedReplies: SavedReply[]; fetchImpl?: typeof fetch | undefined; onBack: () => void }) {
  const [data, setData] = useState<AdminTicketDetail | null>(null);
  const [failed, setFailed] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);
  const [problem, setProblem] = useState<(SupportFailure & { of: string }) | null>(null);
  const [busy, setBusy] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    void fetchAdminTicket(id, fetchImpl).then((next) => {
      if (!active) return;
      setData(next);
      setFailed(next === null);
    });
    return () => {
      active = false;
    };
  }, [id, fetchImpl]);

  const write: Write = async (action, body, done) => {
    setBusy(action);
    setProblem(null);
    setNotice(null);
    const result = await changeTicket(action, { id, ...body }, session.csrfToken, fetchImpl);
    setBusy(null);
    if (result.kind !== 'ok') {
      setProblem({ ...failure(result), of: action });
      return false;
    }
    const next = parseAdminTicket(result.data);
    if (next !== null) setData(next);
    setNotice(done);
    return true;
  };

  const ticket = data?.ticket;
  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>{ticket?.subject ?? 'Ticket'}</h1>
          {ticket && (
            <p className="pc-muted">
              {ticket.reference}, opened {formatWhen(ticket.createdAt)}
            </p>
          )}
        </div>
        <Button variant="secondary" onClick={onBack}>
          All tickets
        </Button>
      </div>
      {failed && <Alert tone="danger">This ticket could not be loaded. Try again shortly.</Alert>}
      {data === null && !failed && <p className="pc-muted">Loading ticket…</p>}
      {notice && <Alert tone="success">{notice}</Alert>}
      {problem && <Alert tone="danger">{problem.message}</Alert>}
      {data !== null && ticket !== undefined && (
        <>
          <Card title="Customer" icon={<UserIcon />} actions={<Status ticket={ticket} />}>
            <p>
              {data.customer.name}
              {data.customer.email !== '' && <span className="pc-muted"> {data.customer.email}</span>}
            </p>
            {ticket.service && (
              <p className="pc-muted">
                About the {ticket.service.type === 'hosting' ? 'hosting' : 'domain'} {ticket.service.name}
              </p>
            )}
            {ticket.firstAnsweredAt === null && ticket.status !== 'closed' && <p className="pc-muted">First answer due {formatWhen(ticket.answerDueAt)}</p>}
          </Card>
          <Card title="Messages" icon={<LifebuoyIcon />}>
            <SupportMessages messages={data.messages} label="Messages" />
          </Card>
          <Answer savedReplies={savedReplies} busy={busy} error={problem?.of === 'reply' ? problem.fields.message : undefined} closed={ticket.status === 'closed'} write={write} />
          <Notes notes={data.notes} busy={busy} error={problem?.of === 'note' ? problem.fields.message : undefined} write={write} />
          <Sorting key={`${ticket.department} ${ticket.priority} ${ticket.assignedTo ?? ''}`} ticket={ticket} members={members} busy={busy} write={write} />
        </>
      )}
    </>
  );
}

function Answer({ savedReplies, busy, error, closed, write }: { savedReplies: SavedReply[]; busy: string | null; error: string | undefined; closed: boolean; write: Write }) {
  const [message, setMessage] = useState('');
  const [close, setClose] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (await write('reply', { message, close }, close ? 'Your answer was sent and the ticket is closed.' : 'Your answer was sent.')) {
      setMessage('');
      setClose(false);
    }
  }

  return (
    <Card title="Answer the customer" icon={<MailIcon />} subtitle="The customer sees it from “PaxofiCloud support”, not from you by name.">
      <form className="pc-stack" onSubmit={(e) => void submit(e)} noValidate>
        {savedReplies.length > 0 && (
          <SelectField
            label="Saved answer"
            hint="Added to the end of what you wrote."
            value=""
            onChange={(chosen) => {
              const body = savedReplies.find((r) => r.id === chosen)?.body;
              if (body !== undefined) setMessage((m) => (m.trim() === '' ? body : `${m.trimEnd()}\n\n${body}`).slice(0, MESSAGE_MAX));
            }}
            options={[['', 'Choose one'], ...savedReplies.map((r) => [r.id, r.title] as const)]}
          />
        )}
        <TextAreaField label="Answer" value={message} onChange={setMessage} rows={8} maxLength={MESSAGE_MAX} hint="Never ask for a password, a card number, a sign-in code or a transfer code." error={error} />
        <Checkbox label="This solves it: close the ticket" checked={close} onChange={(e) => setClose(e.target.checked)} />
        <div className="pc-row">
          <Button type="submit" loading={busy === 'reply'} disabled={busy !== null}>
            Send answer
          </Button>
          {!closed && (
            <Button variant="secondary" loading={busy === 'close'} disabled={busy !== null} onClick={() => void write('close', {}, 'The ticket is closed.')}>
              Close without an answer
            </Button>
          )}
        </div>
      </form>
    </Card>
  );
}

function Notes({ notes, busy, error, write }: { notes: AdminTicketDetail['notes']; busy: string | null; error: string | undefined; write: Write }) {
  const [message, setMessage] = useState('');

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (await write('note', { message }, 'The note was added.')) setMessage('');
  }

  return (
    <Card title="Notes for staff" icon={<ListIcon />} subtitle="The customer never sees these.">
      {notes.length > 0 && <SupportMessages messages={notes} label="Notes" />}
      <form className="pc-stack" onSubmit={(e) => void submit(e)} noValidate>
        <TextAreaField label="New note" value={message} onChange={setMessage} rows={3} maxLength={MESSAGE_MAX} error={error} />
        <div className="pc-row">
          <Button type="submit" variant="secondary" loading={busy === 'note'} disabled={busy !== null}>
            Add note
          </Button>
        </div>
      </form>
    </Card>
  );
}

function Sorting({ ticket, members, busy, write }: { ticket: AdminTicket; members: { id: string; name: string }[]; busy: string | null; write: Write }) {
  const [department, setDepartment] = useState(ticket.department);
  const [priority, setPriority] = useState(ticket.priority);
  // Someone who may not answer any more cannot stay responsible, so they show as nobody.
  const [assignedTo, setAssignedTo] = useState(members.some((m) => m.id === ticket.assignedTo) ? (ticket.assignedTo ?? '') : '');

  return (
    <Card title="Who takes care of it" icon={<SlidersIcon />}>
      <form
        className="pc-stack"
        onSubmit={(e) => {
          e.preventDefault();
          void write('sort', { department, priority, assigned_to: assignedTo === '' ? null : assignedTo }, 'Saved.');
        }}
      >
        <div className="pc-form-grid">
          <SelectField label="Department" value={department} onChange={setDepartment} options={DEPARTMENTS} />
          <SelectField label="Priority" value={priority} onChange={setPriority} options={PRIORITIES} hint="A new priority sets a new time for the first answer." />
          <SelectField label="Responsible" value={assignedTo} onChange={setAssignedTo} options={[['', 'Nobody yet'], ...members.map((m) => [m.id, m.name] as const)]} />
        </div>
        <div className="pc-row">
          <Button type="submit" variant="secondary" loading={busy === 'sort'} disabled={busy !== null}>
            Save
          </Button>
        </div>
      </form>
    </Card>
  );
}
