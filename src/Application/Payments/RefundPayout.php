<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;

/**
 * One gateway refund to pay out or follow (THREAT-MODEL-PAYMENTS.md PY-27,
 * PY-28). The transaction is the one PY-8 verified for the attempt, never
 * anything from a request.
 */
final readonly class RefundPayout
{
    public function __construct(
        public string $refundId,
        public string $accountId,
        public string $attemptId,
        public Gateway $gateway,
        public PaymentReference $reference,
        public string $gatewayTransactionId,
        public Money $amount,
        public ?string $gatewayRefundId,
        public int $checks,
        public \DateTimeImmutable $submittedAt,
    ) {
        if (preg_match('/^[0-9a-f]{32}$/D', $refundId) !== 1) {
            throw new \InvalidArgumentException('Refund IDs are 32 lower-case hex characters.');
        }
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $gatewayTransactionId) !== 1) {
            throw new \InvalidArgumentException('Gateway transaction IDs are numeric.');
        }
        if ($gatewayRefundId !== null && preg_match('/^[1-9][0-9]{0,19}$/D', $gatewayRefundId) !== 1) {
            throw new \InvalidArgumentException('Gateway refund IDs are numeric.');
        }
        if ($amount->minorUnits <= 0) {
            throw new \InvalidArgumentException('A payout is for a positive amount.');
        }
    }

    /** The text put in the gateway's refund note, so a refund whose answer was lost can be found again (PY-28). */
    public function note(): string
    {
        return 'PaxofiCloud refund ' . $this->refundId;
    }
}
