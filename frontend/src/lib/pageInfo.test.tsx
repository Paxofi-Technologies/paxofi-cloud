import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import HTML from '../../index.html?raw';
import { App } from '../App';
import { HOME_TITLE, pageInfo, SITE_DESCRIPTION } from './pageInfo';

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
const answering = (status: number, body: unknown) =>
  vi.fn((path: string) => Promise.resolve(path === '/api/v1/auth/session' ? json(status, body) : json(503, {}))) as unknown as typeof fetch;
const signedIn = (permissions: string[]) => answering(200, { identity: { full_name: 'Ada Okafor', email: 'ada@example.ng' }, csrf_token: 'csrf-123', role: 'owner', permissions });
const description = () => document.querySelector('meta[name="description"]')?.getAttribute('content');
/** React sets the title just after it shows the page, so a heading can be found a moment before it. */
const titled = (title: string) => waitFor(() => expect(document.title).toBe(title));

describe('page titles and descriptions (WCAG 2.4.2)', () => {
  beforeEach(() => {
    document.title = 'PaxofiCloud';
    const meta = document.createElement('meta');
    meta.name = 'description';
    document.head.append(meta);
  });
  afterEach(() => document.querySelector('meta[name="description"]')?.remove());

  it('names every public page differently', () => {
    const paths = ['/search', '/prices', '/report-abuse', '/register', '/sign-in', '/reset-password', '/verify-email', '/confirm-email-change', '/revert-email-change', '/cancel-mfa-reset', '/legal/terms', '/legal/privacy', '/legal/acceptable-use', '/legal/refunds', '/legal/cookies'];
    const titles = paths.map((path) => pageInfo(path)?.title);
    expect(titles).not.toContain(undefined);
    expect(new Set(titles).size).toBe(paths.length);
    expect(pageInfo('/billing')).toBeNull();
    expect(pageInfo('/constructor')).toBeNull();
  });

  it('puts the title and description of a public page in the document', () => {
    render(<App path="/legal/privacy" fetchImpl={answering(401, {})} navigate={vi.fn()} />);
    expect(document.title).toBe('Privacy Policy | PaxofiCloud');
    expect(description()).toBe('The Privacy Policy of PaxofiCloud, a service of Paxofi Technologies.');
  });

  it('gives the home page its own title', async () => {
    render(<App path="/" fetchImpl={answering(401, {})} navigate={vi.fn()} />);
    await screen.findByRole('heading', { level: 1, name: 'Claim your place on the internet' });
    await titled(HOME_TITLE);
    expect(description()).toBe(SITE_DESCRIPTION);
  });

  it('follows the page inside the portal', async () => {
    render(<App path="/" fetchImpl={signedIn(['orders.view', 'domains.view', 'billing.view'])} navigate={vi.fn()} />);
    await screen.findByRole('heading', { name: 'Welcome back, Ada' });
    await titled('Dashboard | PaxofiCloud');
    await userEvent.click(screen.getByRole('button', { name: 'Security' }));
    await titled('Security | PaxofiCloud');
    window.history.replaceState(null, '', '/');
  });

  it('names the page that is shown, not one the role may not open', async () => {
    render(<App path="/billing" fetchImpl={signedIn(['domains.view'])} navigate={vi.fn()} />);
    await screen.findByRole('heading', { name: 'Welcome back, Ada' });
    await titled('Dashboard | PaxofiCloud');
  });

  it('keeps index.html, which link previews read without scripts, in the same words', () => {
    expect(HTML.split(`content="${SITE_DESCRIPTION}"`)).toHaveLength(3);
  });
});
