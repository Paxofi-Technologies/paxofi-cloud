import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { AbuseReportsPage } from './AbuseReports';
import type { StaffSession } from './adminApi';

const SESSION: StaffSession = { id: 'b'.repeat(32), fullName: 'Bola', email: 'bola@paxofi.test', roles: ['abuse'], permissions: ['service.suspend.abuse'], signIn: { password: true, passkeys: 0 }, csrfToken: 'csrf-1' };
const ID = 'c'.repeat(32);
const ORDER = 'd'.repeat(32);
const REPORT = { id: ID, reference: 'A-ABCD2345', kind: 'phishing', address: 'https://login.shop.example/bank', state: 'open', created_at: '2027-01-13T09:00:00Z', due_at: '2027-01-13T10:00:00Z', overdue: true };
const detail = (over: Record<string, unknown> = {}) => ({
  report: { ...REPORT, details: '<img src=x> copies https://bank.example', reporter: { name: 'Ada', email: 'ada@example.test' }, entered_by: null, taken_by: null, taken_at: null, closed_by: null, closed_at: null, result: null, note: null, ...over },
  ours: [
    { type: 'domain', name: 'shop.example', order_id: ORDER },
    { type: 'hosting', name: 'shop.example', order_id: null },
  ],
});
const R = '/admin-api/v1/abuse-reports';

function show(answers: Record<string, { status: number; body: unknown }> = {}) {
  const all: typeof answers = { [`GET ${R}`]: { status: 200, body: { reports: [REPORT], more: false, counts: { open: 7, taken: 5, overdue: 3 } } }, [`GET ${R}/detail`]: { status: 200, body: detail() }, ...answers };
  const fetchImpl = vi.fn((url: string, init?: RequestInit) => {
    const answer = all[`${init?.method ?? 'GET'} ${url.split('?')[0] ?? ''}`] ?? { status: 500, body: {} };
    return Promise.resolve(new Response(JSON.stringify(answer.body), { status: answer.status, headers: { 'content-type': 'application/json' } }));
  });
  const onOpenOrder = vi.fn();
  const view = render(<AbuseReportsPage session={SESSION} fetchImpl={fetchImpl as unknown as typeof fetch} onOpenOrder={onOpenOrder} />);
  const sent = (url: string) => fetchImpl.mock.calls.filter(([u, init]) => u === url && init?.method === 'POST').map(([, init]) => JSON.parse(String(init?.body)) as unknown);
  return { fetchImpl, onOpenOrder, sent, ...view };
}

describe('AbuseReportsPage (THREAT-MODEL-ABUSE-REPORTS.md)', () => {
  it('lists reports with their counts, and asks for what is filtered', async () => {
    const user = userEvent.setup();
    const { fetchImpl } = show();
    const row = within(await screen.findByRole('table')).getAllByRole('row')[1];
    expect(row).toHaveTextContent('Fake website or phishing');
    expect(row).toHaveTextContent('Past its target');
    for (const n of ['7', '5', '3']) expect(screen.getByText(n)).toBeInTheDocument();
    await user.selectOptions(screen.getByLabelText('State'), 'taken');
    await user.type(screen.getByLabelText('Search'), ' shop.example ');
    await user.click(screen.getByRole('button', { name: 'Search' }));
    expect(fetchImpl.mock.calls.at(-1)?.[0]).toBe(`${R}?state=taken&page=1&search=shop.example`);
  });

  it('shows what was reported as text and never as a link (AB-8), and opens the order of what is ours', async () => {
    const user = userEvent.setup();
    const { container, onOpenOrder } = show();
    await user.click(await screen.findByRole('button', { name: 'Fake website or phishing' }));
    expect(await screen.findByText('https://login.shop.example/bank')).toBeInTheDocument();
    expect(screen.getByText('<img src=x> copies https://bank.example')).toBeInTheDocument();
    expect(container.querySelectorAll('a, img')).toHaveLength(0);
    expect(screen.getByText(/stop it on Hosting accounts/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Open the order of shop.example' }));
    expect(onOpenOrder).toHaveBeenCalledWith(ORDER);
  });

  it('takes a report and closes it with a result and a note', async () => {
    const user = userEvent.setup();
    const { sent } = show({
      [`POST ${R}/take`]: { status: 200, body: detail({ state: 'taken', overdue: false, taken_by: 'Bola', taken_at: '2027-01-13T09:30:00Z' }) },
      [`POST ${R}/close`]: { status: 200, body: detail({ state: 'closed', overdue: false, taken_by: 'Bola', taken_at: '2027-01-13T09:30:00Z', closed_by: 'Bola', closed_at: '2027-01-13T09:40:00Z', result: 'acted', note: 'Hosting stopped.' }) },
    });
    await user.click(await screen.findByRole('button', { name: 'Fake website or phishing' }));
    await user.click(await screen.findByRole('button', { name: 'Take it' }));
    expect(await screen.findByText(/Taken by Bola/)).toBeInTheDocument();
    expect(sent(`${R}/take`)).toEqual([{ id: ID }]);
    expect(screen.getByRole('button', { name: 'Close report' })).toBeDisabled();
    await user.selectOptions(screen.getByLabelText('Result'), 'acted');
    await user.type(screen.getByLabelText('Note'), 'Hosting stopped.');
    await user.click(screen.getByRole('button', { name: 'Close report' }));
    expect(await screen.findByText('We acted on it')).toBeInTheDocument();
    expect(sent(`${R}/close`)).toEqual([{ id: ID, result: 'acted', note: 'Hosting stopped.' }]);
    expect(screen.queryByRole('button', { name: 'Close report' })).toBeNull();
  });

  it('says so when somebody else closed it first', async () => {
    const user = userEvent.setup();
    show({ [`POST ${R}/take`]: { status: 409, body: { code: 'report_closed' } } });
    await user.click(await screen.findByRole('button', { name: 'Fake website or phishing' }));
    await user.click(await screen.findByRole('button', { name: 'Take it' }));
    expect(await screen.findByText(/Somebody has closed this report already/)).toBeInTheDocument();
  });

  it('adds a report that came by email, and shows what is missing', async () => {
    const user = userEvent.setup();
    const refused = show({ [`POST ${R}`]: { status: 422, body: { code: 'validation_failed', errors: { address: 'required' } } } });
    await user.click(await screen.findByRole('button', { name: 'Add a report' }));
    await user.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Add report' }));
    expect(await screen.findByText('Enter the address you want to report.')).toBeInTheDocument();
    refused.unmount();
    const { sent } = show({ [`POST ${R}`]: { status: 200, body: detail({ entered_by: 'Bola' }) } });
    await user.click(await screen.findByRole('button', { name: 'Add a report' }));
    const dialog = within(screen.getByRole('dialog'));
    await user.type(dialog.getByLabelText('Address to report'), 'shop.example');
    await user.type(dialog.getByLabelText('Who sent it'), 'Registrar');
    await user.click(dialog.getByRole('button', { name: 'Add report' }));
    expect(await screen.findByText('https://login.shop.example/bank')).toBeInTheDocument();
    expect(sent(R)).toEqual([{ kind: '', address: 'shop.example', details: '', name: 'Registrar', email: '' }]);
  });
});
