import { describe, expect, it, vi } from 'vitest';
import { changeAutoRenew, fetchAutoRenew, lastRunText, parseAutoRenew } from './autoRenew';

const ID = 'f1000000000000000000000000000001';
const json = (status: number, body: unknown, headers: Record<string, string> = {}) =>
  new Response(JSON.stringify(body), {
    status,
    headers: { 'content-type': 'application/json', ...headers },
  });

const view = {
  auto_renew: {
    credit: { amount: 2_000_000, currency: 'NGN' },
    terms_version: '2026-10-01',
    domains: [
      {
        domain_id: ID,
        enabled: true,
        offered: true,
        last_outcome: 'renewed',
        last_order_number: 'PXO-2026-000010',
        last_run_at: '2026-12-08T10:00:00+00:00',
      },
      { domain_id: 'bad', enabled: 'yes', offered: true },
    ],
  },
};

describe('auto-renew (THREAT-MODEL-PROVISIONING.md PV-235 to PV-246)', () => {
  it('reads the view and drops rows it cannot trust', () => {
    const parsed = parseAutoRenew(view);
    expect(parsed?.credit).toEqual({ amount: 2_000_000, currency: 'NGN', onHold: false });
    expect(parsed?.termsVersion).toBe('2026-10-01');
    expect(Object.keys(parsed?.domains ?? {})).toEqual([ID]);
    expect(parsed?.domains[ID]?.lastOrderNumber).toBe('PXO-2026-000010');
  });

  it('ignores an unknown outcome, a bad credit and a missing view', () => {
    const parsed = parseAutoRenew({
      auto_renew: {
        credit: { amount: -1, currency: 'NGN' },
        terms_version: 'v',
        domains: [
          {
            domain_id: ID,
            enabled: false,
            offered: true,
            last_outcome: 'paid',
          },
        ],
      },
    });
    expect(parsed?.credit).toBeNull();
    expect(parsed?.domains[ID]?.lastOutcome).toBeNull();
    expect(parseAutoRenew({})).toBeNull();
  });

  it('shows nothing when the server does not answer', async () => {
    expect(await fetchAutoRenew(vi.fn(() => Promise.resolve(json(404, { code: 'route_not_found' }))) as unknown as typeof fetch)).toBeNull();
    expect(await fetchAutoRenew(vi.fn(() => Promise.reject(new Error('offline'))) as unknown as typeof fetch)).toBeNull();
  });

  it('sends the terms only when turning it on, with the CSRF token', async () => {
    const calls: { body: unknown; csrf: string }[] = [];
    const fetchImpl = vi.fn((_path: string, init?: RequestInit) => {
      calls.push({
        body: JSON.parse(String(init?.body)),
        csrf: (init?.headers as Record<string, string>)['X-CSRF-Token'] ?? '',
      });
      return Promise.resolve(
        json(200, {
          domain_id: ID,
          enabled: calls.length === 1,
          changed: true,
        }),
      );
    }) as unknown as typeof fetch;

    expect(await changeAutoRenew(ID, true, true, 'csrf-1', fetchImpl)).toEqual({
      kind: 'ok',
      enabled: true,
    });
    expect(await changeAutoRenew(ID, false, true, 'csrf-1', fetchImpl)).toEqual({ kind: 'ok', enabled: false });
    expect(calls).toEqual([
      {
        body: { domain_id: ID, enabled: true, accept_terms: true },
        csrf: 'csrf-1',
      },
      { body: { domain_id: ID, enabled: false }, csrf: 'csrf-1' },
    ]);
  });

  it('explains refusals', async () => {
    const refuse = (status: number, code: string, headers: Record<string, string> = {}) =>
      vi.fn(() => Promise.resolve(json(status, { code }, headers))) as unknown as typeof fetch;
    expect(await changeAutoRenew(ID, true, false, 'c', refuse(422, 'terms_not_accepted'))).toEqual({
      kind: 'error',
      message: 'Please accept the Terms of Service.',
    });
    expect(await changeAutoRenew(ID, true, true, 'c', refuse(403, 'not_permitted'))).toEqual({
      kind: 'error',
      message: 'Your role in this account cannot spend account credit.',
    });
    expect(await changeAutoRenew(ID, true, true, 'c', refuse(409, 'auto_renew_unavailable'))).toMatchObject({
      kind: 'error',
      message: expect.stringContaining('not available') as string,
    });
    expect(await changeAutoRenew(ID, true, true, 'c', refuse(429, 'too_many_requests', { 'retry-after': '120' }))).toEqual({
      kind: 'error',
      message: 'Too many changes. Try again in 2 minutes.',
    });
  });

  it('describes the latest run', () => {
    const base = {
      domainId: ID,
      enabled: true,
      offered: true,
      lastOrderNumber: null,
      lastRunAt: null,
    };
    expect(lastRunText({ ...base, lastOutcome: null })).toBeNull();
    expect(
      lastRunText({
        ...base,
        lastOutcome: 'renewed',
        lastOrderNumber: 'PXO-2026-000010',
      }),
    ).toBe('Renewed from your credit (order PXO-2026-000010).');
    expect(lastRunText({ ...base, lastOutcome: 'insufficient_credit' })).toContain('too low');
  });
});
