import { describe, expect, it, vi } from 'vitest';
import { blankDraft, deleteRecord, draftOf, fetchZone, fieldErrors, fullName, parseZone, recordBody, saveRecord, valueText, zoneProblem } from './dns';

const ZONE = {
  domain_id: 'f1000000000000000000000000000001',
  domain: 'example.com',
  records: [
    { id: 'r1', name: '@', type: 'MX', ttl: 3600, value: 'mail.host.net', priority: 10 },
    { id: 'r2', name: '_sip._tcp', type: 'SRV', ttl: 600, value: 'sip.host.net', priority: 1, weight: 5, port: 5060 },
    { id: 'r3', name: '@', type: 'CAA', ttl: 3600, value: 'letsencrypt.org', flags: 0, tag: 'issue' },
    { id: 'r4', name: 'www', type: 'NS', ttl: 3600, value: 'x' },
  ],
  pending: true,
  problem: null,
  editable: true,
  unavailable_reason: null,
  max_records: 500,
};

describe('parseZone (domain management DM-14)', () => {
  it('reads records and leaves out any it does not know', () => {
    const zone = parseZone(ZONE);
    expect(zone?.records.map((r) => r.id)).toEqual(['r1', 'r2', 'r3']);
    expect(zone?.records[1]).toEqual({ id: 'r2', name: '_sip._tcp', type: 'SRV', ttl: 600, value: 'sip.host.net', priority: 1, weight: 5, port: 5060 });
    expect([zone?.pending, zone?.editable, zone?.maxRecords]).toEqual([true, true, 500]);
  });

  it('is not editable when the server gives a reason, and null when it is not a zone', () => {
    expect(parseZone({ ...ZONE, editable: true, unavailable_reason: 'dns_elsewhere' })?.editable).toBe(false);
    expect(parseZone({ ...ZONE, records: 'none' })).toBeNull();
    expect(parseZone(null)).toBeNull();
  });

  it('shows values the way zone files do, and explains problems without codes', () => {
    const zone = parseZone(ZONE);
    if (zone === null) throw new Error('zone did not parse');
    expect(zone.records.map(valueText)).toEqual(['10 mail.host.net', '1 5 5060 sip.host.net', '0 issue "letsencrypt.org"']);
    expect(fullName('@', 'example.com')).toBe('example.com');
    expect(fullName('www', 'example.com')).toBe('www.example.com');
    expect(zoneProblem({ ...zone, problem: 'failed' })).toMatch(/refused/);
    expect(zoneProblem({ ...zone, problem: 'needs_staff' })).toMatch(/team has been told/);
    expect(zoneProblem(zone)).toBeNull();
  });
});

describe('recordBody', () => {
  it('sends only the fields of the type, with numbers as numbers', () => {
    expect(recordBody({ ...blankDraft('A'), name: ' www ', value: ' 192.0.2.1 ' })).toEqual({ body: { type: 'A', name: 'www', ttl: 3600, value: '192.0.2.1' } });
    expect(recordBody({ ...blankDraft('MX'), value: 'mail.host.net' })).toEqual({ body: { type: 'MX', name: '@', ttl: 3600, value: 'mail.host.net', priority: 10 } });
    expect(recordBody({ ...blankDraft('SRV'), name: '_sip._tcp', value: 'sip.host.net', port: '5060' })).toEqual({
      body: { type: 'SRV', name: '_sip._tcp', ttl: 3600, value: 'sip.host.net', priority: 0, weight: 0, port: 5060 },
    });
    expect(recordBody({ ...blankDraft('CAA'), value: 'letsencrypt.org', flags: '128', tag: 'issuewild' })).toEqual({
      body: { type: 'CAA', name: '@', ttl: 3600, value: 'letsencrypt.org', flags: 128, tag: 'issuewild' },
    });
  });

  it('keeps TXT as typed and refuses empty values and numbers out of range', () => {
    expect(recordBody({ ...blankDraft('TXT'), value: ' v=spf1 -all ' })).toEqual({ body: { type: 'TXT', name: '@', ttl: 3600, value: ' v=spf1 -all ' } });
    expect(recordBody({ ...blankDraft('A'), ttl: '60' })).toEqual({ errors: { ttl: 'Enter a TTL from 300 to 86400 seconds.', value: 'Enter a value.' } });
    expect(recordBody({ ...blankDraft('SRV'), value: 'sip.host.net', port: '70000' })).toEqual({ errors: { port: 'Enter a number from 0 to 65535.' } });
  });

  it('turns a stored record back into a draft', () => {
    const first = parseZone(ZONE)?.records[0];
    if (first === undefined) throw new Error('zone did not parse');
    expect(recordBody(draftOf(first))).toEqual({ body: { type: 'MX', name: '@', ttl: 3600, value: 'mail.host.net', priority: 10 } });
  });

  it('maps field codes from a 422 to messages', () => {
    expect(fieldErrors({ name: 'not_at_apex', value: 'invalid', other: 'x' })).toEqual({
      name: 'A CNAME cannot be on the domain itself. Use a name such as www.',
      value: 'This is not valid for this record type.',
    });
  });
});

describe('the DNS API calls', () => {
  it('reads the zone without caching and posts changes with the CSRF token', async () => {
    const calls: [string, RequestInit | undefined][] = [];
    const fetchImpl = vi.fn((path: string, init?: RequestInit) => {
      calls.push([path, init]);
      return Promise.resolve(new Response(JSON.stringify({ zone: ZONE }), { status: path.includes('?') ? 200 : 202, headers: { 'content-type': 'application/json' } }));
    }) as unknown as typeof fetch;

    const read = await fetchZone('f1000000000000000000000000000001', fetchImpl);
    expect(read.kind).toBe('ok');
    expect(calls[0]?.[0]).toBe('/api/v1/domains/dns?domain_id=f1000000000000000000000000000001');
    expect(calls[0]?.[1]?.cache).toBe('no-store');

    await saveRecord('d', null, { type: 'A', value: '192.0.2.1' }, 'csrf-1', fetchImpl);
    await saveRecord('d', 'r1', { type: 'A', value: '192.0.2.1' }, 'csrf-1', fetchImpl);
    await deleteRecord('d', 'r1', 'csrf-1', fetchImpl);
    expect(calls.slice(1).map(([path, init]) => [path, JSON.parse(String(init?.body)), (init?.headers as Record<string, string>)['X-CSRF-Token']])).toEqual([
      ['/api/v1/domains/dns/records', { domain_id: 'd', type: 'A', value: '192.0.2.1' }, 'csrf-1'],
      ['/api/v1/domains/dns/records/update', { domain_id: 'd', record_id: 'r1', type: 'A', value: '192.0.2.1' }, 'csrf-1'],
      ['/api/v1/domains/dns/records/delete', { domain_id: 'd', record_id: 'r1' }, 'csrf-1'],
    ]);
  });

  it('says when the domain is not found or the network fails', async () => {
    const missing = vi.fn(() => Promise.resolve(new Response('{}', { status: 404 }))) as unknown as typeof fetch;
    expect(await fetchZone('x', missing)).toEqual({ kind: 'error', message: 'We could not find that domain in your account.' });
    const offline = vi.fn(() => Promise.reject(new Error('offline'))) as unknown as typeof fetch;
    expect((await fetchZone('x', offline)).kind).toBe('error');
  });
});
