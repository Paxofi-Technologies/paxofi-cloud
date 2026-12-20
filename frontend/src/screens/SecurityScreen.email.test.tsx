import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { SecurityScreen } from './SecurityScreen';

function json(status: number, body: unknown, headers: Record<string, string> = {}) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json', ...headers } });
}

function server(mfaOn: boolean, change: () => Response) {
  return vi.fn((path: string, init?: RequestInit) => {
    const key = `${init?.method ?? 'GET'} ${path}`;
    if (key === 'GET /api/v1/account/mfa') return Promise.resolve(json(200, { totp_enabled: mfaOn, recovery_codes_left: mfaOn ? 10 : 0 }));
    if (key === 'POST /api/v1/account/email') return Promise.resolve(change());
    return Promise.resolve(json(404, { code: 'route_not_found' }));
  }) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
}

function sent(fetchImpl: ReturnType<typeof vi.fn>): { body: unknown; csrf: string | undefined }[] {
  return (fetchImpl.mock.calls as [string, RequestInit][])
    .filter(([p, i]) => p === '/api/v1/account/email' && i.method === 'POST')
    .map(([, i]) => ({ body: JSON.parse(String(i.body)), csrf: (i.headers as Record<string, string>)['X-CSRF-Token'] }));
}

async function open(user: ReturnType<typeof userEvent.setup>) {
  await user.click(await screen.findByRole('button', { name: 'Change sign-in email' }));
}

describe('SecurityScreen: change of sign-in email (IAM-015, §6.34)', () => {
  it('sends the new address with the password and gives the same answer for any address (T-71)', async () => {
    const user = userEvent.setup();
    const fetchImpl = server(false, () => json(202, { status: 'check_new_email' }));
    render(<SecurityScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);

    await open(user);
    expect(screen.queryByLabelText('Verification code')).not.toBeInTheDocument();
    await user.type(screen.getByLabelText('New email address'), ' ada.new@example.com ');
    await user.type(screen.getByLabelText('Password'), 'correct horse battery');
    await user.click(screen.getByRole('button', { name: 'Send confirmation link' }));

    expect(await screen.findByText(/If ada.new@example.com can be used, we have sent it a confirmation link/)).toBeInTheDocument();
    expect(sent(fetchImpl)).toEqual([{ body: { email: 'ada.new@example.com', password: 'correct horse battery' }, csrf: 'csrf-1' }]);
    expect(screen.queryByLabelText('Password')).not.toBeInTheDocument();
  });

  it('asks for the app code when two-step is on, or a recovery code instead', async () => {
    const user = userEvent.setup();
    const fetchImpl = server(true, () => json(202, { status: 'check_new_email' }));
    render(<SecurityScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);

    await open(user);
    await user.type(screen.getByLabelText('New email address'), 'new@example.com');
    await user.type(screen.getByLabelText('Password'), 'pw');
    await user.click(screen.getByRole('button', { name: 'Send confirmation link' }));
    expect(screen.getByText('Enter the 6-digit code from your app.')).toBeInTheDocument();
    expect(sent(fetchImpl)).toHaveLength(0);

    await user.click(screen.getByRole('button', { name: 'Use a recovery code instead' }));
    await user.type(screen.getByLabelText('Recovery code'), 'AAAA-BBBB-CCCC-DDDD');
    await user.click(screen.getByRole('button', { name: 'Send confirmation link' }));

    await screen.findByText(/we have sent it a confirmation link/);
    expect(sent(fetchImpl)[0]?.body).toEqual({ email: 'new@example.com', password: 'pw', recovery_code: 'AAAA-BBBB-CCCC-DDDD' });
  });

  it('checks the address before calling the API', async () => {
    const user = userEvent.setup();
    const fetchImpl = server(false, () => json(202, {}));
    render(<SecurityScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);

    await open(user);
    await user.type(screen.getByLabelText('New email address'), 'not-an-email');
    await user.type(screen.getByLabelText('Password'), 'pw');
    await user.click(screen.getByRole('button', { name: 'Send confirmation link' }));

    expect(screen.getByText('Enter the new email address.')).toBeInTheDocument();
    expect(sent(fetchImpl)).toHaveLength(0);
  });

  it.each([
    [json(422, { code: 'validation_failed', errors: { password: 'incorrect' } }), 'That password is not right.'],
    [json(422, { code: 'validation_failed', errors: { email: 'unchanged' } }), 'That is already your sign-in email.'],
    [json(409, { code: 'email_change_cooldown' }), /once the 48-hour undo period has ended/],
    [json(429, { code: 'too_many_attempts' }, { 'retry-after': '120' }), /Too many attempts/],
  ])('explains a refusal in plain words', async (response, message) => {
    const user = userEvent.setup();
    const fetchImpl = server(false, () => response);
    render(<SecurityScreen csrfToken="csrf-1" fetchImpl={fetchImpl} />);

    await open(user);
    await user.type(screen.getByLabelText('New email address'), 'new@example.com');
    await user.type(screen.getByLabelText('Password'), 'pw');
    await user.click(screen.getByRole('button', { name: 'Send confirmation link' }));

    expect(await screen.findByText(message)).toBeInTheDocument();
  });
});
