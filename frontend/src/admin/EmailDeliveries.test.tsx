import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { EmailDeliveriesPage } from './EmailDeliveries';

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

const ROW = {
  id: 'a'.repeat(32),
  template: 'verify-email',
  status: 'sent',
  provider: 'brevo',
  attempts: 1,
  last_error: null,
  created_at: '2026-12-11T09:00:00Z',
  sent_at: '2026-12-11T09:00:02Z',
  reports: 2,
  outcome: 'hard_bounce',
  reason: 'invalid_address',
  outcome_at: '2026-12-11T09:00:05Z',
};

describe('EmailDeliveriesPage (email threat model E-15)', () => {
  it('lists sent email with the latest delivery report and its history', async () => {
    const fetchImpl = vi.fn((url: string) =>
      Promise.resolve(
        url.includes('/events')
          ? json(200, { events: [{ provider: 'brevo', outcome: 'deferred', reason: null, occurred_at: '2026-12-11T09:00:03Z', received_at: '2026-12-11T09:00:04Z' }] })
          : json(200, { messages: [ROW], next_before: null }),
      ),
    ) as unknown as typeof fetch;
    render(<EmailDeliveriesPage fetchImpl={fetchImpl} />);

    expect(await screen.findByText('Verify email')).toBeInTheDocument();
    const table = within(screen.getByRole('table'));
    expect(table.getByText('Brevo API')).toBeInTheDocument();
    expect(table.getByText('Hard bounce')).toBeInTheDocument();
    expect(screen.getByText(/the address does not exist/)).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'All 2 reports' }));
    expect(await table.findByText(/Delayed/)).toBeInTheDocument();
  });

  it('sends the recipient filter to the server and explains a bad address', async () => {
    const fetchImpl = vi.fn((url: string) => Promise.resolve(url.includes('email=') ? json(422, { error: { code: 'invalid_filter' } }) : json(200, { messages: [], next_before: null }))) as unknown as typeof fetch;
    render(<EmailDeliveriesPage fetchImpl={fetchImpl} />);
    expect(await screen.findByText('No emails match.')).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText('Recipient'), { target: { value: 'ada@example' } });
    fireEvent.click(screen.getByRole('button', { name: 'Search' }));

    expect(await screen.findByText(/Enter a whole email address/)).toBeInTheDocument();
    expect(vi.mocked(fetchImpl).mock.calls.some(([url]) => String(url).includes('email=ada%40example'))).toBe(true);
  });

  it('says when the member may not see customer records', async () => {
    render(<EmailDeliveriesPage fetchImpl={vi.fn(() => Promise.resolve(json(403, { error: { code: 'permission_denied' } }))) as unknown as typeof fetch} />);
    expect(await screen.findByText('Your roles do not include customer records.')).toBeInTheDocument();
  });
});
