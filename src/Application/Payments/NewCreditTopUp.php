<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;

/** A top-up and its one payment attempt as the web tier creates them (TF-4): `$credit` is added, `$credit` plus the processing fee is paid. */
final readonly class NewCreditTopUp
{
    public function __construct(
        public string $id,
        public string $attemptId,
        public PaymentReference $reference,
        public string $accountId,
        public string $requestedBy,
        public Gateway $gateway,
        public Money $credit,
        public Money $fee,
        public string $idempotencyKey,
        public string $requestHash,
        public \DateTimeImmutable $createdAt,
    ) {
        if ($credit->minorUnits <= 0 || $fee->minorUnits < 0 || $fee->currency !== $credit->currency) {
            throw new \InvalidArgumentException('A top-up is a positive amount and a fee in the same currency.');
        }
    }
}
