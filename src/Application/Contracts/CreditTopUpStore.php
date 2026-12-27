<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\NewCreditTopUp;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Domain\Money\Currency;

/**
 * Top-ups of account credit (THREAT-MODEL-PAYMENTS.md §18). Every call is scoped by account.
 *
 * @phpstan-type TopUpRow array{number: string, reference: string, gateway: string, state: 'added'|'open'|'review', credit: int, fee: int, refunded: int, currency: string, created_at: string, paid_at: ?string}
 */
interface CreditTopUpStore
{
    /** The account's credit and the most it may add now (TF-3). For showing only: create() decides again. */
    public function standing(string $accountId, Currency $currency, \DateTimeImmutable $now): TopUpStanding;

    /**
     * TF-2 to TF-4, one transaction under the account row lock: checks the
     * person's confirmed email, the billing currency and every limit again,
     * fixes the currency, and writes the top-up with its `initiated` payment
     * attempt.
     *
     * @return string the top-up's number
     * @throws PaymentRefused
     * @throws DuplicateIdempotencyKey when a concurrent request already used the key
     */
    public function create(NewCreditTopUp $topUp): string;

    /**
     * The account's top-ups that are paid, open or held for Billing, newest first.
     *
     * @return list<TopUpRow>
     */
    public function recent(string $accountId, int $limit): array;
}
