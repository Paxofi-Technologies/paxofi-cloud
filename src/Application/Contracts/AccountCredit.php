<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\CreditPayment;
use PaxofiCloud\Domain\Money\Currency;

/**
 * Spending a customer's account credit (THREAT-MODEL-PAYMENTS.md §16,
 * AR-1 to AR-5; THREAT-MODEL-PROVISIONING.md PV-239, PV-240). Credit is
 * derived from the ledger (LED-003); nothing here stores a balance.
 */
interface AccountCredit
{
    /**
     * AR-2: the ledger credit for the account and currency, less gateway
     * refunds that will take credit when they pay out. Never negative.
     */
    public function available(string $accountId, Currency $currency): int;

    /**
     * PV-240, AR-3, AR-5: pays the order's unpaid invoice from credit, in one
     * transaction under the account row lock, only when the available credit
     * covers the whole total. Null when nothing was paid (not enough credit,
     * or the invoice is no longer unpaid).
     */
    public function payOrder(string $accountId, string $orderId, \DateTimeImmutable $now): ?CreditPayment;
}
