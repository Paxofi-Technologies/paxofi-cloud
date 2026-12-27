<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\CustomerCreditStore;
use PaxofiCloud\Application\Payments\CreditHoldRefused;

/** One customer, found by email, whose credit can be held. */
final class InMemoryCustomerCreditStore implements CustomerCreditStore
{
    /** @var array{id: string, held_at: string, held_by: string, held_by_name: string, note: string}|null */
    public ?array $hold = null;

    public function __construct(private readonly string $accountId, private readonly string $email)
    {
    }

    public function find(string $text, int $accounts, int $topUps): array
    {
        if ($text !== $this->email) {
            return [];
        }
        $hold = $this->hold;
        unset($hold['id']);

        return [[
            'account_id' => $this->accountId, 'account_name' => 'Ada', 'owner_name' => 'Ada Obi', 'owner_email' => $this->email, 'currency' => 'NGN', 'credit' => 500_000,
            'hold' => $hold, 'top_ups' => [],
        ]];
    }

    public function hold(string $holdId, string $accountId, string $staffId, string $note, \DateTimeImmutable $now): void
    {
        if ($this->hold !== null) {
            throw new CreditHoldRefused(CreditHoldRefused::ALREADY_HELD);
        }
        $this->hold = ['id' => $holdId, 'held_at' => $now->format(\DATE_ATOM), 'held_by' => $staffId, 'held_by_name' => 'Bola', 'note' => $note];
    }

    public function lift(string $accountId, string $staffId, string $note, \DateTimeImmutable $now): string
    {
        $hold = $this->hold ?? throw new CreditHoldRefused(CreditHoldRefused::NOT_HELD);
        if ($hold['held_by'] === $staffId) {
            throw new CreditHoldRefused(CreditHoldRefused::OWN_HOLD);
        }
        $this->hold = null;

        return $hold['id'];
    }
}
