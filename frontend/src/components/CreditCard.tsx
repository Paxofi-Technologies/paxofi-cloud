import type { ReactNode } from 'react';
import { CREDIT_ON_HOLD } from '../lib/credit';
import { formatMoney, type Money } from '../lib/money';
import { Badge } from './Badge';
import { WalletIcon } from './icons';

/** The account's credit balance: the amount first, then what it is for. On hold (payments TF-11) it is shown but cannot be used. */
export function CreditCard({ credit, wide = false, onHold = false, action }: { credit: Money; wide?: boolean; onHold?: boolean; action?: ReactNode }) {
  return (
    <section className={`pc-wallet${wide ? ' pc-wallet--wide' : ''}`} aria-label="Account credit">
      <div className="pc-wallet__top">
        <h2 className="pc-wallet__label">Account credit</h2>
        <span className="pc-wallet__icon">
          <WalletIcon />
        </span>
      </div>
      <p className="pc-wallet__amount">
        {formatMoney(credit)} {onHold && <Badge tone="warning">On hold</Badge>}
      </p>
      <p className="pc-wallet__note">
        {onHold ? CREDIT_ON_HOLD : 'Pays your invoices, and domains and hosting that you set to renew from credit.'}
      </p>
      {!onHold && action}
    </section>
  );
}
