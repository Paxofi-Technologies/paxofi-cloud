<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\GatewayEventStore;
use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\TransferHint;
use PaxofiCloud\Application\Payments\WebhookHint;

/** Gateway events in memory, keyed like the MySQL store so a replay is a no-op. */
final class InMemoryGatewayEventStore implements GatewayEventStore
{
    /** @var array<string, array{gateway: string, event: string, reference: string, payload: string}> */
    public array $events = [];
    /** @var list<string> references whose next check was brought forward */
    public array $broughtForward = [];
    /** @var list<RefundHint> refund events recorded (PY-30) */
    public array $refundEvents = [];
    /** @var list<string> transfer references recorded (BT-5) */
    public array $transfers = [];

    public function record(WebhookHint $hint, string $payloadSha256, \DateTimeImmutable $now): bool
    {
        $key = $hint->gateway->value . '|' . hash('sha256', $hint->event . '|' . $hint->reference->value . '|' . $payloadSha256);
        if (isset($this->events[$key])) {
            return false;
        }
        $this->events[$key] = ['gateway' => $hint->gateway->value, 'event' => $hint->event, 'reference' => $hint->reference->value, 'payload' => $payloadSha256];
        $this->broughtForward[] = $hint->reference->value;

        return true;
    }

    public function recordRefund(RefundHint $hint, string $payloadSha256, \DateTimeImmutable $now): bool
    {
        $key = $hint->gateway->value . '|refund|' . hash('sha256', $hint->event . '|' . ($hint->reference->value ?? $hint->gatewayTransactionId) . '|' . $payloadSha256);
        if (isset($this->events[$key])) {
            return false;
        }
        $this->events[$key] = ['gateway' => $hint->gateway->value, 'event' => $hint->event, 'reference' => $hint->reference->value ?? (string) $hint->gatewayTransactionId, 'payload' => $payloadSha256];
        $this->refundEvents[] = $hint;

        return true;
    }

    public function recordTransfer(TransferHint $hint, string $payloadSha256, \DateTimeImmutable $now): bool
    {
        if (in_array($hint->reference, $this->transfers, true)) {
            return false;
        }
        $this->transfers[] = $hint->reference;

        return true;
    }
}
