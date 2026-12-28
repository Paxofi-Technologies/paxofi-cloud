<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\RefundStore;
use PaxofiCloud\Application\Payments\NewRefund;
use PaxofiCloud\Application\Payments\RefundOutcome;
use PaxofiCloud\Application\Payments\RefundRefused;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\RefundReason;
use PaxofiCloud\Domain\Payments\RefundState;

/** Records what the service asked for; the money rules are tested against MySQL. */
final class StubRefundStore implements RefundStore
{
    /** @var list<NewRefund> */
    public array $requests = [];
    /** @var list<list<string|bool>> */
    public array $decisions = [];
    public ?RefundOutcome $next = null;
    public ?RefundRefused $refusal = null;
    /** @var list<array<string, mixed>> */
    public array $rows = [];
    public ?RefundState $listedState = null;

    public function request(NewRefund $refund): RefundOutcome
    {
        if ($this->refusal !== null) {
            throw $this->refusal;
        }
        $this->requests[] = $refund;

        return $this->next ?? throw new \LogicException('No outcome scripted.');
    }

    public function approve(string $refundId, string $staffId, \DateTimeImmutable $now): RefundOutcome
    {
        return $this->decide(['approve', $refundId, $staffId]);
    }

    public function reject(string $refundId, string $staffId, \DateTimeImmutable $now): RefundOutcome
    {
        return $this->decide(['reject', $refundId, $staffId]);
    }

    public function cancel(string $refundId, string $staffId, bool $mayCancelAny, \DateTimeImmutable $now): RefundOutcome
    {
        return $this->decide(['cancel', $refundId, $staffId, $mayCancelAny]);
    }

    public function retry(string $refundId, \DateTimeImmutable $now): RefundOutcome
    {
        return $this->decide(['retry', $refundId]);
    }

    public function settle(string $refundId, bool $paid, string $staffId, \DateTimeImmutable $now): RefundOutcome
    {
        return $this->decide(['settle', $refundId, $paid, $staffId]);
    }

    public function list(?RefundState $state, int $limit): array
    {
        $this->listedState = $state;

        /** @phpstan-ignore return.type (only the fields the service reads) */
        return $this->rows;
    }

    public function noticeDetails(string $refundId): array
    {
        return ['invoice_number' => 'PXC-2026-000042', 'order_number' => 'PXO-2026-000042', 'owner_email' => 'owner@example.ng', 'owner_name' => 'Ada Obi'];
    }

    public function recordExternal(string $refundId, Gateway $gateway, string $gatewayRefundId, RefundReason $reason, ?string $note, string $staffId, \DateTimeImmutable $now): RefundOutcome
    {
        return $this->decide(['record_external', $gateway->value, $gatewayRefundId, $reason->value, $note ?? '', $staffId]);
    }

    /** @param list<string|bool> $decision */
    private function decide(array $decision): RefundOutcome
    {
        if ($this->refusal !== null) {
            throw $this->refusal;
        }
        $this->decisions[] = $decision;

        return $this->next ?? throw new \LogicException('No outcome scripted.');
    }
}
