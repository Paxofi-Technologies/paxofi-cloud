<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferIn;

/**
 * One transfer as the customer sees it (PV-270): the name, the order, and a
 * state worked out from the order, the job and the transfer row. No code,
 * registrar or cost.
 */
final readonly class TransferInView
{
    public const string AWAITING_PAYMENT = 'awaiting_payment';
    public const string STARTING = 'starting';
    public const string AT_REGISTRAR = 'at_registrar';
    public const string COMPLETED = 'completed';
    public const string REFUSED = 'refused';
    public const string WITH_STAFF = 'with_staff';
    /** PV-287: paid and waiting for the staff check before it starts. */
    public const string CHECKING = 'checking';
    public const string CANCELLED = 'cancelled';

    public function __construct(
        public string $domain,
        public string $orderId,
        public string $orderNumber,
        public string $state,
        public \DateTimeImmutable $placedAt,
        public ?\DateTimeImmutable $sentAt,
        public ?\DateTimeImmutable $completedAt,
    ) {
    }

    /**
     * The customer-facing state from the order status, the job state and whether the transfer was sent.
     */
    public static function stateOf(string $orderStatus, ?string $jobState, bool $sent, bool $completed): string
    {
        return match (true) {
            $completed || $jobState === 'succeeded' => self::COMPLETED,
            $orderStatus === 'pending_payment' => self::AWAITING_PAYMENT,
            in_array($orderStatus, ['expired', 'cancelled'], true) => self::CANCELLED,
            $jobState === 'failed' || in_array($orderStatus, ['refunded', 'failed'], true) => self::REFUSED,
            $orderStatus === 'fraud_review' => self::CHECKING,
            $jobState === 'needs_staff' => self::WITH_STAFF,
            $sent => self::AT_REGISTRAR,
            default => self::STARTING,
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'domain' => $this->domain,
            'order_id' => $this->orderId,
            'order_number' => $this->orderNumber,
            'state' => $this->state,
            'placed_at' => $this->placedAt->format(\DATE_ATOM),
            'sent_at' => $this->sentAt?->format(\DATE_ATOM),
            'completed_at' => $this->completedAt?->format(\DATE_ATOM),
        ];
    }
}
