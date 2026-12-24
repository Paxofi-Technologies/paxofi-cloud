import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { StaffSession } from './adminApi';
import { ServiceStatusPage } from './ServiceStatus';

function json(status: number, body: unknown, headers: Record<string, string> = {}): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json', ...headers } });
}

const session = { csrfToken: 'c'.repeat(43), permissions: ['reports.view'] } as StaffSession;

const day = (ok: number, failed = 0) => ({ ok, answered: 0, auth_refused: 0, rate_limited: 0, server_error: failed, no_response: 0 });

function row(key: string, label: string, group: string, status: string, extra: Record<string, unknown> = {}) {
  return {
    key,
    label,
    group,
    status,
    last_at: null,
    last_outcome: null,
    last_code: 0,
    last_ms: 0,
    last_ok_at: null,
    last_fail_at: null,
    last_fail_outcome: null,
    last_fail_code: 0,
    outages_in_row: 0,
    day: day(0),
    ...extra,
  };
}

const SERVICES = [
  row('paystack', 'Paystack', 'payments', 'down', {
    last_at: '2026-12-12T13:19:00+00:00',
    last_outcome: 'server_error',
    last_code: 502,
    last_ms: 812,
    last_fail_at: '2026-12-12T13:19:00+00:00',
    last_fail_outcome: 'server_error',
    last_fail_code: 502,
    outages_in_row: 4,
    day: day(40, 4),
  }),
  row('domainnameapi', 'DomainNameAPI', 'registrars', 'working', { last_at: '2026-12-12T13:18:00+00:00', last_outcome: 'ok', last_code: 200, last_ms: 300, day: day(120) }),
  row('resend', 'Resend', 'email', 'idle'),
];

describe('ServiceStatusPage (THREAT-MODEL-SERVICE-STATUS.md SS-5 to SS-8)', () => {
  it('groups services, flags the ones that are down and shows what real calls saw', async () => {
    const fetchImpl = vi.fn(() => Promise.resolve(json(200, { services: SERVICES, check: null }))) as unknown as typeof fetch;
    render(<ServiceStatusPage session={session} fetchImpl={fetchImpl} />);

    expect(await screen.findByText('1 service needs attention')).toBeInTheDocument();
    expect(screen.getByText('Paystack: down.')).toBeInTheDocument();
    const table = within(screen.getByRole('table'));
    expect(table.getByRole('columnheader', { name: 'Payments' })).toBeInTheDocument();
    const paystack = within(table.getByRole('row', { name: /^Paystack/ }));
    expect(paystack.getByText('Down')).toBeInTheDocument();
    expect(paystack.getByText('4 failures in a row')).toBeInTheDocument();
    expect(paystack.getAllByText(/Server error \(502\)/).length).toBeGreaterThan(0);
    expect(paystack.getByText('40 OK · 4 failed')).toBeInTheDocument();
    expect(within(table.getByRole('row', { name: /^DomainNameAPI/ })).getByText('Working')).toBeInTheDocument();
    expect(within(table.getByRole('row', { name: /^Resend/ })).getByText('Not used in 24 hours')).toBeInTheDocument();
  });

  it('shows our own DNS servers and their backup in a group of their own', async () => {
    const at = '2026-12-12T13:19:00+00:00';
    const services = [
      row('ns1', 'DNS server ns1.paxoficloud.com', 'dns', 'working', { last_at: at, last_outcome: 'ok', last_ms: 21, last_ok_at: at, day: day(1440) }),
      row('ns2', 'DNS server ns2.paxoficloud.com', 'dns', 'down', { last_at: at, last_outcome: 'old_data', last_fail_at: at, last_fail_outcome: 'old_data', outages_in_row: 3, day: { ...day(1400), old_data: 3 } }),
      row('dns_backup', 'Nightly DNS backup', 'dns', 'idle'),
    ];
    const check = { started_at: at, finished: false, abandoned: false, remaining: 2, results: {} };
    const fetchImpl = vi.fn(() => Promise.resolve(json(200, { services, check }))) as unknown as typeof fetch;
    render(<ServiceStatusPage session={session} fetchImpl={fetchImpl} />);

    const table = within(await screen.findByRole('table'));
    expect(table.getByRole('columnheader', { name: 'Our DNS servers' })).toBeInTheDocument();
    const ns2 = within(table.getByRole('row', { name: /ns2/ }));
    expect(ns2.getAllByText(/Out of date/).length).toBeGreaterThan(0);
    expect(ns2.getByText('1400 OK · 3 failed')).toBeInTheDocument();
    expect(within(table.getByRole('row', { name: /^Nightly DNS backup/ })).getByText('Not checked yet')).toBeInTheDocument();
    expect(table.queryByText('Checking…')).not.toBeInTheDocument();
  });

  it('starts Check now with the CSRF token and shows each result as it arrives', async () => {
    let started = false;
    const fetchImpl = vi.fn((_url: string, init?: RequestInit) => {
      if (init?.method === 'POST') {
        started = true;
        return Promise.resolve(json(202, { check: {} }));
      }
      return Promise.resolve(
        json(200, {
          services: SERVICES,
          check: started
            ? {
                started_at: '2026-12-12T13:20:00+00:00',
                finished: true,
                abandoned: false,
                remaining: 0,
                results: {
                  paystack: { reachable: false, reason: 'connect', ms: 3000, at: '2026-12-12T13:20:02+00:00' },
                  domainnameapi: { reachable: true, reason: null, ms: 140, at: '2026-12-12T13:20:01+00:00' },
                  resend: { reachable: false, reason: 'not_set_up', ms: 0, at: '2026-12-12T13:20:03+00:00' },
                },
              }
            : null,
        }),
      );
    }) as unknown as typeof fetch;
    render(<ServiceStatusPage session={session} fetchImpl={fetchImpl} />);
    await screen.findByText('1 service needs attention');

    fireEvent.click(screen.getByRole('button', { name: 'Check now' }));

    expect(await screen.findByText('Could not connect')).toBeInTheDocument();
    expect(screen.getByText('Reachable · 140 ms')).toBeInTheDocument();
    expect(screen.getByText('Not set up here')).toBeInTheDocument();
    const post = vi.mocked(fetchImpl).mock.calls.find(([, init]) => init?.method === 'POST');
    expect(post?.[0]).toContain('/service-status/check');
    expect((post?.[1]?.headers as Record<string, string>)['X-CSRF-Token']).toBe('c'.repeat(43));
    expect(post?.[1]?.body).toBe('{}');
  });

  it('explains a refused Check now', async () => {
    const fetchImpl = vi.fn((_url: string, init?: RequestInit) =>
      Promise.resolve(init?.method === 'POST' ? json(429, { error: { code: 'too_soon' } }, { 'retry-after': '40' }) : json(200, { services: SERVICES, check: null })),
    ) as unknown as typeof fetch;
    render(<ServiceStatusPage session={session} fetchImpl={fetchImpl} />);
    await screen.findByText('1 service needs attention');

    fireEvent.click(screen.getByRole('button', { name: 'Check now' }));

    expect(await screen.findByText('Please wait 40 seconds before checking again.')).toBeInTheDocument();
  });

  it('shows a run in progress and disables the button', async () => {
    const fetchImpl = vi.fn(() =>
      Promise.resolve(json(200, { services: SERVICES, check: { started_at: '2026-12-12T13:20:00+00:00', finished: false, abandoned: false, remaining: 11, results: {} } })),
    ) as unknown as typeof fetch;
    render(<ServiceStatusPage session={session} fetchImpl={fetchImpl} />);

    expect(await screen.findByText('Checking… 11 left.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Checking…' })).toBeDisabled();
  });

  it('says when the member may not see reports', async () => {
    render(<ServiceStatusPage session={session} fetchImpl={vi.fn(() => Promise.resolve(json(403, { error: { code: 'permission_denied' } }))) as unknown as typeof fetch} />);
    expect(await screen.findByText('Your roles do not include reports.')).toBeInTheDocument();
  });
});
