import type { ReactNode } from 'react';
import { formatMoney, type Money } from '../lib/money';
import { WalletIcon } from './icons';

/** The account's credit balance: the amount first, then what it is for. */
export function CreditCard({ credit, wide = false, action }: { credit: Money; wide?: boolean; action?: ReactNode }) {
  return (
    <section className={`pc-wallet${wide ? ' pc-wallet--wide' : ''}`} aria-label="Account credit">
      <div className="pc-wallet__top">
        <h2 className="pc-wallet__label">Account credit</h2>
        <span className="pc-wallet__icon">
          <WalletIcon />
        </span>
      </div>
      <p className="pc-wallet__amount">{formatMoney(credit)}</p>
      <p className="pc-wallet__note">Pays your invoices, and domains and hosting that you set to renew from credit.</p>
      {action}
    </section>
  );
}
