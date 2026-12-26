import { useEffect, useState } from 'react';
import { Badge, Card } from '../components';
import { WalletIcon } from '../components/icons';
import { fetchTopUps, type TopUp } from '../lib/credit';
import { formatMoney } from '../lib/money';
import { GATEWAY_LABELS, isGateway } from '../lib/payments';

const STATES: Record<string, { label: string; tone: 'success' | 'warning' | 'neutral' }> = {
  added: { label: 'Added', tone: 'success' },
  open: { label: 'Waiting for payment', tone: 'neutral' },
  review: { label: 'Being checked', tone: 'warning' },
};

/** Money the customer added to their credit (THREAT-MODEL-PAYMENTS.md TF-8). Left out until there is some. */
export function TopUpsCard({ fetchImpl }: { fetchImpl?: typeof fetch | undefined }) {
  const [topUps, setTopUps] = useState<TopUp[] | null>(null);

  useEffect(() => {
    let active = true;
    void fetchTopUps(fetchImpl).then((list) => {
      if (active) setTopUps(list);
    });
    return () => {
      active = false;
    };
  }, [fetchImpl]);

  if (topUps === null || topUps.length === 0) return null;
  return (
    <Card title="Top-ups" icon={<WalletIcon />} subtitle="Payment receipts, not tax invoices. You get an invoice for each service you buy.">
      <div className="pc-table-scroll pc-table-scroll--stack">
        <table className="pc-table" role="table">
          <thead role="rowgroup">
            <tr role="row">
              <th scope="col" role="columnheader">Receipt</th>
              <th scope="col" role="columnheader">Date</th>
              <th scope="col" role="columnheader">Paid with</th>
              <th scope="col" role="columnheader">Status</th>
              <th scope="col" role="columnheader" className="pc-num">
                Fee
              </th>
              <th scope="col" role="columnheader" className="pc-num">
                Added to credit
              </th>
            </tr>
          </thead>
          <tbody role="rowgroup">
            {topUps.map((t) => {
              const state = STATES[t.state] ?? { label: t.state, tone: 'neutral' as const };
              return (
                <tr role="row" key={t.number}>
                  <td role="cell" className="pc-nowrap">
                    <strong>{t.number}</strong>
                  </td>
                  <td role="cell" data-label="Date">
                    {new Date(t.paidAt ?? t.createdAt).toLocaleString('en-NG', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Africa/Lagos' })}
                  </td>
                  <td role="cell" data-label="Paid with">{isGateway(t.gateway) ? GATEWAY_LABELS[t.gateway] : t.gateway}</td>
                  <td role="cell" data-label="Status">
                    <Badge tone={state.tone}>{state.label}</Badge>
                  </td>
                  <td role="cell" className="pc-num" data-label="Fee">{formatMoney({ minor: t.fee, currency: t.currency })}</td>
                  <td role="cell" className="pc-num" data-label="Added to credit">
                    {t.state === 'added' ? formatMoney({ minor: t.credit, currency: t.currency }) : '–'}
                    {t.refunded > 0 && <span className="pc-muted pc-small pc-block">{formatMoney({ minor: t.refunded, currency: t.currency })} returned to you</span>}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    </Card>
  );
}
