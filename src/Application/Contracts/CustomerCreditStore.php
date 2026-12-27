<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\CreditHoldRefused;

/**
 * Customers' credit as staff see it, and holds on it (THREAT-MODEL-PAYMENTS.md TF-10, TF-11).
 *
 * @phpstan-type OutsideRow array{gateway: string, gateway_refund_id: string, amount_minor: int, currency: string, status: string, first_seen_at: string, awaiting_approval: bool}
 * @phpstan-type StaffTopUpRow array{number: string, reference: string, gateway: string, state: 'added'|'open'|'review', credit: int, fee: int, refunded: int, refundable: int, currency: string, created_at: string, paid_at: ?string, outside: list<OutsideRow>}
 * @phpstan-type CustomerCreditRow array{account_id: string, account_name: string, owner_name: ?string, owner_email: ?string, currency: ?string, credit: int, hold: array{held_at: string, held_by: string, held_by_name: string, note: string}|null, top_ups: list<StaffTopUpRow>}
 */
interface CustomerCreditStore
{
    /**
     * Exact matches only: the owner's email, the account's ID, a top-up's
     * number or a payment's reference.
     *
     * @return list<CustomerCreditRow>
     */
    public function find(string $text, int $accounts, int $topUps): array;

    /**
     * Under the account's credit lock, so nothing can be spent while it is placed.
     *
     * @throws CreditHoldRefused
     */
    public function hold(string $holdId, string $accountId, string $staffId, string $note, \DateTimeImmutable $now): void;

    /**
     * Never by the member who placed it.
     *
     * @return string the hold's ID
     * @throws CreditHoldRefused
     */
    public function lift(string $accountId, string $staffId, string $note, \DateTimeImmutable $now): string;
}
