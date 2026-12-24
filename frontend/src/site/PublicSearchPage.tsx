import { DomainSearchScreen } from '../screens/DomainSearchScreen';
import { PublicLayout } from './PublicLayout';

/**
 * Domain search for visitors (PW-2): the same public search and price list as
 * the portal, with no cart. Buying starts with creating an account (PW-6).
 */
export function PublicSearchPage({ initialName, fetchImpl }: { initialName: string; fetchImpl?: typeof fetch | undefined }) {
  return (
    <PublicLayout current="/search" wide>
      <DomainSearchScreen visitor initialQuery={initialName} fetchImpl={fetchImpl} />
    </PublicLayout>
  );
}
