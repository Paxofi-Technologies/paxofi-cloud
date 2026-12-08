<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\PaymentFeeSettingsStore;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentFeeRule;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Payment processing fee settings in MySQL (migration 0031, PY-20). */
final readonly class MysqlPaymentFeeSettingsStore implements PaymentFeeSettingsStore
{
    private const string COLUMNS = 'gateway, currency, enabled, percent_bp, flat_minor, flat_waived_below_minor, cap_minor, updated_by, updated_at';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function rule(Gateway $gateway, Currency $currency): PaymentFeeRule
    {
        $row = $this->repository->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM payment_fee_settings WHERE gateway = :gateway AND currency = :currency',
            ['gateway' => $gateway->value, 'currency' => $currency->value],
        )[0] ?? null;

        return $row === null ? PaymentFeeRule::off() : self::ruleOf($row);
    }

    public function all(): array
    {
        $all = [];
        foreach ($this->repository->fetchAll('SELECT ' . self::COLUMNS . ' FROM payment_fee_settings ORDER BY gateway, currency') as $row) {
            $gateway = Gateway::tryFrom(Row::string($row, 'gateway'));
            $currency = Currency::tryFrom(Row::string($row, 'currency'));
            if ($gateway === null || $currency === null) {
                continue;
            }
            $all[] = [
                'gateway' => $gateway,
                'currency' => $currency,
                'rule' => self::ruleOf($row),
                'updated_by' => Row::string($row, 'updated_by'),
                'updated_at' => new \DateTimeImmutable(Row::string($row, 'updated_at') . ' UTC'),
            ];
        }

        return $all;
    }

    public function save(Gateway $gateway, Currency $currency, PaymentFeeRule $rule, string $staffId, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            'INSERT INTO payment_fee_settings (' . self::COLUMNS . ')
             VALUES (:gateway, :currency, :enabled, :percent, :flat, :waived, :cap, :staff, :at)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), percent_bp = VALUES(percent_bp), flat_minor = VALUES(flat_minor),
                 flat_waived_below_minor = VALUES(flat_waived_below_minor), cap_minor = VALUES(cap_minor),
                 updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
            [
                'gateway' => $gateway->value,
                'currency' => $currency->value,
                'enabled' => $rule->enabled ? 1 : 0,
                'percent' => $rule->percentBp,
                'flat' => $rule->flatMinor,
                'waived' => $rule->flatWaivedBelowMinor,
                'cap' => $rule->capMinor,
                'staff' => $staffId,
                'at' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            ],
        );
    }

    /** @param array<string, mixed> $row */
    private static function ruleOf(array $row): PaymentFeeRule
    {
        $waived = $row['flat_waived_below_minor'] ?? null;
        $cap = $row['cap_minor'] ?? null;

        return new PaymentFeeRule(
            Row::int($row, 'enabled') === 1,
            Row::int($row, 'percent_bp'),
            Row::int($row, 'flat_minor'),
            $waived === null ? null : Row::int($row, 'flat_waived_below_minor'),
            $cap === null ? null : Row::int($row, 'cap_minor'),
        );
    }
}
