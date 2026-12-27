<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\AccountCredit;
use PaxofiCloud\Application\Contracts\CreditStanding;
use PaxofiCloud\Application\Payments\CreditPayment;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;

/**
 * Account credit in memory: a balance per account and currency, and orders
 * paid from it whole or not at all. `$spendBeforePay` takes credit away
 * between the check and the payment, as a refund racing the run would.
 */
final class ScriptedAccountCredit implements AccountCredit
{
    /** @var array<string, int> "account|CUR" => minor units */
    public array $balances = [];
    /** @var list<array{account: string, order: string, amount: int}> */
    public array $paid = [];
    public int $spendBeforePay = 0;

    public function __construct(private readonly InMemoryOrderStore $orders)
    {
    }

    public function available(string $accountId, Currency $currency): int
    {
        return max(0, $this->balances[$accountId . '|' . $currency->value] ?? 0);
    }

    public function standing(string $accountId, Currency $currency): CreditStanding
    {
        return new CreditStanding($this->available($accountId, $currency), false);
    }

    public function payOrder(string $accountId, string $orderId, \DateTimeImmutable $now): ?CreditPayment
    {
        $order = $this->orders->orders[$orderId] ?? null;
        if ($order === null || $order->accountId !== $accountId) {
            return null;
        }
        foreach ($this->paid as $p) {
            if ($p['order'] === $orderId) {
                return null;
            }
        }
        $key = $accountId . '|' . $order->currency->value;
        $this->balances[$key] = ($this->balances[$key] ?? 0) - $this->spendBeforePay;
        $total = 0;
        foreach ($order->lines as $line) {
            $total += $line->totalMinor();
        }
        if ($total <= 0 || $total > $this->available($accountId, $order->currency)) {
            return null;
        }
        $this->balances[$key] -= $total;
        $this->paid[] = ['account' => $accountId, 'order' => $orderId, 'amount' => $total];

        return new CreditPayment($orderId, 'f' . substr($orderId, 1), $this->orders->numbers[$orderId]['invoice_number'], new Money($total, $order->currency));
    }
}
