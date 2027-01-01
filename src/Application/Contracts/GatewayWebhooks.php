<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\TransferHint;
use PaxofiCloud\Application\Payments\WebhookHint;
use PaxofiCloud\Application\Payments\WebhookRejected;
use PaxofiCloud\Domain\Payments\Gateway;

/**
 * Reads gateway webhooks (THREAT-MODEL-PAYMENTS.md PY-7, WK-2). Apart from
 * PaymentGateway, because payments-web can check a webhook but holds no key
 * to call a gateway with.
 */
interface GatewayWebhooks
{
    /**
     * Checks a webhook's signature over the raw body before reading it. Null
     * when the event is genuine but not one we act on. A refund event is a
     * RefundHint (PY-30).
     *
     * @param array<string, string> $headers lower-case names
     * @throws WebhookRejected
     * @throws GatewayUnavailable when the webhook secret cannot be loaded (WK-7)
     */
    public function hint(Gateway $gateway, string $rawBody, array $headers): WebhookHint|RefundHint|TransferHint|null;
}
