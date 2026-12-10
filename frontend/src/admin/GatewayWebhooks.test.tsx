import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { GatewayWebhooks } from './GatewayWebhooks';

function reply(status: number, body: unknown) {
  return vi.fn(() => Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } }))) as unknown as typeof fetch;
}

describe('GatewayWebhooks (Payments ER-9)', () => {
  it('shows the URL to paste and when each gateway last reached us', async () => {
    render(
      <GatewayWebhooks
        fetchImpl={reply(200, {
          gateways: [
            {
              gateway: 'paystack',
              webhook_url: 'https://cloud.example.test/webhooks/paystack',
              last_genuine_at: '2026-12-10T09:00:00+00:00',
              last_genuine_event: 'refund.processed',
              last_rejected_at: '2026-12-10T08:00:00+00:00',
              last_rejected_reason: 'signature_invalid',
            },
            { gateway: 'flutterwave', webhook_url: 'https://cloud.example.test/webhooks/flutterwave', last_genuine_at: null, last_genuine_event: null, last_rejected_at: null, last_rejected_reason: null },
          ],
        })}
      />,
    );
    expect(await screen.findByText('https://cloud.example.test/webhooks/paystack')).toBeInTheDocument();
    expect(screen.getByText(/Last genuine webhook .*\(refund\.processed\)/)).toBeInTheDocument();
    expect(screen.getByText(/signature did not match/)).toBeInTheDocument();
    expect(screen.getByText('No genuine webhook received yet.')).toBeInTheDocument();
  });

  it('says so when the status cannot be loaded', async () => {
    render(<GatewayWebhooks fetchImpl={reply(500, { error: { code: 'internal' } })} />);
    expect(await screen.findByText('Webhook status could not be loaded.')).toBeInTheDocument();
  });
});
