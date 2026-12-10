<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\SkippedTld;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Domain\Registrar\TldName;

/**
 * Turns one item of go54's `GET /tlds/pricing` list into a TldCost, or a skip
 * with a fixed reason (THREAT-MODEL-DOMAIN-PRICING.md GO-11, GO-8). The input
 * comes from ExactJson, so numbers are decimal text.
 *
 * The shape was recorded on staging by the API check (GO-10): tld,
 * registrationPrice, renewalPrice, transferPrice, graceFee, graceDays,
 * redemptionDays, redemptionFee, currencyCode and years. Only NGN items are
 * used; the prices are one-year prices, so `years` must include 1.
 * The redemption fee is our restore cost; the grace fields are not kept.
 */
final class Go54TldParser
{
    public const string CURRENCY = 'NGN';

    public static function parse(mixed $raw): TldCost|SkippedTld
    {
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            return new SkippedTld(null, 'not_object');
        }
        $name = is_string($raw['tld'] ?? null) ? $raw['tld'] : null;
        $skip = static fn (string $reason, ?string $detail = null): SkippedTld => new SkippedTld($name, $reason, $detail);
        try {
            $tld = TldName::fromFeed($name ?? '');
        } catch (\InvalidArgumentException) {
            return $skip('bad_name');
        }

        $code = $raw['currencyCode'] ?? null;
        if (!is_string($code) || preg_match('/^[A-Za-z]{3}$/', trim($code)) !== 1) {
            return $skip('bad_currency');
        }
        if (strtoupper(trim($code)) !== self::CURRENCY) {
            return $skip('other_currency');
        }

        $years = self::years($raw['years'] ?? null);
        if ($years === null) {
            return $skip('bad_period');
        }
        if (!in_array(1, $years, true)) {
            return $skip('no_register_price', 'periods:' . min($years));
        }

        $required = [];
        foreach (['register' => 'registrationPrice', 'renew' => 'renewalPrice'] as $type => $field) {
            $amount = self::amount($raw[$field] ?? null);
            if ($amount === 'missing') {
                return $skip('no_' . $type . '_price');
            }
            if (is_string($amount)) {
                return $skip('bad_price', ($type === 'register' ? 'reg' : 'renew') . ':' . $amount);
            }
            $required[$type] = $amount;
        }

        // DR-15: an unusable optional price drops that price, not the extension.
        $transfer = self::amount($raw['transferPrice'] ?? null);
        $restore = self::amount($raw['redemptionFee'] ?? null);

        return new TldCost(
            $tld,
            $required['register'],
            $required['renew'],
            $transfer instanceof CostAmount ? $transfer : null,
            $restore instanceof CostAmount ? $restore : null,
            1,
            max($years),
            $required['register']->minor < $required['renew']->minor ? 'promo' : 'active',
        );
    }

    /** A naira cost, or the kind of problem: missing, type, zero, negative or format. */
    private static function amount(mixed $value): CostAmount|string
    {
        if ($value === null || $value === '') {
            return 'missing';
        }
        if (!is_string($value)) {
            return 'type';
        }
        // Thousands separators ("1,234.00") are accepted and removed; nothing else is rewritten.
        if (preg_match('/^[0-9]{1,3}(,[0-9]{3})+(\.[0-9]+)?$/', $value) === 1) {
            $value = str_replace(',', '', $value);
        }
        if (str_starts_with($value, '-')) {
            return 'negative';
        }
        if (preg_match('/^0+(\.0+)?$/', $value) === 1) {
            return 'zero';
        }
        try {
            return CostAmount::fromDecimalText(CostCurrency::NGN, $value);
        } catch (\InvalidArgumentException) {
            return 'format';
        }
    }

    /** @return non-empty-list<int>|null whole years from 1 to 10 */
    private static function years(mixed $value): ?array
    {
        if (!is_array($value) || $value === [] || !array_is_list($value) || count($value) > 10) {
            return null;
        }
        $years = [];
        foreach ($value as $year) {
            if (!is_string($year) || preg_match('/^([1-9]|10)$/', $year) !== 1) {
                return null;
            }
            $years[] = (int) $year;
        }

        return $years;
    }
}
