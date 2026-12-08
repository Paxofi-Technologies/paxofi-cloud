<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentFeeRule;

/** The payment processing fee settings (THREAT-MODEL-PAYMENTS.md PY-20). No row means off. */
interface PaymentFeeSettingsStore
{
    public function rule(Gateway $gateway, Currency $currency): PaymentFeeRule;

    /** @return list<array{gateway: Gateway, currency: Currency, rule: PaymentFeeRule, updated_by: string, updated_at: \DateTimeImmutable}> */
    public function all(): array;

    public function save(Gateway $gateway, Currency $currency, PaymentFeeRule $rule, string $staffId, \DateTimeImmutable $now): void;
}
