import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { ExistingDomainDialog } from './ExistingDomainDialog';

const CLAIM = 'a'.repeat(32);
const answer = (status: number, body: unknown, headers: Record<string, string> = {}) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json', ...headers } });

function show(...answers: Response[]) {
  const fetchImpl = vi.fn<(path: string, init?: RequestInit) => Promise<Response>>(() => Promise.resolve(answers.shift() ?? answer(500, {})));
  const onConfirmed = vi.fn();
  render(<ExistingDomainDialog open csrfToken="csrf-1" fetchImpl={fetchImpl as unknown as typeof fetch} onClose={() => {}} onConfirmed={onConfirmed} />);
  return { onConfirmed, posts: () => fetchImpl.mock.calls.map(([path, init]) => [path, JSON.parse(String(init?.body))]) };
}

async function askFor(name: string) {
  await userEvent.type(screen.getByLabelText('Domain name'), name);
  await userEvent.click(screen.getByRole('button', { name: 'Send me a code' }));
}

describe('ExistingDomainDialog (THREAT-MODEL-EXISTING-DOMAINS.md ED-10)', () => {
  it('asks for a code without saying whether we hold the domain, then adds it', async () => {
    const { posts, onConfirmed } = show(answer(202, { claim_id: CLAIM }), answer(422, { code: 'code_not_accepted' }), answer(202, { status: 'confirmed' }));
    await askFor(' Old-Shop.com');
    expect(await screen.findByText(/If Paxofi holds old-shop\.com, a code is on its way/)).toBeInTheDocument();
    await userEvent.type(screen.getByRole('textbox', { name: /^Code/ }), '12');
    await userEvent.click(screen.getByRole('button', { name: 'Add domain' }));
    expect(await screen.findByText('Type the 6 digits from the email.')).toBeInTheDocument();
    await userEvent.clear(screen.getByRole('textbox', { name: /^Code/ }));
    await userEvent.type(screen.getByRole('textbox', { name: /^Code/ }), '111111');
    await userEvent.click(screen.getByRole('button', { name: 'Add domain' }));
    expect(await screen.findByText(/That code did not work/)).toBeInTheDocument();
    await userEvent.type(screen.getByRole('textbox', { name: /^Code/ }), '123 456');
    await userEvent.click(screen.getByRole('button', { name: 'Add domain' }));
    await vi.waitFor(() => expect(onConfirmed).toHaveBeenCalledWith('old-shop.com'));
    expect(posts()).toEqual([
      ['/api/v1/domains/existing', { domain: 'old-shop.com' }],
      ['/api/v1/domains/existing/code', { claim_id: CLAIM, code: '111111' }],
      ['/api/v1/domains/existing/code', { claim_id: CLAIM, code: '123456' }],
    ]);
  });

  it('still closes with Escape after the step changed', async () => {
    const onClose = vi.fn();
    render(<ExistingDomainDialog open csrfToken="csrf-1" fetchImpl={() => Promise.resolve(answer(202, { claim_id: CLAIM }))} onClose={onClose} onConfirmed={() => {}} />);
    await askFor('old-shop.com');
    await screen.findByText(/a code is on its way/);
    expect(screen.getByRole('dialog')).toHaveFocus();
    await userEvent.keyboard('{Escape}');
    expect(onClose).toHaveBeenCalledOnce();
  });

  it('explains a name it cannot read and too many requests', async () => {
    show(answer(422, { code: 'invalid' }), answer(429, { code: 'too_many_attempts' }, { 'retry-after': '1800' }));
    await askFor('shop');
    expect(await screen.findByText(/Type the whole domain name/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Send me a code' }));
    expect(await screen.findByText(/You have asked several times/)).toBeInTheDocument();
  });
});
