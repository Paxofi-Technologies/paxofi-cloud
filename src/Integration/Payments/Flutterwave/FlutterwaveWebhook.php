<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Payments\Flutterwave;

use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\WebhookHint;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Integration\Payments\GatewayResponses;

/** Reads a Flutterwave event whose secret hash was already checked (PY-7, PY-30). */
final class FlutterwaveWebhook
{
    /** @param array<array-key, mixed> $document */
    public static function hint(array $document): WebhookHint|RefundHint|null
    {
        $event = $document['event'] ?? null;
        $data = $document['data'] ?? null;
        $refund = self::refundHint($event, $data, $document);
        if ($refund !== null) {
            return $refund;
        }
        if ($event !== 'charge.completed' || !is_array($data) || !is_string($data['tx_ref'] ?? null)) {
            return null;
        }
        $reference = PaymentReference::tryFrom($data['tx_ref']);

        return $reference === null ? null : new WebhookHint(Gateway::Flutterwave, $reference, $event);
    }

    /**
     * PY-30: a refund event names the original transaction by its numeric
     * ID. Only a reason to check sooner, so both payload shapes are read.
     *
     * @param array<array-key, mixed> $document
     */
    private static function refundHint(mixed $event, mixed $data, array $document): ?RefundHint
    {
        if (is_string($event) && preg_match('/^refund\.[a-z_]+$/D', $event) === 1 && is_array($data)) {
            $transactionId = GatewayResponses::transactionId($data['tx_id'] ?? $data['TransactionId'] ?? null);

            return $transactionId === null ? null : new RefundHint(Gateway::Flutterwave, $event, null, $transactionId);
        }
        if ($event === null && isset($document['AmountRefunded'])) {
            $transactionId = GatewayResponses::transactionId($document['TransactionId'] ?? null);

            return $transactionId === null ? null : new RefundHint(Gateway::Flutterwave, 'refund.completed', null, $transactionId);
        }

        return null;
    }
}
