<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Payments\RefundDestination;
use PaxofiCloud\Domain\Payments\RefundReason;

/** A checked refund request (PY-22). The amount is in the payment's currency; the store checks it against what is refundable. */
final readonly class NewRefund
{
    public function __construct(
        public string $id,
        public PaymentReference $payment,
        public int $amountMinor,
        public RefundDestination $destination,
        public RefundReason $reason,
        public ?string $note,
        public string $requestedBy,
        public \DateTimeImmutable $at,
    ) {
        if ($amountMinor <= 0 || preg_match('/^[a-f0-9]{32}$/', $id) !== 1 || preg_match('/^[a-f0-9]{32}$/', $requestedBy) !== 1) {
            throw new \InvalidArgumentException('A refund has an ID, a requester and a positive amount.');
        }
    }
}
