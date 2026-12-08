<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\PaymentFeeSettingsStore;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentFeeRule;

/** Payment fee settings in memory; no entry means off, as in MySQL. */
final class InMemoryPaymentFeeSettingsStore implements PaymentFeeSettingsStore
{
    /** @var array<string, array{gateway: Gateway, currency: Currency, rule: PaymentFeeRule, updated_by: string, updated_at: \DateTimeImmutable}> */
    public array $rows = [];

    public function rule(Gateway $gateway, Currency $currency): PaymentFeeRule
    {
        return ($this->rows[$gateway->value . '|' . $currency->value] ?? null)['rule'] ?? PaymentFeeRule::off();
    }

    public function all(): array
    {
        return array_values($this->rows);
    }

    public function save(Gateway $gateway, Currency $currency, PaymentFeeRule $rule, string $staffId, \DateTimeImmutable $now): void
    {
        $this->rows[$gateway->value . '|' . $currency->value] = ['gateway' => $gateway, 'currency' => $currency, 'rule' => $rule, 'updated_by' => $staffId, 'updated_at' => $now];
    }
}
