import { DomainPriceListView } from '../screens/DomainPriceList';
import { PublicLayout } from './PublicLayout';

/**
 * The public price list (PW-7): amounts come from the API in minor units and
 * are labelled indicative; checkout shows the final amount.
 */
export function PricesPage({ fetchImpl, onPick }: { fetchImpl?: typeof fetch | undefined; onPick: (tld: string) => void }) {
  return (
    <PublicLayout current="/prices">
      <div className="pc-stack">
        <div>
          <h1>Domain prices</h1>
          <p className="pc-muted">
            Prices are for the first year and before VAT. Checkout shows the final amount, including VAT, before you pay.
          </p>
        </div>
        <DomainPriceListView fetchImpl={fetchImpl} onPick={onPick} />
      </div>
    </PublicLayout>
  );
}
