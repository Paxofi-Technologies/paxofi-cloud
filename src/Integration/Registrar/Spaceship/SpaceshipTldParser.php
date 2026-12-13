<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\SkippedTld;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Domain\Registrar\TldName;

/**
 * Turns one item of Spaceship's `GET /tlds/pricing` list into a TldCost, or a
 * skip with a fixed reason (THREAT-MODEL-DOMAIN-PRICING.md SP-9). The input
 * comes from ExactJson, so numbers are decimal text.
 *
 * Only the one-year (`{value: 1, unit: "y"}`) price of register, renew and
 * transfer is used, and each cost is the higher of `finalPrice` and
 * `regularPrice`, because a limited promotion can end before we pay (SP-T6).
 * A used price in any currency but USD fails the whole run (SP-T7). Restore is
 * not in this list, so it stays empty. A first year cheaper than the renewal
 * is marked `promo`.
 */
final class SpaceshipTldParser
{
    private const int MAX_YEARS = 10;

    /** @throws RegistrarUnavailable malformed, when a used price is not in USD */
    public static function parse(mixed $raw): TldCost|SkippedTld
    {
        if (!self::isObject($raw)) {
            return new SkippedTld(null, 'not_object');
        }
        $name = is_string($raw['tld'] ?? null) ? $raw['tld'] : null;
        $skip = static fn (string $reason, ?string $detail = null): SkippedTld => new SkippedTld($name, $reason, $detail);
        try {
            $tld = TldName::fromFeed($name ?? '');
        } catch (\InvalidArgumentException) {
            return $skip('bad_name');
        }
        $prices = $raw['prices'] ?? null;
        if (!self::isObject($prices)) {
            return $skip('no_register_price');
        }

        $registerYears = self::years($prices['register'] ?? null);
        if ($registerYears === []) {
            return $skip('no_register_price');
        }
        $minYears = min($registerYears);
        if ($minYears > self::MAX_YEARS) {
            return $skip('bad_period');
        }

        $required = [];
        foreach (['register' => 'reg', 'renew' => 'renew'] as $operation => $short) {
            $entry = self::oneYear($prices[$operation] ?? null);
            if ($entry === null) {
                return $skip('no_' . $operation . '_price', $operation === 'register' ? 'periods:' . $minYears : null);
            }
            $amount = self::cost($entry);
            if (is_string($amount)) {
                return $skip('bad_price', $short . ':' . $amount);
            }
            $required[$operation] = $amount;
        }

        // DR-15: an unusable transfer price drops that price, not the extension.
        $transferEntry = self::oneYear($prices['transfer'] ?? null);
        $transfer = $transferEntry === null ? null : self::cost($transferEntry);

        return new TldCost(
            $tld,
            $required['register'],
            $required['renew'],
            $transfer instanceof CostAmount ? $transfer : null,
            null,
            $minYears,
            min(max($registerYears), self::MAX_YEARS),
            $required['register']->minor < $required['renew']->minor ? 'promo' : 'active',
        );
    }

    /**
     * The years of every period in years. A unit we do not know is ignored, as
     * Spaceship asks; an unreadable value is ignored too.
     *
     * @return list<int>
     */
    private static function years(mixed $list): array
    {
        $years = [];
        foreach (is_array($list) && array_is_list($list) ? $list : [] as $entry) {
            $year = self::yearOf($entry);
            if ($year !== null) {
                $years[] = $year;
            }
        }

        return $years;
    }

    /** @return array<array-key, mixed>|null the one-year entry, or null when there is none */
    private static function oneYear(mixed $list): ?array
    {
        foreach (is_array($list) && array_is_list($list) ? $list : [] as $entry) {
            if (self::yearOf($entry) === 1 && is_array($entry)) {
                return $entry;
            }
        }

        return null;
    }

    private static function yearOf(mixed $entry): ?int
    {
        if (!self::isObject($entry)) {
            return null;
        }
        $period = $entry['period'] ?? null;
        if (!self::isObject($period) || ($period['unit'] ?? null) !== 'y') {
            return null;
        }
        $value = $period['value'] ?? null;
        if (is_int($value)) {
            $value = (string) $value;
        }

        return is_string($value) && preg_match('/^[1-9][0-9]?$/', $value) === 1 ? (int) $value : null;
    }

    /**
     * The higher of the final and regular price, or the kind of problem:
     * missing, type, zero or format.
     *
     * @param array<array-key, mixed> $entry
     * @throws RegistrarUnavailable malformed, when either price is not in USD
     */
    private static function cost(array $entry): CostAmount|string
    {
        $pair = $entry['priceInDefaultCurrency'] ?? null;
        if (!self::isObject($pair)) {
            return 'missing';
        }
        $highest = null;
        foreach (['finalPrice', 'regularPrice'] as $key) {
            $price = $pair[$key] ?? null;
            if (!self::isObject($price)) {
                return 'missing';
            }
            $currency = $price['currency'] ?? null;
            if (!is_string($currency)) {
                return 'type';
            }
            if ($currency !== 'USD') {
                throw new RegistrarUnavailable('malformed');
            }
            $amount = $price['amount'] ?? null;
            if (!is_string($amount)) {
                return 'type';
            }
            if (preg_match('/^0+(\.0+)?$/', $amount) === 1) {
                return 'zero';
            }
            try {
                $cost = CostAmount::fromDecimalText(CostCurrency::USD, $amount);
            } catch (\InvalidArgumentException) {
                return 'format';
            }
            if ($highest === null || $cost->minor > $highest->minor) {
                $highest = $cost;
            }
        }

        return $highest;
    }

    /** @phpstan-assert-if-true array<array-key, mixed> $value */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }
}
