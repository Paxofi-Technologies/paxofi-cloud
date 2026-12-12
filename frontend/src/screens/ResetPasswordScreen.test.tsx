import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { StrictMode } from 'react';
import { describe, expect, it, vi } from 'vitest';
import { ResetPasswordScreen } from './ResetPasswordScreen';
import { api, formCalls } from '../test/api';
import { fakeTurnstile } from '../test/turnstile';

const TOKEN = 'A'.repeat(20) + 'b_-'.repeat(7) + '12';
const NEW_PASSWORD = 'A brand new passphrase';

function body(fetchImpl: ReturnType<typeof api>, index = 0): unknown {
  return JSON.parse(String((formCalls(fetchImpl)[index] as [string, RequestInit])[1].body));
}

describe('ResetPasswordScreen: asking for a link (IAM-012, D-7)', () => {
  it('sends the address and gives the same answer whether or not an account exists', async () => {
    const user = userEvent.setup();
    const fetchImpl = api(202, { status: 'check_your_email' });
    render(<ResetPasswordScreen initialHash="" fetchImpl={fetchImpl} />);

    expect(screen.getByRole('heading', { name: 'Reset your password' })).toBeInTheDocument();
    await user.type(screen.getByLabelText('Email address'), ' ada@example.ng ');
    await user.click(screen.getByRole('button', { name: 'Send reset link' }));

    expect(await screen.findByText(/If an account uses that address/)).toBeInTheDocument();
    expect((formCalls(fetchImpl)[0] as [string, RequestInit])[0]).toBe('/api/v1/auth/password-reset/request');
    expect(body(fetchImpl)).toEqual({ email: 'ada@example.ng' });
    expect(screen.getByRole('button', { name: /Send reset link \(\d+s\)/ })).toBeDisabled();
  });

  it('checks the address before calling the API', async () => {
    const user = userEvent.setup();
    const fetchImpl = api(202);
    render(<ResetPasswordScreen initialHash="" fetchImpl={fetchImpl} />);

    await user.type(screen.getByLabelText('Email address'), 'not-an-email');
    await user.click(screen.getByRole('button', { name: 'Send reset link' }));

    expect(screen.getByText('Enter the email address you registered with.')).toBeInTheDocument();
    expect(formCalls(fetchImpl)).toHaveLength(0);
  });

  it('runs the bot check with its own action and sends the token', async () => {
    const fake = fakeTurnstile();
    const user = userEvent.setup();
    const fetchImpl = api(202, {}, {}, '0x4AAAAAAAsite');
    render(<ResetPasswordScreen initialHash="" fetchImpl={fetchImpl} />);

    await vi.waitFor(() => expect(fake.api.render).toHaveBeenCalledOnce());
    expect(fake.rendered[0]?.action).toBe('password_reset');
    await user.type(screen.getByLabelText('Email address'), 'ada@example.ng');
    await user.click(screen.getByRole('button', { name: 'Send reset link' }));
    expect(screen.getByText('Please complete the security check.')).toBeInTheDocument();
    expect(formCalls(fetchImpl)).toHaveLength(0);

    act(() => fake.solve('tok-7'));
    await user.click(screen.getByRole('button', { name: 'Send reset link' }));
    await vi.waitFor(() => expect(formCalls(fetchImpl)).toHaveLength(1));
    expect(body(fetchImpl)).toEqual({ email: 'ada@example.ng', turnstile_token: 'tok-7' });
    fake.uninstall();
  });

  it('explains a rate limit', async () => {
    const user = userEvent.setup();
    render(<ResetPasswordScreen initialHash="" fetchImpl={api(429, {}, { 'retry-after': '3600' })} />);

    await user.type(screen.getByLabelText('Email address'), 'ada@example.ng');
    await user.click(screen.getByRole('button', { name: 'Send reset link' }));

    expect(await screen.findByText(/Too many reset emails requested. Please try again in about an hour./)).toBeInTheDocument();
  });
});

describe('ResetPasswordScreen: choosing a new password (IAM-012, T-25)', () => {
  it('does not use the link until the customer submits, then sends it once with the password', async () => {
    const user = userEvent.setup();
    const fetchImpl = api(200, { status: 'password_reset' });
    render(
      <StrictMode>
        <ResetPasswordScreen initialHash={`#token=${TOKEN}`} fetchImpl={fetchImpl} />
      </StrictMode>,
    );

    expect(screen.getByRole('heading', { name: 'Choose a new password' })).toBeInTheDocument();
    expect(formCalls(fetchImpl)).toHaveLength(0);

    await user.type(screen.getByLabelText('New password'), NEW_PASSWORD);
    await user.type(screen.getByLabelText('Confirm new password'), NEW_PASSWORD);
    await user.click(screen.getByRole('button', { name: 'Change password' }));

    expect(await screen.findByRole('heading', { name: 'Password changed' })).toBeInTheDocument();
    expect(screen.getByText(/still need your authenticator app/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Continue to sign in' })).toHaveAttribute('href', '/sign-in');
    expect(formCalls(fetchImpl)).toHaveLength(1);
    expect((formCalls(fetchImpl)[0] as [string, RequestInit])[0]).toBe('/api/v1/auth/password-reset');
    expect(body(fetchImpl)).toEqual({ token: TOKEN, password: NEW_PASSWORD });
  });

  it('removes the token from the address bar and sends no Referer while open', () => {
    window.history.replaceState(null, '', `/reset-password#token=${TOKEN}`);
    const meta = document.createElement('meta');
    meta.name = 'referrer';
    meta.content = 'strict-origin-when-cross-origin';
    document.head.appendChild(meta);

    const { unmount } = render(<ResetPasswordScreen fetchImpl={api(200)} />);

    expect(screen.getByRole('heading', { name: 'Choose a new password' })).toBeInTheDocument();
    expect(window.location.hash).toBe('');
    expect(window.location.pathname).toBe('/reset-password');
    expect(meta.content).toBe('no-referrer');
    unmount();
    expect(meta.content).toBe('strict-origin-when-cross-origin');
    meta.remove();
  });

  it('checks the password rules and the confirmation before calling the API', async () => {
    const user = userEvent.setup();
    const fetchImpl = api(200);
    render(<ResetPasswordScreen initialHash={`#token=${TOKEN}`} fetchImpl={fetchImpl} />);

    await user.type(screen.getByLabelText('New password'), 'short');
    await user.click(screen.getByRole('button', { name: 'Change password' }));
    expect(screen.getByLabelText('New password')).toHaveAccessibleDescription('Use at least 12 characters. A short phrase works well.');

    await user.clear(screen.getByLabelText('New password'));
    await user.type(screen.getByLabelText('New password'), NEW_PASSWORD);
    await user.type(screen.getByLabelText('Confirm new password'), 'Something else entirely');
    await user.click(screen.getByRole('button', { name: 'Change password' }));
    expect(screen.getByText('The two passwords do not match.')).toBeInTheDocument();
    expect(formCalls(fetchImpl)).toHaveLength(0);
  });

  it('shows the server’s password problem, such as a breached password', async () => {
    const user = userEvent.setup();
    render(<ResetPasswordScreen initialHash={`#token=${TOKEN}`} fetchImpl={api(422, { code: 'validation_failed', errors: { password: 'breached' } })} />);

    await user.type(screen.getByLabelText('New password'), NEW_PASSWORD);
    await user.type(screen.getByLabelText('Confirm new password'), NEW_PASSWORD);
    await user.click(screen.getByRole('button', { name: 'Change password' }));

    expect(await screen.findByText(/appeared in a known data breach/)).toBeInTheDocument();
  });

  it('offers a new link when the API refuses the link', async () => {
    const user = userEvent.setup();
    render(<ResetPasswordScreen initialHash={`#token=${TOKEN}`} fetchImpl={api(400, { code: 'reset_link_invalid' })} />);

    await user.type(screen.getByLabelText('New password'), NEW_PASSWORD);
    await user.type(screen.getByLabelText('Confirm new password'), NEW_PASSWORD);
    await user.click(screen.getByRole('button', { name: 'Change password' }));

    expect(await screen.findByRole('heading', { name: 'This link can’t be used' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Send reset link' })).toBeEnabled();
  });

  it('treats a malformed token as a bad link without calling the API', () => {
    const fetchImpl = api(200);
    render(<ResetPasswordScreen initialHash="#token=<script>" fetchImpl={fetchImpl} />);

    expect(screen.getByRole('heading', { name: 'This link can’t be used' })).toBeInTheDocument();
    expect(formCalls(fetchImpl)).toHaveLength(0);
  });
});
