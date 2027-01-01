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

    /**
     * PAYMENTS BT-11: a payment that carries no reference of ours may be a bank
     * transfer into one of our transfer accounts. True when it was already
     * credited as one; otherwise it is recorded as a transfer to check (by the
     * gateway's reference, when it gave one) and false is returned. It never
     * credits anything itself.
     */
    public function transfer(Gateway $gateway, string $gatewayTransactionId, string $reference, \DateTimeImmutable $now): bool;
}
