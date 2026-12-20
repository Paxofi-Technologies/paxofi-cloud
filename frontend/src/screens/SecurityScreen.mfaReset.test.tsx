import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { SecurityScreen } from './SecurityScreen';

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

function server(scheduledFor: string | null, cancel: () => Response = () => json(200, { status: 'mfa_reset_cancelled' })) {
  return vi.fn((path: string, init?: RequestInit) => {
    const key = `${init?.method ?? 'GET'} ${path}`;
    if (key === 'GET /api/v1/account/mfa') return Promise.resolve(json(200, { totp_enabled: true, recovery_codes_left: 10 }));
    if (key === 'GET /api/v1/account/mfa/reset') return Promise.resolve(json(200, { reset_scheduled_for: scheduledFor }));
    if (key === 'POST /api/v1/account/mfa/reset/cancel') return Promise.resolve(cancel());
    return Promise.resolve(json(404, { code: 'route_not_found' }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

describe('SecurityScreen: a two-step reset scheduled by support (IAM-013, §6.35)', () => {
  it('warns about a waiting reset and cancels it with the session CSRF token', async () => {
    const user = userEvent.setup();
    const fetchImpl = server('2026-12-21T09:00:00+00:00');
    render(<SecurityScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);

    expect(await screen.findByText('Support scheduled the removal of two-step verification.')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Cancel the removal' }));

    expect(await screen.findByText(/was cancelled. Nothing changed./)).toBeInTheDocument();
    const posts = (fetchImpl.mock.calls as [string, RequestInit][]).filter(([, i]) => i.method === 'POST');
    expect(posts).toHaveLength(1);
    const [path, init] = posts[0] ?? ['', {}];
    expect(path).toBe('/api/v1/account/mfa/reset/cancel');
    expect((init.headers as Record<string, string>)['X-CSRF-Token']).toBe('csrf-1');
  });

  it('shows nothing when no reset is waiting', async () => {
    render(<SecurityScreen csrfToken="csrf-1" fetchImpl={server(null)} />);

    expect(await screen.findByRole('button', { name: 'Change sign-in email' })).toBeInTheDocument();
    expect(screen.queryByText(/Support scheduled the removal/)).not.toBeInTheDocument();
  });

  it('keeps the warning and explains when the cancel fails', async () => {
    const user = userEvent.setup();
    render(<SecurityScreen csrfToken="csrf-1" fetchImpl={server('2026-12-21T09:00:00+00:00', () => json(403, { code: 'csrf_token_invalid' }))} />);

    await user.click(await screen.findByRole('button', { name: 'Cancel the removal' }));

    expect(await screen.findByText('Your session has ended. Please sign in again.')).toBeInTheDocument();
    expect(screen.getByText('Support scheduled the removal of two-step verification.')).toBeInTheDocument();
  });
});
