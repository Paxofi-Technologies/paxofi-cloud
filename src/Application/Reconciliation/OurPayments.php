<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

use PaxofiCloud\Domain\Payments\Gateway;

/**
 * Our payment attempts, as far as comparing them goes (THREAT-MODEL-RECONCILIATION.md RC-3, RC-4).
 *
 * @phpstan-type PaymentRow array{id: string, reference: string, state: string, transaction: ?string, paid_minor: ?int, paid_currency: ?string, created_at: \DateTimeImmutable}
 */
interface OurPayments
{
    /** @return list<Gateway> those with a key in this environment */
    public function gateways(): array;

    /**
     * @param list<string> $references
     * @return array<string, PaymentRow> by reference
     */
    public function byReference(Gateway $gateway, array $references): array;

    /**
     * Payments started since $from and paid before $until that are still booked in full.
     *
     * @return list<PaymentRow>
     */
    public function booked(Gateway $gateway, \DateTimeImmutable $from, \DateTimeImmutable $until): array;

    /** The ordinary check is due now, as after a webhook (PY-12). False when the attempt never had a payment page. */
    public function checkNow(string $attemptId, \DateTimeImmutable $now): bool;
}
