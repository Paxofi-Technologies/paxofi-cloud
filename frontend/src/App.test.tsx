import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { App, returnPath } from './App';

const OWNER_PERMISSIONS = ['orders.view', 'domains.view', 'billing.view', 'payments.make', 'orders.place', 'orders.cancel', 'domains.manage', 'account.billing_details', 'hosting.view', 'hosting.manage'];
const SESSION = { identity: { full_name: 'Ada Okafor', email: 'ada@example.ng' }, csrf_token: 'csrf-123', role: 'owner', permissions: OWNER_PERMISSIONS };

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
}

describe('App routing and session (§6.11)', () => {
  it('shows password reset without a session, as linked from the emails', () => {
    const fetchImpl = vi.fn(() => Promise.resolve(json(200, { turnstile_site_key: null }))) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
    render(<App path="/reset-password" fetchImpl={fetchImpl} navigate={vi.fn()} />);

    expect(screen.getByRole('heading', { name: 'Reset your password' })).toBeInTheDocument();
    expect((fetchImpl.mock.calls as [string][]).map(([path]) => path)).not.toContain('/api/v1/auth/session');
  });

  it('shows a visitor at / the public landing page, after the session call and only the public price reads (PW-4)', async () => {
    const navigate = vi.fn();
    const fetchImpl = vi.fn(() => Promise.resolve(json(401, { code: 'not_signed_in' }))) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
    render(<App path="/" fetchImpl={fetchImpl} navigate={navigate} />);

    expect(await screen.findByRole('heading', { level: 1, name: 'Claim your place on the internet' })).toBeInTheDocument();
    expect(navigate).not.toHaveBeenCalled();
    expect(screen.queryByText(/Welcome back/)).not.toBeInTheDocument();
    await vi.waitFor(() => expect(fetchImpl).toHaveBeenCalledTimes(3));
    expect((fetchImpl.mock.calls as [string][]).map(([path]) => path).sort()).toEqual(['/api/v1/auth/session', '/api/v1/catalogue', '/api/v1/domains/prices']);
  });

  it('still sends a visitor at a portal page to the sign-in page', async () => {
    const navigate = vi.fn();
    const fetchImpl = vi.fn(() => Promise.resolve(json(401, { code: 'not_signed_in' }))) as unknown as typeof fetch;
    render(<App path="/billing" fetchImpl={fetchImpl} navigate={navigate} />);

    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith('/sign-in?next=%2Fbilling'));
    expect(screen.queryByText(/Welcome back/)).not.toBeInTheDocument();
  });

  it('shows the portal with the real name when signed in, and signs out with the CSRF token', async () => {
    const navigate = vi.fn();
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(path === '/api/v1/auth/session' ? json(200, SESSION) : new Response(null, { status: 204 })),
    ) as unknown as typeof fetch & ReturnType<typeof vi.fn>;
    render(<App path="/" fetchImpl={fetchImpl} navigate={navigate} />);

    expect(await screen.findByRole('heading', { name: 'Welcome back, Ada' })).toBeInTheDocument();
    expect(screen.getByText('Ada Okafor')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Account menu, Ada Okafor' }));
    await userEvent.click(screen.getByRole('button', { name: 'Sign out' }));
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith('/sign-in'));
    const signOutCall = (fetchImpl.mock.calls as [string, RequestInit][]).find(([path]) => path === '/api/v1/auth/sign-out');
    expect(signOutCall).toBeDefined();
    const [, init] = signOutCall as [string, RequestInit];
    expect((init.headers as Record<string, string>)['X-CSRF-Token']).toBe('csrf-123');
  });

  it('offers a retry when the API cannot be reached', async () => {
    const fetchImpl = vi
      .fn()
      .mockRejectedValueOnce(new TypeError('offline'))
      .mockResolvedValueOnce(json(200, SESSION))
      // Everything the dashboard asks for afterwards is still down.
      .mockImplementation(() => Promise.resolve(json(503, {}))) as unknown as typeof fetch;
    render(<App path="/" fetchImpl={fetchImpl} navigate={vi.fn()} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Try again' }));
    expect(await screen.findByRole('heading', { name: 'Welcome back, Ada' })).toBeInTheDocument();
  });

  it('opens the sign-in page at /sign-in and goes to the portal after signing in', async () => {
    const navigate = vi.fn();
    const fetchImpl = vi.fn(() => Promise.resolve(json(200, { status: 'signed_in', csrf_token: 'x' }))) as unknown as typeof fetch;
    render(<App path="/sign-in" fetchImpl={fetchImpl} navigate={navigate} />);

    await userEvent.type(screen.getByLabelText('Email address'), 'ada@example.ng');
    await userEvent.type(screen.getByLabelText('Password'), 'correct horse battery');
    await userEvent.click(screen.getByRole('button', { name: 'Sign in' }));
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith('/'));
  });

  it('shows the two-step banner only when it is off, and the button opens Security', async () => {
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(
        path === '/api/v1/auth/session'
          ? json(200, SESSION)
          : path === '/api/v1/account/mfa'
            ? json(200, { totp_enabled: false, recovery_codes_left: 0 })
            : json(404, {}),
      ),
    ) as unknown as typeof fetch;
    render(<App path="/" fetchImpl={fetchImpl} navigate={vi.fn()} />);

    await userEvent.click(await screen.findByRole('button', { name: /^Turn on two-step verification/ }));
    expect(await screen.findByRole('heading', { name: 'Security' })).toBeInTheDocument();
  });

  it('hides the banner when two-step verification is already on', async () => {
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(path === '/api/v1/auth/session' ? json(200, SESSION) : json(200, { totp_enabled: true, recovery_codes_left: 10 })),
    ) as unknown as typeof fetch;
    render(<App path="/" fetchImpl={fetchImpl} navigate={vi.fn()} />);

    expect(await screen.findByRole('heading', { name: 'Welcome back, Ada' })).toBeInTheDocument();
    await vi.waitFor(() => expect(fetchImpl).toHaveBeenCalledWith('/api/v1/account/mfa', expect.anything()));
    expect(screen.queryByText('Protect your account')).not.toBeInTheDocument();
  });

  it('opens the page in the address bar, so refresh and links in emails land on it', async () => {
    window.history.replaceState(null, '', '/security');
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(path === '/api/v1/auth/session' ? json(200, SESSION) : path === '/api/v1/account/mfa' ? json(200, { totp_enabled: true, recovery_codes_left: 10 }) : json(200, { sessions: [], events: [] })),
    ) as unknown as typeof fetch;
    render(<App path="/security" fetchImpl={fetchImpl} navigate={vi.fn()} />);

    expect(await screen.findByRole('heading', { name: 'Security' })).toBeInTheDocument();
    expect(screen.queryByText(/Welcome back/)).not.toBeInTheDocument();
  });

  it('has a DNS page of its own in the menu', async () => {
    window.history.replaceState(null, '', '/');
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(path === '/api/v1/auth/session' ? json(200, SESSION) : path === '/api/v1/account/mfa' ? json(200, { totp_enabled: true, recovery_codes_left: 10 }) : json(200, { domains: [] })),
    ) as unknown as typeof fetch;
    render(<App path="/" fetchImpl={fetchImpl} navigate={vi.fn()} />);
    await userEvent.click(await screen.findByRole('button', { name: 'DNS' }));
    expect(await screen.findByRole('heading', { name: 'DNS' })).toBeInTheDocument();
    expect(window.location.pathname).toBe('/dns');
  });

  it('hides what a read-only member cannot do and keeps them off those pages (THREAT-MODEL-IDENTITY §6.33)', async () => {
    window.history.replaceState(null, '', '/domains');
    const readOnly = { ...SESSION, role: 'read_only', permissions: ['orders.view', 'domains.view', 'billing.view'] };
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(path === '/api/v1/auth/session' ? json(200, readOnly) : path === '/api/v1/account/mfa' ? json(200, { totp_enabled: true, recovery_codes_left: 10 }) : json(200, { orders: [] })),
    ) as unknown as typeof fetch;
    render(<App path="/domains" fetchImpl={fetchImpl} navigate={vi.fn()} />);

    expect(await screen.findByRole('heading', { name: 'Welcome back, Ada' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Register a domain' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Domains$/ })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^Billing$/ })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /cart/i })).not.toBeInTheDocument();
  });

  it('keeps the address in step with the page and follows back/forward', async () => {
    window.history.replaceState(null, '', '/');
    const fetchImpl = vi.fn((path: string) =>
      Promise.resolve(path === '/api/v1/auth/session' ? json(200, SESSION) : path === '/api/v1/account/mfa' ? json(200, { totp_enabled: true, recovery_codes_left: 10 }) : json(200, { sessions: [], events: [] })),
    ) as unknown as typeof fetch;
    render(<App path="/" fetchImpl={fetchImpl} navigate={vi.fn()} />);

    await screen.findByRole('heading', { name: 'Welcome back, Ada' });
    await userEvent.click(screen.getByRole('button', { name: /Security/ }));
    expect(await screen.findByRole('heading', { name: 'Security' })).toBeInTheDocument();
    expect(window.location.pathname).toBe('/security');

    window.history.replaceState(null, '', '/');
    act(() => {
      window.dispatchEvent(new PopStateEvent('popstate'));
    });
    expect(await screen.findByRole('heading', { name: 'Welcome back, Ada' })).toBeInTheDocument();
  });

  it('sends a signed-out visitor to sign-in and back to the page they asked for', async () => {
    const navigate = vi.fn();
    const fetchImpl = vi.fn(() => Promise.resolve(json(401, { code: 'not_signed_in' }))) as unknown as typeof fetch;
    render(<App path="/security" fetchImpl={fetchImpl} navigate={navigate} />);
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith('/sign-in?next=%2Fsecurity'));
  });

  it('returns to the requested page after signing in', async () => {
    const navigate = vi.fn();
    const fetchImpl = vi.fn(() => Promise.resolve(json(200, { status: 'signed_in', csrf_token: 'x' }))) as unknown as typeof fetch;
    render(<App path="/sign-in" search="?next=%2Fsecurity" fetchImpl={fetchImpl} navigate={navigate} />);

    await userEvent.type(screen.getByLabelText('Email address'), 'ada@example.ng');
    await userEvent.type(screen.getByLabelText('Password'), 'correct horse battery');
    await userEvent.click(screen.getByRole('button', { name: 'Sign in' }));
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith('/security'));
  });

  it('opens the payment return page at the address the gateway sends the customer back to (PY-10)', async () => {
    const id = 'f'.repeat(32);
    window.history.replaceState(null, '', `/billing/payments/${id}`);
    const fetchImpl = vi.fn((path: string) => {
      if (path === '/api/v1/auth/session') return Promise.resolve(json(200, SESSION));
      if (path === '/api/v1/payments/check' || path.startsWith('/api/v1/payments/detail'))
        return Promise.resolve(json(200, { payment: { id, gateway: 'paystack', state: 'succeeded', amount: 1000, currency: 'NGN', invoice_number: 'PXC-2026-000001', order_id: 'c'.repeat(32), checkout_url: null, failure_reason: null } }));
      return Promise.resolve(json(200, { totp_enabled: true, recovery_codes_left: 10 }));
    }) as unknown as typeof fetch;
    render(<App path={`/billing/payments/${id}`} fetchImpl={fetchImpl} />);

    expect(await screen.findByText(/Payment received/)).toBeInTheDocument();
    expect(window.location.pathname).toBe(`/billing/payments/${id}`);
    window.history.replaceState(null, '', '/');
  });

  it('sends a signed-out customer coming back from the gateway to sign in, then back to the payment', async () => {
    const id = 'f'.repeat(32);
    const navigate = vi.fn();
    const fetchImpl = vi.fn(() => Promise.resolve(json(401, {}))) as unknown as typeof fetch;
    render(<App path={`/billing/payments/${id}`} fetchImpl={fetchImpl} navigate={navigate} />);

    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(`/sign-in?next=${encodeURIComponent(`/billing/payments/${id}`)}`));
  });

  it('only returns to known portal pages after sign-in (no open redirect)', () => {
    expect(returnPath('?next=%2Fsecurity')).toBe('/security');
    expect(returnPath('?next=%2Fdomains')).toBe('/domains');
    expect(returnPath('')).toBe('/');
    expect(returnPath(`?next=${encodeURIComponent('/billing/payments/' + 'a'.repeat(32))}`)).toBe('/billing/payments/' + 'a'.repeat(32));
    for (const bad of ['//evil.example', 'https://evil.example/security', '/security/../..', '/\\evil.example', 'javascript:alert(1)', '/sign-in', '/billing/payments/' + 'A'.repeat(32), '/billing/payments/abc', '/billing/payments/' + 'a'.repeat(32) + '/x']) {
      expect(returnPath(`?next=${encodeURIComponent(bad)}`)).toBe('/');
    }
  });
});
