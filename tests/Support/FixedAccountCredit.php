<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\AccountCredit;
use PaxofiCloud\Application\Contracts\CreditStanding;
use PaxofiCloud\Application\Payments\CreditPayment;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;

/** Account credit of a fixed size that pays any order it is asked to; a null total stands for a payment that lost a race. */
final class FixedAccountCredit implements AccountCredit
{
    /** @var list<array{account: string, order: string}> */
    public array $asked = [];

    public function __construct(public int $available = 0, public ?Money $total = null, public bool $onHold = false)
    {
    }

    public function available(string $accountId, Currency $currency): int
    {
        return $this->standing($accountId, $currency)->spendable();
    }

    public function standing(string $accountId, Currency $currency): CreditStanding
    {
        return new CreditStanding($this->available, $this->onHold);
    }

    public function payOrder(string $accountId, string $orderId, \DateTimeImmutable $now): ?CreditPayment
    {
        $this->asked[] = ['account' => $accountId, 'order' => $orderId];

        return $this->total === null ? null : new CreditPayment($orderId, str_repeat('d', 32), 'PXC-2026-000042', $this->total);
    }
}
