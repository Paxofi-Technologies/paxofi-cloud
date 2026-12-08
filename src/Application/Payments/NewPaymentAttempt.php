<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;

/** A payment attempt as the web tier creates it: state `initiated`, amount = the invoice balance plus any processing fee (PY-5, PY-20). */
final readonly class NewPaymentAttempt
{
    public function __construct(
        public string $id,
        public PaymentReference $reference,
        public string $accountId,
        public string $invoiceId,
        public string $initiatedBy,
        public Gateway $gateway,
        public Money $amount,
        public string $idempotencyKey,
        public string $requestHash,
        public \DateTimeImmutable $createdAt,
        /** The part of $amount that is the payment processing fee (PY-20). */
        public int $surchargeMinor = 0,
    ) {
        if ($amount->minorUnits <= 0) {
            throw new \InvalidArgumentException('A payment is for a positive amount.');
        }
        if ($surchargeMinor < 0 || $surchargeMinor >= $amount->minorUnits) {
            throw new \InvalidArgumentException('The processing fee is part of the amount.');
        }
    }
}
