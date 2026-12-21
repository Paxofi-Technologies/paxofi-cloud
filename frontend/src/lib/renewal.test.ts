import { describe, expect, it } from 'vitest';
import { changesClosed, parseQuote, renewalMessage, renewalOffered, renewalState, restoreOffered } from './renewal';

const NOW = new Date('2026-12-14T09:00:00Z');

describe('renewal (THREAT-MODEL-PROVISIONING.md PV-142, PV-148)', () => {
  it('works out the state from the expiry and the end of grace', () => {
    const at = (expiresAt: string, graceEndsAt: string) => renewalState({ expiresAt, graceEndsAt }, NOW);
    expect(at('2027-06-01T00:00:00Z', '2027-07-01T00:00:00Z')).toBe('active');
    expect(at('2027-01-10T00:00:00Z', '2027-02-09T00:00:00Z')).toBe('expiring');
    expect(at('2026-12-01T00:00:00Z', '2026-12-31T00:00:00Z')).toBe('grace');
    expect(at('2026-11-01T00:00:00Z', '2026-12-01T00:00:00Z')).toBe('expired');
    expect(at('2026-12-14T09:00:00Z', '2026-12-14T09:00:00Z')).toBe('expired');
  });

  it('reads a priced quote and treats an unpriced one as not renewable', () => {
    const base = {
      domain_id: 'a'.repeat(32),
      domain: 'shop.com.ng',
      state: 'grace',
      expires_at: '2026-12-01T00:00:00+00:00',
      new_expires_at: '2027-12-01T00:00:00+00:00',
      currency: 'NGN',
      terms_version: '2026-10-01',
      renewable: true,
      reason: null,
    };
    const priced = parseQuote({
      renewal: { ...base, price: 1_815_000, grace_fee: 750_000, subtotal: 2_565_000, tax: { name: 'VAT', rate_bp: 750, amount: 192_375 }, total: 2_757_375 },
    });
    expect(priced?.renewable).toBe(true);
    expect(priced?.price).toEqual({ renew: 1_815_000, graceFee: 750_000, subtotal: 2_565_000, taxName: 'VAT', taxRateBp: 750, tax: 192_375, total: 2_757_375 });

    expect(parseQuote({ renewal: base })?.renewable).toBe(false);
    expect(parseQuote({ renewal: { ...base, price: 1.5, grace_fee: 0, subtotal: 1, tax: { name: 'VAT', rate_bp: 750, amount: 0 }, total: 1 } })?.price).toBeNull();
    expect(parseQuote({ renewal: { ...base, currency: 'EUR' } })).toBeNull();
    expect(parseQuote(null)).toBeNull();
  });

  it('explains the server refusals and falls back for unknown codes', () => {
    expect(renewalMessage('renewal_pending')).toMatch(/already waiting/);
    expect(renewalMessage('contact_support')).toMatch(/Contact support/);
    expect(renewalMessage('something_new')).toBe('We could not renew this domain. Please try again.');
    expect(renewalMessage(null)).toBe('We could not renew this domain. Please try again.');
  });

  it('adds redemption between grace and expired (PV-227)', () => {
    const at = (expiresAt: string, graceEndsAt: string, redemptionEndsAt: string) => renewalState({ expiresAt, graceEndsAt, redemptionEndsAt }, NOW);
    expect(at('2026-11-01T00:00:00Z', '2026-12-01T00:00:00Z', '2026-12-31T00:00:00Z')).toBe('redemption');
    expect(at('2026-10-01T00:00:00Z', '2026-10-31T00:00:00Z', '2026-11-30T00:00:00Z')).toBe('expired');
    expect(at('2026-12-01T00:00:00Z', '2026-12-31T00:00:00Z', '2027-01-30T00:00:00Z')).toBe('grace');
  });

  it('offers Renew or a restore request by state and registrar (PV-228)', () => {
    const grace = { expiresAt: '2026-12-01T00:00:00Z', graceEndsAt: '2026-12-31T00:00:00Z', redemptionEndsAt: '2027-01-30T00:00:00Z' };
    const redemption = { expiresAt: '2026-11-01T00:00:00Z', graceEndsAt: '2026-12-01T00:00:00Z', redemptionEndsAt: '2026-12-31T00:00:00Z' };
    const late = { renewsAfterExpiry: true, requestedAt: null };
    const early = { renewsAfterExpiry: false, requestedAt: null };

    expect([renewalOffered({ ...grace, restore: late }, NOW), restoreOffered({ ...grace, restore: late }, NOW)]).toEqual([true, false]);
    expect([renewalOffered({ ...grace, restore: early }, NOW), restoreOffered({ ...grace, restore: early }, NOW)]).toEqual([false, true]);
    expect([renewalOffered({ ...redemption, restore: late }, NOW), restoreOffered({ ...redemption, restore: late }, NOW)]).toEqual([false, true]);
    expect(changesClosed(grace, NOW)).toBe(false);
    expect(changesClosed(redemption, NOW)).toBe(true);
  });
});
