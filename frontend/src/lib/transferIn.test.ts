import { describe, expect, it, vi } from 'vitest';
import { AUTH_CODE, fetchTransferQuote, parseTransferQuote, parseTransfers, placeTransfer, TRANSFER_STATE_HELP, TRANSFER_STATE_LABELS } from './transferIn';

const json = (status: number, body: unknown, headers: Record<string, string> = {}) =>
  new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json', ...headers } });

const quote = (over: Record<string, unknown> = {}) => ({
  transfer: {
    domain: 'moving.com',
    transferable: true,
    reason: null,
    years: 1,
    currency: 'NGN',
    terms_version: '2026-10-01',
    price: 1_500_000,
    tax: { name: 'VAT', rate_bp: 750, amount: 112_500 },
    total: 1_612_500,
    renewal_price: 1_815_000,
    privacy: { offered: true, by_registry: false },
    ...over,
  },
});

describe('transfer in (THREAT-MODEL-PROVISIONING.md PV-258 to PV-270)', () => {
  it('reads a priced quote and treats an unpriced one as not transferable', () => {
    const parsed = parseTransferQuote(quote());
    expect(parsed?.price).toEqual({ price: 1_500_000, taxName: 'VAT', taxRateBp: 750, tax: 112_500, total: 1_612_500, renewal: 1_815_000 });
    expect(parsed?.transferable).toBe(true);
    expect(parsed?.privacy).toEqual({ offered: true, byRegistry: false });

    const unpriced = parseTransferQuote({ transfer: { domain: 'moving.com', transferable: true, reason: null, currency: 'NGN', terms_version: 'v' } });
    expect(unpriced?.transferable).toBe(false);
    expect(unpriced?.price).toBeNull();
    expect(parseTransferQuote({ transfer: { domain: 'x.com', currency: 'EUR', terms_version: 'v' } })).toBeNull();
  });

  it('lists transfers and drops rows it cannot trust', () => {
    const list = parseTransfers({
      transfers: [
        { domain: 'moving.com', order_id: 'c'.repeat(32), order_number: 'PXO-2026-000020', state: 'at_registrar', placed_at: '2026-12-19T09:00:00+00:00', sent_at: '2026-12-19T10:00:00+00:00', completed_at: null },
        { domain: 'odd.com', order_id: 'd'.repeat(32), order_number: 'PXO-2026-000021', state: 'teleported', placed_at: '2026-12-19T09:00:00+00:00' },
      ],
    });
    expect(list).toHaveLength(1);
    expect(list?.[0]?.state).toBe('at_registrar');
    expect(parseTransfers({})).toBeNull();
  });

  it('reads a transfer waiting for the staff check as being checked, not as a problem (PV-287)', () => {
    const list = parseTransfers({
      transfers: [{ domain: 'moving.com', order_id: 'c'.repeat(32), order_number: 'PXO-2026-000020', state: 'checking', placed_at: '2026-12-19T09:00:00+00:00', sent_at: null, completed_at: null }],
    });
    expect(list?.[0]?.state).toBe('checking');
    expect(TRANSFER_STATE_LABELS.checking).toBe('Being checked');
    expect(TRANSFER_STATE_HELP.checking).toContain('You do not need to do anything');
  });

  it('accepts only the code shape the server accepts', () => {
    expect(AUTH_CODE.test('Ab1!x9')).toBe(true);
    expect(AUTH_CODE.test('short')).toBe(false);
    expect(AUTH_CODE.test('has space1')).toBe(false);
    expect(AUTH_CODE.test('x'.repeat(65))).toBe(false);
  });

  it('explains a refused quote and an unreachable server', async () => {
    const refused = await fetchTransferQuote('x.com', vi.fn(() => Promise.resolve(json(422, { code: 'validation_failed' }))) as unknown as typeof fetch);
    expect(refused).toEqual({ kind: 'error', message: expect.stringContaining('Check the domain name') });
    const offline = await fetchTransferQuote('x.com', vi.fn(() => Promise.reject(new Error('offline'))) as unknown as typeof fetch);
    expect(offline.kind).toBe('error');
  });

  it('sends the order once with its key and CSRF token, and maps a pending transfer', async () => {
    const calls: { body: unknown; headers: Record<string, string> }[] = [];
    const fetchImpl = vi.fn((_path: string, init?: RequestInit) => {
      calls.push({ body: JSON.parse(String(init?.body)), headers: init?.headers as Record<string, string> });
      return Promise.resolve(
        calls.length === 1
          ? json(201, { order_id: 'c'.repeat(32), order_number: 'PXO-2026-000020', invoice_number: 'PXC-2026-000020', status: 'pending_payment' })
          : json(409, { code: 'transfer_pending' }),
      );
    }) as unknown as typeof fetch;
    const order = { domain: 'moving.com', authCode: 'Ab1!x9yz', privacy: 'private' as const, publicConsent: false, acceptTerms: true, contactConsent: true };

    expect(await placeTransfer(order, 'k'.repeat(32), 'csrf-1', fetchImpl)).toEqual({ kind: 'ok', orderId: 'c'.repeat(32), orderNumber: 'PXO-2026-000020', invoiceNumber: 'PXC-2026-000020' });
    expect(calls[0]?.body).toEqual({ domain: 'moving.com', auth_code: 'Ab1!x9yz', privacy: 'private', public_consent: false, accept_terms: true, contact_consent: true });
    expect(calls[0]?.headers['Idempotency-Key']).toBe('k'.repeat(32));
    expect(calls[0]?.headers['X-CSRF-Token']).toBe('csrf-1');

    const second = await placeTransfer(order, 'm'.repeat(32), 'csrf-1', fetchImpl);
    expect(second).toEqual({ kind: 'error', message: expect.stringContaining('already waiting') });
  });
});
