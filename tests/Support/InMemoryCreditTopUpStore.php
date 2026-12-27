<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\CreditTopUpStore;
use PaxofiCloud\Application\Contracts\TopUpStanding;
use PaxofiCloud\Application\Payments\NewCreditTopUp;
use PaxofiCloud\Application\Payments\NewPaymentAttempt;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Domain\Money\Currency;

/** Records top-ups and their attempts; the limits themselves are tested on MySQL (CreditTopUpIntegrationTest). */
final class InMemoryCreditTopUpStore implements CreditTopUpStore
{
    /** @var list<NewCreditTopUp> */
    public array $created = [];
    public ?PaymentRefused $refuse = null;
    public TopUpStanding $standing;

    public function __construct(private readonly InMemoryPaymentAttemptStore $attempts)
    {
        $this->standing = new TopUpStanding(0, 50_000_000);
    }

    public function standing(string $accountId, Currency $currency, \DateTimeImmutable $now): TopUpStanding
    {
        return $this->standing;
    }

    public function create(NewCreditTopUp $topUp): string
    {
        if ($this->refuse !== null) {
            throw $this->refuse;
        }
        $this->attempts->create(new NewPaymentAttempt(
            $topUp->attemptId, $topUp->reference, $topUp->accountId, $topUp->id, $topUp->requestedBy, $topUp->gateway,
            $topUp->credit->add($topUp->fee), $topUp->idempotencyKey, $topUp->requestHash, $topUp->createdAt, $topUp->fee->minorUnits,
        ));
        $this->created[] = $topUp;

        return 'PXT-2026-000001';
    }

    public function recent(string $accountId, int $limit): array
    {
        $rows = [];
        foreach ($this->created as $topUp) {
            if ($topUp->accountId === $accountId) {
                $rows[] = [
                    'number' => 'PXT-2026-000001', 'reference' => $topUp->reference->value, 'gateway' => $topUp->gateway->value, 'state' => 'open', 'credit' => $topUp->credit->minorUnits,
                    'fee' => $topUp->fee->minorUnits, 'refunded' => 0, 'currency' => $topUp->credit->currency->value, 'created_at' => $topUp->createdAt->format(\DATE_ATOM), 'paid_at' => null,
                ];
            }
        }

        return array_slice($rows, 0, $limit);
    }
}
