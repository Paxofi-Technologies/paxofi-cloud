import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import { CancelMfaResetScreen } from './CancelMfaResetScreen';
import { api, formCalls } from '../test/api';

const TOKEN = 'A'.repeat(20) + 'b_-'.repeat(7) + '12';

describe('CancelMfaResetScreen (IAM-013, §6.35, T-79)', () => {
  it('sends nothing until the button is pressed, then cancels the removal', async () => {
    const user = userEvent.setup();
    const fetchImpl = api(200, { status: 'mfa_reset_cancelled' });
    render(<CancelMfaResetScreen initialHash={`#token=${TOKEN}`} fetchImpl={fetchImpl} />);

    expect(formCalls(fetchImpl)).toHaveLength(0);
    await user.click(screen.getByRole('button', { name: 'Cancel the removal' }));

    expect(await screen.findByRole('heading', { name: 'Removal cancelled' })).toBeInTheDocument();
    const [path, init] = formCalls(fetchImpl)[0] as [string, RequestInit];
    expect(path).toBe('/api/v1/auth/mfa-reset/cancel');
    expect(JSON.parse(String(init.body))).toEqual({ token: TOKEN });
  });

  it('says a used link cannot be used', async () => {
    const user = userEvent.setup();
    render(<CancelMfaResetScreen initialHash={`#token=${TOKEN}`} fetchImpl={api(400, { code: 'mfa_reset_link_invalid' })} />);

    await user.click(screen.getByRole('button', { name: 'Cancel the removal' }));

    expect(await screen.findByText(/already been used, or the removal was already cancelled or done/)).toBeInTheDocument();
  });

  it('offers no button for a link without a usable token', () => {
    render(<CancelMfaResetScreen initialHash="#token=short" fetchImpl={api(200)} />);

    expect(screen.getByText('This link has already been used or has expired.')).toBeInTheDocument();
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
  });
});
