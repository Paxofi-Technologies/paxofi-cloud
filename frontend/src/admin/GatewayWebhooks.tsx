import { useEffect, useState } from 'react';
import { Alert, Card } from '../components';
import { PulseIcon } from '../components/icons';
import { formatWhen } from '../lib/activity';
import { fetchWebhookStatus, type GatewayWebhookStatus } from './adminApi';

const GATEWAY_LABELS: Record<string, string> = { paystack: 'Paystack', flutterwave: 'Flutterwave' };

const REJECTION_LABELS: Record<string, string> = {
  signature_missing: 'it carried no signature (check that the gateway signs webhooks for this mode)',
  signature_invalid: 'its signature did not match (check the webhook secret for this mode)',
  signature_expired: 'it was signed more than 5 minutes ago, or the server clock is wrong',
  too_large: 'it was too large',
  malformed: 'it could not be read',
};

/**
 * Payments ER-9: when each gateway last reached PaxofiCloud, so staff can see whether the webhook URL
 * is set where the gateway expects it. Only times, event names and refusal reasons are shown; never a body.
 */
export function GatewayWebhooks({ fetchImpl }: { fetchImpl?: typeof fetch | undefined }) {
  const [status, setStatus] = useState<GatewayWebhookStatus[] | null | 'loading'>('loading');

  useEffect(() => {
    let active = true;
    void fetchWebhookStatus(fetchImpl).then((next) => {
      if (active) setStatus(next);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  return (
    <Card title="Webhooks received" icon={<PulseIcon />}>
      <p className="pc-muted">
        Each gateway must send its webhooks to the address below. Paste it into the gateway dashboard; on staging, use the gateway&apos;s Test settings, and on production its Live
        settings.
      </p>
      {status === 'loading' && <p className="pc-muted">Loading webhook status…</p>}
      {status === null && <Alert tone="danger">Webhook status could not be loaded.</Alert>}
      {status !== 'loading' && status !== null && (
        <ul className="pc-admin__list">
          {status.map((g) => (
            <li key={g.gateway} className="pc-stack">
              <strong>{GATEWAY_LABELS[g.gateway] ?? g.gateway}</strong>
              <p className="pc-small">
                Webhook URL: <code>{g.webhookUrl}</code>
              </p>
              <p className="pc-muted">
                {g.lastGenuineAt !== null
                  ? `Last genuine webhook ${formatWhen(g.lastGenuineAt)}${g.lastGenuineEvent !== null ? ` (${g.lastGenuineEvent})` : ''}.`
                  : 'No genuine webhook received yet.'}
              </p>
              {g.lastRejectedAt !== null && (
                <p className="pc-muted">
                  Last refused webhook {formatWhen(g.lastRejectedAt)}: {REJECTION_LABELS[g.lastRejectedReason ?? ''] ?? 'refused'}.
                </p>
              )}
            </li>
          ))}
        </ul>
      )}
    </Card>
  );
}
