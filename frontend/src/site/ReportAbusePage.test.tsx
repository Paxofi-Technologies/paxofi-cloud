import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { App } from '../App';
import nginx from '../../../docker/production/nginx.conf?raw';
import robots from '../../public/robots.txt?raw';

/** THREAT-MODEL-ABUSE-REPORTS.md AB-1 to AB-5, the public page. */
const json = (status: number, body: unknown, headers: Record<string, string> = {}) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json', ...headers } });

function show(state: () => Promise<Response>, post: () => Response = () => json(201, { reference: 'A-ABCD2345' })) {
  const fetchImpl = vi.fn((url: string, init?: RequestInit) => {
    if (url === '/api/v1/abuse-reports') return init?.method === 'POST' ? Promise.resolve(post()) : state();
    return Promise.resolve(json(404, {}));
  });
  render(<App path="/report-abuse" fetchImpl={fetchImpl as unknown as typeof fetch} navigate={vi.fn()} />);
  return fetchImpl;
}
const open = () => Promise.resolve(json(200, { open: true }));

async function fill(user: ReturnType<typeof userEvent.setup>) {
  await user.type(await screen.findByLabelText('Address to report'), 'https://evil.example/pay');
  await user.selectOptions(screen.getByLabelText('What is it about?'), 'phishing');
  await user.type(screen.getByLabelText('What happened?'), 'It copies my bank.');
  await user.type(screen.getByLabelText('Your name'), 'Ada');
  await user.type(screen.getByLabelText('Your email address'), 'ada@example.test');
  await user.click(screen.getByRole('button', { name: 'Send report' }));
}

describe('ReportAbusePage', () => {
  it.each([
    ['is off', () => Promise.resolve(json(200, { open: false }))],
    ['answers with an error', () => Promise.resolve(json(503, {}))],
    ['answers with something else', () => Promise.resolve(json(200, { open: 'yes' }))],
    ['cannot be reached', () => Promise.reject(new Error('offline'))],
  ])('gives the email address when the form %s', async (_, state) => {
    show(state);
    expect(await screen.findByRole('link', { name: 'abuse@paxofi.com' })).toHaveAttribute('href', 'mailto:abuse@paxofi.com');
    expect(screen.queryByRole('button', { name: 'Send report' })).toBeNull();
  });

  it('sends a report and shows its reference', async () => {
    const user = userEvent.setup();
    const fetchImpl = show(open);
    await fill(user);
    expect(await screen.findByText('A-ABCD2345')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Send report' })).toBeNull();
    const body = fetchImpl.mock.calls.find(([, init]) => init?.method === 'POST')?.[1]?.body;
    expect(JSON.parse(String(body))).toEqual({ kind: 'phishing', address: 'https://evil.example/pay', details: 'It copies my bank.', name: 'Ada', email: 'ada@example.test' });
  });

  it('marks what is wrong and keeps what was typed', async () => {
    const user = userEvent.setup();
    show(open, () => json(422, { code: 'validation_failed', errors: { address: 'invalid', email: 'invalid' } }));
    await fill(user);
    expect(await screen.findByText('Please check the marked fields.')).toBeInTheDocument();
    expect(screen.getByLabelText('Address to report')).toBeInvalid();
    expect(screen.getByLabelText('Your email address')).toBeInvalid();
    expect(screen.getByLabelText('What happened?')).toHaveValue('It copies my bank.');
  });

  it('says when to try again after too many', async () => {
    const user = userEvent.setup();
    show(open, () => json(429, { code: 'too_many_requests' }, { 'retry-after': '3600' }));
    await fill(user);
    expect(await screen.findByText(/Too many reports in a short time.*abuse@paxofi\.com/)).toBeInTheDocument();
  });

  it('is served with its own title, and search engines may see its form', () => {
    expect(nginx).toContain('|report-abuse|');
    expect(robots).toContain('Allow: /api/v1/abuse-reports$');
  });
});
