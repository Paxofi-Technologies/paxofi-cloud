import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import { EmailChangeLinkScreen } from './EmailChangeLinkScreen';
import { api, formCalls } from '../test/api';

const TOKEN = 'A'.repeat(20) + 'b_-'.repeat(7) + '12';

describe('EmailChangeLinkScreen (IAM-015, §6.34, T-25)', () => {
  it('sends nothing until the button is pressed, then confirms the new address', async () => {
    const user = userEvent.setup();
    const fetchImpl = api(200, { status: 'email_changed' });
    render(<EmailChangeLinkScreen mode="confirm" initialHash={`#token=${TOKEN}`} fetchImpl={fetchImpl} />);

    expect(formCalls(fetchImpl)).toHaveLength(0);
    await user.click(screen.getByRole('button', { name: 'Confirm new email' }));

    expect(await screen.findByRole('heading', { name: 'Sign-in email changed' })).toBeInTheDocument();
    const [path, init] = formCalls(fetchImpl)[0] as [string, RequestInit];
    expect(path).toBe('/api/v1/auth/email-change/confirm');
    expect(JSON.parse(String(init.body))).toEqual({ token: TOKEN });
  });

  it('undoes the change and sends the customer to choose a new password', async () => {
    const user = userEvent.setup();
    const fetchImpl = api(200, { status: 'email_change_reverted' });
    render(<EmailChangeLinkScreen mode="revert" initialHash={`#token=${TOKEN}`} fetchImpl={fetchImpl} />);

    await user.click(screen.getByRole('button', { name: 'Undo the change' }));

    expect(await screen.findByRole('heading', { name: 'Change undone' })).toBeInTheDocument();
    expect((formCalls(fetchImpl)[0] as [string, RequestInit])[0]).toBe('/api/v1/auth/email-change/revert');
    expect(screen.getByRole('link', { name: 'Choose a new password' })).toHaveAttribute('href', '/reset-password');
  });

  it('says a used or expired link cannot be used', async () => {
    const user = userEvent.setup();
    const fetchImpl = api(400, { code: 'email_change_link_invalid' });
    render(<EmailChangeLinkScreen mode="confirm" initialHash={`#token=${TOKEN}`} fetchImpl={fetchImpl} />);

    await user.click(screen.getByRole('button', { name: 'Confirm new email' }));

    expect(await screen.findByText('This link has already been used or has expired.')).toBeInTheDocument();
  });

  it('says when the new address was taken in the meantime', async () => {
    const user = userEvent.setup();
    const fetchImpl = api(409, { code: 'email_unavailable' });
    render(<EmailChangeLinkScreen mode="confirm" initialHash={`#token=${TOKEN}`} fetchImpl={fetchImpl} />);

    await user.click(screen.getByRole('button', { name: 'Confirm new email' }));

    expect(await screen.findByText(/can no longer be used for this account. Nothing was changed./)).toBeInTheDocument();
  });

  it('offers no button for a link without a usable token', () => {
    render(<EmailChangeLinkScreen mode="revert" initialHash="#token=short" fetchImpl={api(200)} />);

    expect(screen.getByText('This link has already been used or has expired.')).toBeInTheDocument();
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
  });
});
