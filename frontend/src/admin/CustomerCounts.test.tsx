import { render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { CustomerCountsSection, footnote } from './CustomerCounts';

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

const COUNTS = {
  customers: 1240,
  new_this_month: 37,
  paid: 512,
  suspended: 2,
  unconfirmed: 18,
  test_left_out: 1,
  month_start: '2026-11-30T23:00:00+00:00',
  counted_at: '2026-12-31T00:30:00+00:00',
};

const respond = (status: number, body: unknown) => vi.fn(() => Promise.resolve(json(status, body))) as unknown as typeof fetch;

describe('CustomerCountsSection (identity §6.38)', () => {
  it('shows the counts, with this month named in Lagos and what is left out', async () => {
    const fetchImpl = respond(200, COUNTS);
    render(<CustomerCountsSection fetchImpl={fetchImpl} />);

    const list = within(await screen.findByRole('list', { name: 'Customer counts' }));
    expect(list.getAllByRole('listitem')).toHaveLength(4);
    expect(within(list.getByText('Customers').closest('[role="listitem"]') as HTMLElement).getByText('1,240')).toBeInTheDocument();
    expect(within(list.getByText('New in December').closest('[role="listitem"]') as HTMLElement).getByText('37')).toBeInTheDocument();
    expect(within(list.getByText('Have paid for an order').closest('[role="listitem"]') as HTMLElement).getByText('512')).toBeInTheDocument();
    expect(within(list.getByText('Email not confirmed yet').closest('[role="listitem"]') as HTMLElement).getByText('18')).toBeInTheDocument();
    expect(screen.getByText('Customers are sign-ups with a confirmed email. Staff are never counted. 2 suspended customers are included. 1 test account is left out.')).toBeInTheDocument();
    expect(fetchImpl).toHaveBeenCalledWith('/admin-api/v1/customer-counts', expect.anything());
  });

  it('names the month in Lagos, which starts an hour before midnight UTC', async () => {
    render(<CustomerCountsSection fetchImpl={respond(200, { ...COUNTS, counted_at: '2026-12-31T23:30:00+00:00' })} />);

    expect(await screen.findByText('New in January')).toBeInTheDocument();
  });

  it('says when the counts could not be read, and never shows zero for them', async () => {
    render(<CustomerCountsSection fetchImpl={respond(500, {})} />);

    expect(await screen.findByRole('alert')).toHaveTextContent('We could not count customers just now.');
    expect(screen.queryByRole('list', { name: 'Customer counts' })).not.toBeInTheDocument();
  });

  it('treats a malformed answer as a failure', async () => {
    render(<CustomerCountsSection fetchImpl={respond(200, { ...COUNTS, paid: -1 })} />);

    expect(await screen.findByRole('alert')).toBeInTheDocument();
  });

  it('shows nothing to staff the server refuses', async () => {
    const { container } = render(<CustomerCountsSection fetchImpl={respond(403, { type: 'permission_denied' })} />);

    await vi.waitFor(() => expect(container).toBeEmptyDOMElement());
  });

  it('leaves out the suspended and test sentences when there are none', () => {
    expect(footnote(0, 0)).toBe('Customers are sign-ups with a confirmed email. Staff are never counted.');
    expect(footnote(1, 3)).toBe('Customers are sign-ups with a confirmed email. Staff are never counted. 1 suspended customer is included. 3 test accounts are left out.');
  });
});
