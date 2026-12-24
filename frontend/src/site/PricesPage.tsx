import { DomainPriceListView } from '../screens/DomainPriceList';
import { PageHero, PublicLayout } from './PublicLayout';

/**
 * The public price list (PW-7): amounts come from the API in minor units and
 * are labelled indicative; checkout shows the final amount.
 */
export function PricesPage({ fetchImpl, onPick }: { fetchImpl?: typeof fetch | undefined; onPick: (tld: string) => void }) {
  return (
    <PublicLayout current="/prices" wide>
      <div className="pc-publicpage">
        <PageHero title="Domain prices">
          <p>Prices are for the first year and before VAT. Checkout shows the final amount, including VAT, before you pay.</p>
        </PageHero>
        <DomainPriceListView
          fetchImpl={fetchImpl}
          onPick={onPick}
          unavailable={
            <p className="pc-publicpage__empty">
              Prices are not available right now. Please try again in a moment, or <a href="/search">search for a name</a>.
            </p>
          }
        />
      </div>
    </PublicLayout>
  );
}
