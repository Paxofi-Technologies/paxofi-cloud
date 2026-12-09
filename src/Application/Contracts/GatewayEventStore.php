<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\WebhookHint;

/**
 * Genuine gateway webhooks (THREAT-MODEL-PAYMENTS.md PY-7). Recording an
 * event and bringing its attempt's next check forward happen together, and
 * the second delivery of the same event changes nothing.
 */
interface GatewayEventStore
{
    /**
     * Records the event once and, the first time only, makes the matching
     * open attempt due for its next gateway check now.
     *
     * @return bool false when the same event was already recorded (a retry or replay)
     */
    public function record(WebhookHint $hint, string $payloadSha256, \DateTimeImmutable $now): bool;

    /**
     * PY-30: records a refund event once, under the reference of the payment
     * it names, and the first time only makes that payment's submitted
     * refunds due for their next check now. It never changes a refund's state.
     *
     * @return bool false when the event names no payment of ours or was already recorded
     */
    public function recordRefund(RefundHint $hint, string $payloadSha256, \DateTimeImmutable $now): bool;
}
