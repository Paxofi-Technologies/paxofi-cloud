<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Domain\Money\Money;

/**
 * The gateway's answer about one refund: its ID, where it is, and what it is
 * for. Only these fields are read from the gateway (PT-54); the caller
 * compares the transaction and amount with ours before acting (PT-49).
 */
final readonly class GatewayRefund
{
    public function __construct(
        public string $gatewayRefundId,
        public GatewayRefundStatus $status,
        public ?string $gatewayTransactionId,
        public ?Money $amount,
        public ?string $note = null,
    ) {
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $gatewayRefundId) !== 1) {
            throw new \InvalidArgumentException('Gateway refund IDs are numeric.');
        }
        if ($gatewayTransactionId !== null && preg_match('/^[1-9][0-9]{0,19}$/D', $gatewayTransactionId) !== 1) {
            throw new \InvalidArgumentException('Gateway transaction IDs are numeric.');
        }
    }

    /** The refund is for our payout: same transaction (when the gateway names it), same amount and currency. */
    public function matches(RefundPayout $payout): bool
    {
        return ($this->gatewayTransactionId === null || $this->gatewayTransactionId === $payout->gatewayTransactionId)
            && $this->amount !== null
            && $this->amount->currency === $payout->amount->currency
            && $this->amount->minorUnits === $payout->amount->minorUnits;
    }
}
