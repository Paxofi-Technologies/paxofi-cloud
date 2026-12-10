<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Domain\Payments\Gateway;

/**
 * The last genuine and the last rejected webhook per gateway
 * (THREAT-MODEL-PAYMENTS.md §13.3, ER-9, PT-72). No payload, IP address or
 * reference is kept.
 */
interface WebhookStatusStore
{
    /** A webhook whose signature checked out; the event name is null when we do not read it. */
    public function genuine(Gateway $gateway, ?string $event, \DateTimeImmutable $at): void;

    /** A rejected webhook, called only when the rejection is audited (at most once a minute per gateway and reason). */
    public function rejected(Gateway $gateway, string $reason, \DateTimeImmutable $at): void;

    /**
     * @return list<array{gateway: string, last_genuine_at: ?\DateTimeImmutable, last_genuine_event: ?string, last_rejected_at: ?\DateTimeImmutable, last_rejected_reason: ?string}>
     *         one entry per gateway, in Gateway::cases() order
     */
    public function all(): array;
}
