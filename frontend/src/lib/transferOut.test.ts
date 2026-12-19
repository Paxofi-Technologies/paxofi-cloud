import { describe, expect, it, vi } from 'vitest';
import { fetchTransferOut, parseTransferOut, requestTransferCode, setDomainLock } from './transferOut';

const ID = 'f1000000000000000000000000000001';
const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });

describe('transfer out (THREAT-MODEL-PROVISIONING.md PV-273 to PV-285)', () => {
  it('reads the view and treats anything unexpected as the safe value', () => {
    const view = parseTransferOut({
      transfer_out: { domain_id: ID, domain: 'shop.com', available: true, lock: 'open', pending_lock: 'delete', code_pending: 'yes', code_emails_left: -1, transfer_out: 'pending' },
    });
    expect(view).toMatchObject({ lock: 'unknown', pendingLock: null, codePending: false, codeEmailsLeft: 0, transferPending: true });
    expect(parseTransferOut({ transfer_out: { domain: 'shop.com' } })).toBeNull();
  });

  it('shows nothing when the server does not answer', async () => {
    expect(await fetchTransferOut(ID, vi.fn(() => Promise.resolve(json(404, { code: 'domain_not_found' }))) as unknown as typeof fetch)).toBeNull();
    expect(await fetchTransferOut(ID, vi.fn(() => Promise.reject(new Error('offline'))) as unknown as typeof fetch)).toBeNull();
  });

  it('sends a password only for an unlock or a code, with the CSRF token', async () => {
    const bodies: unknown[] = [];
    const fetchImpl = vi.fn((_path: string, init?: RequestInit) => {
      bodies.push(JSON.parse(String(init?.body)));
      expect((init?.headers as Record<string, string>)['X-CSRF-Token']).toBe('csrf-1');
      return Promise.resolve(json(202, {}));
    }) as unknown as typeof fetch;
    await setDomainLock(ID, true, null, 'csrf-1', fetchImpl);
    await setDomainLock(ID, false, { password: 'p', factor: { kind: 'code', value: '123456' } }, 'csrf-1', fetchImpl);
    await requestTransferCode(ID, { password: 'p' }, 'csrf-1', fetchImpl);
    expect(bodies).toEqual([
      { domain_id: ID, locked: true },
      { domain_id: ID, locked: false, password: 'p', code: '123456' },
      { domain_id: ID, password: 'p' },
    ]);
  });
});
