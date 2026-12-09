<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;

/**
 * A genuine refund webhook (PY-30). It names the original payment, by our
 * reference (Paystack) or the gateway's transaction ID (Flutterwave), and is
 * only a reason to check that payment's submitted refunds sooner.
 */
final readonly class RefundHint
{
    public function __construct(
        public Gateway $gateway,
        public string $event,
        public ?PaymentReference $reference,
        public ?string $gatewayTransactionId,
    ) {
        if (preg_match('/^refund\.[a-z_]+$/D', $event) !== 1) {
            throw new \InvalidArgumentException('Refund event names are refund.<word>.');
        }
        if (($reference === null) === ($gatewayTransactionId === null)) {
            throw new \InvalidArgumentException('A refund hint names the payment one way.');
        }
        if ($gatewayTransactionId !== null && preg_match('/^[1-9][0-9]{0,19}$/D', $gatewayTransactionId) !== 1) {
            throw new \InvalidArgumentException('Gateway transaction IDs are numeric.');
        }
    }
}
