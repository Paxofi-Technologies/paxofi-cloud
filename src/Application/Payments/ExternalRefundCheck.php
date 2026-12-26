<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\Gateway;

/** A payment due to be checked for refunds made outside PaxofiCloud (payments §13, ER-1, ER-2). */
final readonly class ExternalRefundCheck
{
    public function __construct(
        public string $attemptId,
        public int $checksDone,
        public Gateway $gateway,
        public ?string $gatewayTransactionId,
        public Currency $currency,
        public string $accountId,
        /** Null for a top-up (TF-10). */
        public ?string $invoiceId,
        /** The invoice's number, or the top-up's. */
        public string $invoiceNumber,
    ) {
    }
}
