<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Domain\Money\Money;

/** An invoice paid from account credit (THREAT-MODEL-PAYMENTS.md AR-1). */
final readonly class CreditPayment
{
    public function __construct(
        public string $orderId,
        public string $invoiceId,
        public string $invoiceNumber,
        public Money $amount,
    ) {
    }
}
