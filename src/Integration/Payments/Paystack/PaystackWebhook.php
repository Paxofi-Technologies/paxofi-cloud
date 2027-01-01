<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Payments\Paystack;

use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\TransferHint;
use PaxofiCloud\Application\Payments\Transfers\TransferReference;
use PaxofiCloud\Application\Payments\Transfers\TransferVerification;
use PaxofiCloud\Application\Payments\WebhookHint;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;

/** Reads a Paystack event whose signature was already checked (PY-7, PY-30). */
final class PaystackWebhook
{
    /** PY-30: refund events; each only brings a check of the payment's refunds forward. */
    public const array REFUND_EVENTS = ['refund.pending', 'refund.processing', 'refund.processed', 'refund.failed'];

    /** @param array<array-key, mixed> $document */
    public static function hint(array $document): WebhookHint|RefundHint|TransferHint|null
    {
        $event = $document['event'] ?? null;
        $data = $document['data'] ?? null;
        if (!is_array($data)) {
            return null;
        }
        if (in_array($event, self::REFUND_EVENTS, true)) {
            // PY-30: the refund names the original payment by our reference.
            $reference = is_string($data['transaction_reference'] ?? null) ? PaymentReference::tryFrom($data['transaction_reference']) : null;

            return $reference === null ? null : new RefundHint(Gateway::Paystack, $event, $reference, null);
        }
        if ($event !== 'charge.success' || !is_string($data['reference'] ?? null)) {
            return null;
        }
        $reference = PaymentReference::tryFrom($data['reference']);
        if ($reference !== null) {
            return new WebhookHint(Gateway::Paystack, $reference, $event);
        }
        // BT-5: a transfer into one of our bank transfer accounts carries Paystack's own reference.
        $authorization = is_array($data['authorization'] ?? null) ? $data['authorization'] : [];
        $channel = $data['channel'] ?? $authorization['channel'] ?? null;
        $transfer = TransferReference::valid($data['reference']);

        return $channel === TransferVerification::CHANNEL && $transfer !== null ? new TransferHint(Gateway::Paystack, $transfer, $event) : null;
    }
}
