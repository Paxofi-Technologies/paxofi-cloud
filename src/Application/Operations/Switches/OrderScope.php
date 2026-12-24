<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Operations\Switches;

use PaxofiCloud\Application\Extensions\RegistrarChoice;

/**
 * Which "New domain orders" setting covers a registrar and an extension
 * (THREAT-MODEL-OPERATING-SWITCHES.md OS-15). go54 has two: Nigerian
 * extensions, which it alone may sell (GO-13), and every other extension.
 */
final class OrderScope
{
    public const string GO54_NIGERIAN = 'go54-ng';

    public static function of(string $registrar, string $tld): string
    {
        return $registrar === 'go54' && RegistrarChoice::onlyRegistrar($tld) === 'go54' ? self::GO54_NIGERIAN : $registrar;
    }

    /** @return list<string> */
    public static function all(): array
    {
        return ['domainnameapi', self::GO54_NIGERIAN, ...array_values(array_diff(RegistrarChoice::REGISTERS, ['domainnameapi']))];
    }

    /**
     * The settings a scope may have, loosest first. No other registrar may
     * sell Nigerian extensions, so go54 is never only a backup for them.
     *
     * @return list<OrderLevel>
     */
    public static function levels(string $scope): array
    {
        return $scope === self::GO54_NIGERIAN
            ? [OrderLevel::On, OrderLevel::Off, OrderLevel::Paused]
            : [OrderLevel::On, OrderLevel::Backup, OrderLevel::Off, OrderLevel::Paused];
    }
}
