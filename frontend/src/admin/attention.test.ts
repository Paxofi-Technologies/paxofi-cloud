import { describe, expect, it, vi } from 'vitest';
import { fetchAttentionCounts } from './adminApi';
import { attentionBadge } from './attention';

describe('attentionBadge (identity §6.39)', () => {
  it('words each page in the singular and the plural', () => {
    expect(attentionBadge('support', { support: 1 })).toEqual({ count: 1, label: '1 ticket waiting for an answer' });
    expect(attentionBadge('support', { support: 4 })).toEqual({ count: 4, label: '4 tickets waiting for an answer' });
    expect(attentionBadge('orders', { orders: 2 })?.label).toBe('2 orders waiting for staff');
    expect(attentionBadge('refunds', { refunds: 1 })?.label).toBe('1 refund waiting for your decision');
    expect(attentionBadge('existing-domains', { 'existing-domains': 2 })?.label).toBe('2 domain proposals waiting for your decision');
    expect(attentionBadge('mfa-resets', { 'mfa-resets': 1 })?.label).toBe('1 two-step reset request waiting for approval');
    expect(attentionBadge('reconciliation', { reconciliation: 5 })?.label).toBe('5 new differences to look at');
    expect(attentionBadge('switches', { switches: 1 })?.label).toBe('1 switch request waiting for approval');
    expect(attentionBadge('staff', { staff: 2 })?.label).toBe('2 role grants waiting for approval');
  });

  it('shows nothing at zero, for a page the server did not count, or for a page it has no words for', () => {
    expect(attentionBadge('support', { support: 0 })).toBeUndefined();
    expect(attentionBadge('support', {})).toBeUndefined();
    expect(attentionBadge('audit-log', { 'audit-log': 3 })).toBeUndefined();
  });
});

describe('fetchAttentionCounts', () => {
  const reply = (status: number, body: unknown) => vi.fn(() => Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } }))) as unknown as typeof fetch;

  it('keeps whole numbers of zero or more and drops anything else', async () => {
    const counts = await fetchAttentionCounts(reply(200, { counts: { support: 2, orders: 0, refunds: -1, staff: 1.5, switches: '3' }, counted_at: '2026-12-31T10:00:00+00:00' }));

    expect(counts).toEqual({ support: 2, orders: 0 });
  });

  it('is null when the counts could not be read', async () => {
    expect(await fetchAttentionCounts(reply(500, {}))).toBeNull();
    expect(await fetchAttentionCounts(reply(200, { counts: [] }))).toBeNull();
    expect(await fetchAttentionCounts(vi.fn(() => Promise.reject(new Error('offline'))) as unknown as typeof fetch)).toBeNull();
  });
});
