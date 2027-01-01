<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\Transfers;

use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Domain\Money\Money;

/**
 * Paystack's own answer about one payment named by Paystack's reference
 * (THREAT-MODEL-PAYMENTS.md BT-5). Only what placing a transfer needs; the
 * sender's name, bank and account number are never read into it (BT-15).
 */
final readonly class TransferVerification
{
    public const string CHANNEL = 'dedicated_nuban';

    public function __construct(
        public string $reference,
        public PaymentOutcome $outcome,
        public ?Money $amount = null,
        public ?string $gatewayTransactionId = null,
        public ?string $channel = null,
        public ?string $customerCode = null,
        public ?string $receivingAccount = null,
        public ?Money $fee = null,
        public ?\DateTimeImmutable $paidAt = null,
    ) {
    }
}
