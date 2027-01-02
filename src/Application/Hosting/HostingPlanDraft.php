<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Catalogue\PlanLabel;
use PaxofiCloud\Domain\Catalogue\ProductKind;
use PaxofiCloud\Domain\Hosting\ServerReading;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;

/**
 * The validated plan form (HO-1). Every cycle offered comes with first-term
 * and renewal prices in both currencies and a cost, so a plan can never be
 * saved half priced.
 */
final readonly class HostingPlanDraft
{
    /** @param non-empty-list<array{cycle: BillingCycle, prices: list<array{first: Money, renewal: Money}>, cost: Money}> $cycles */
    private function __construct(public string $name, public string $description, public string $package, public array $cycles, public PlanLabel $label)
    {
    }

    /** @param array<array-key, mixed> $input name, description, package, cycles, and label (none when left out) */
    public static function fromInput(array $input): ?self
    {
        $name = $input['name'] ?? null;
        $description = $input['description'] ?? null;
        $package = $input['package'] ?? null;
        $rows = $input['cycles'] ?? null;
        $label = $input['label'] ?? PlanLabel::None->value;
        $label = is_string($label) ? PlanLabel::tryFrom($label) : null;
        if (!is_string($name) || preg_match("/^[\\p{L}\\p{N}][\\p{L}\\p{N} .,&()+'\\/-]{0,59}$/uD", $name) !== 1
            || !is_string($description) || preg_match('/^[^\p{C}<>]{0,500}$/uD', $description) !== 1
            || !is_string($package) || !ServerReading::isPackage($package)
            || $label === null
            || !is_array($rows) || !array_is_list($rows) || $rows === []) {
            return null;
        }
        $cycles = [];
        foreach ($rows as $row) {
            $parsed = is_array($row) ? self::cycle($row) : null;
            if ($parsed === null || isset($cycles[$parsed['cycle']->value])) {
                return null;
            }
            $cycles[$parsed['cycle']->value] = $parsed;
        }

        return new self($name, $description, $package, array_values($cycles), $label);
    }

    /** The plan's web address, made from its name; null when the name has no letters or digits to use. */
    public function slug(): ?string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($this->name)), '-');

        return $slug === '' ? null : $slug;
    }

    /**
     * @param array<array-key, mixed> $row
     * @return array{cycle: BillingCycle, prices: list<array{first: Money, renewal: Money}>, cost: Money}|null
     */
    private static function cycle(array $row): ?array
    {
        $cycle = is_string($row['cycle'] ?? null) ? BillingCycle::tryFrom($row['cycle']) : null;
        $costCurrency = is_string($row['cost_currency'] ?? null) ? Currency::tryFrom($row['cost_currency']) : null;
        if ($cycle === null || !in_array($cycle, ProductKind::Hosting->allowedCycles(), true) || $costCurrency === null) {
            return null;
        }
        $prices = [];
        foreach (Currency::cases() as $currency) {
            $first = self::amount($row[strtolower($currency->value) . '_first_minor'] ?? null, $currency);
            $renewal = self::amount($row[strtolower($currency->value) . '_renewal_minor'] ?? null, $currency);
            if ($first === null || $renewal === null) {
                return null;
            }
            $prices[] = ['first' => $first, 'renewal' => $renewal];
        }
        $cost = self::amount($row['cost_minor'] ?? null, $costCurrency);

        return $cost === null ? null : ['cycle' => $cycle, 'prices' => $prices, 'cost' => $cost];
    }

    /** Above zero: a free plan or an unknown cost is never typed as 0 by mistake. */
    private static function amount(mixed $minor, Currency $currency): ?Money
    {
        return is_int($minor) && $minor > 0 && $minor <= 100_000_000_000 ? new Money($minor, $currency) : null;
    }
}
