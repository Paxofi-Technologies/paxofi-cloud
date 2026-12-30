<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Domain\Money\Money;

/**
 * One successful payment in a gateway's own list (THREAT-MODEL-RECONCILIATION.md
 * RC-2). Nothing about the customer or the card is carried. The amount is null
 * for a currency we do not take.
 */
final readonly class ListedPayment
{
    public function __construct(public string $gatewayTransactionId, public string $reference, public ?Money $amount)
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $gatewayTransactionId) !== 1) {
            throw new \InvalidArgumentException('Gateway transaction IDs are numeric.');
        }
    }
}
