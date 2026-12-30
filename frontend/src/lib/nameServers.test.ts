import { describe, expect, it, vi } from 'vitest';
import { checkHosts, nameServerChangeOpen, nameServerProblem, NOT_CHANGEABLE, parseNameServers, requestNameServerChange } from './nameServers';

describe('parseNameServers (THREAT-MODEL-PROVISIONING.md PV-173)', () => {
  it('reads the current list and the newest change', () => {
    const info = parseNameServers({
      current: ['ns1.host.net', 'ns2.host.net'],
      change: { nameservers: ['a.dns.net', 'b.dns.net'], state: 'retry_wait', code: 'provider_error', requested_at: '2026-12-14T09:00:00+00:00' },
      changeable: true,
      unchangeable_reason: null,
    });
    expect(info).toEqual({
      current: ['ns1.host.net', 'ns2.host.net'],
      change: { nameservers: ['a.dns.net', 'b.dns.net'], state: 'retry_wait', code: 'provider_error', requestedAt: '2026-12-14T09:00:00+00:00' },
      changeable: true,
      ours: false,
    });
    expect(nameServerChangeOpen(info)).toBe(true);
    expect(nameServerProblem(info)).toBeNull();
  });

  it('says whether our DNS servers answer for the domain only when the server does (PV-397)', () => {
    expect(parseNameServers({ current: null, change: null, ours: true }).ours).toBe(true);
    expect(parseNameServers({ current: ['ns1.paxofi.cloud', 'ns2.paxofi.cloud'], change: null, ours: 'yes' }).ours).toBe(false);
  });

  it('treats anything unexpected as not changeable', () => {
    expect(parseNameServers(undefined)).toEqual(NOT_CHANGEABLE);
    expect(parseNameServers([])).toEqual(NOT_CHANGEABLE);
    expect(parseNameServers({ current: 'ns1.host.net', change: { state: 'unknown' }, changeable: 'yes' })).toEqual(NOT_CHANGEABLE);
    expect(parseNameServers({ current: null, change: null, changeable: true, unchangeable_reason: 'nameservers_unavailable' }).changeable).toBe(false);
  });

  it('explains a refused change and one waiting for staff, never the raw code', () => {
    const at = (state: string) => parseNameServers({ current: null, change: { nameservers: ['a.dns.net', 'b.dns.net'], state, code: 'nameservers_refused', requested_at: 'x' }, changeable: true });
    expect(nameServerProblem(at('failed'))).toMatch(/registry refused/);
    expect(nameServerProblem(at('needs_staff'))).toMatch(/our team has been told/);
    expect(nameServerProblem(at('succeeded'))).toBeNull();
    expect(nameServerChangeOpen(at('succeeded'))).toBe(false);
    expect(nameServerProblem(at('failed'))).not.toMatch(/nameservers_refused/);
  });
});

describe('checkHosts (PV-167)', () => {
  it('trims, lower-cases and drops empty fields', () => {
    expect(checkHosts([' NS1.Host.NET ', 'ns2.host.net', '', '  '], 'example.com')).toEqual({ hosts: ['ns1.host.net', 'ns2.host.net'] });
  });

  it.each([
    [['ns1.host.net'], /at least 2/],
    [['ns1.host.net', 'ns2.host.net', 'ns3.host.net', 'ns4.host.net', 'ns5.host.net'], /at most 4/],
    [['ns1.host.net', 'not a host'], /not a valid name server/],
    [['ns1.host.net', '192.0.2.1'], /not a valid name server/],
    [['ns1.host.net', 'localhost'], /not a valid name server/],
    [['ns1.host.net', '-bad.host.net'], /not a valid name server/],
    [['ns1.example.com', 'ns2.host.net'], /inside example\.com/],
    [['example.com', 'ns2.host.net'], /inside example\.com/],
    [['ns1.host.net', 'NS1.host.net'], /only once/],
  ])('refuses %j', (fields, message) => {
    const result = checkHosts(fields, 'example.com');
    expect('error' in result && result.error).toMatch(message);
  });

  it('accepts a host that only ends with the same letters as the domain', () => {
    expect(checkHosts(['ns1.notexample.com', 'ns2.host.net'], 'example.com')).toEqual({ hosts: ['ns1.notexample.com', 'ns2.host.net'] });
  });
});

describe('requestNameServerChange (PV-166)', () => {
  it('posts the hosts with the step-up proof and the CSRF token', async () => {
    const fetchImpl = vi.fn(() => Promise.resolve(new Response(JSON.stringify({ domain: null }), { status: 202, headers: { 'content-type': 'application/json' } })));
    await requestNameServerChange('d1', ['a.dns.net', 'b.dns.net'], { password: 'pw', factor: { kind: 'code', value: '123456' } }, 'csrf-1', fetchImpl as unknown as typeof fetch);
    const [path, init] = fetchImpl.mock.calls[0] as unknown as [string, RequestInit];
    expect(path).toBe('/api/v1/domains/nameservers');
    expect(JSON.parse(String(init.body))).toEqual({ domain_id: 'd1', nameservers: ['a.dns.net', 'b.dns.net'], password: 'pw', code: '123456' });
    expect((init.headers as Record<string, string>)['X-CSRF-Token']).toBe('csrf-1');
  });
});
