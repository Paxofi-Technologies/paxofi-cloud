<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;

/**
 * The hosting lines of a checkout (THREAT-MODEL-HOSTING.md HO-7): priced for
 * the review, then priced and checked again when the order is placed.
 *
 * @phpstan-type HostingReviewLine array{plan: string, plan_name: string, cycle: string, domain: string, source: string, price: int, renew: int, tax: int, problem: ?string}
 */
final readonly class HostingCheckout
{
    public function __construct(private HostingCart $cart, private HostingOffers $offers, private HostingDomains $domains)
    {
    }

    /**
     * @param list<string> $cartDomains
     * @return list<HostingReviewLine>
     */
    public function review(string $accountId, Currency $currency, TaxRate $tax, array $cartDomains): array
    {
        $rows = $this->cart->rows($accountId);
        $offers = $rows === [] ? [] : $this->offers->forSaleTo($accountId);
        $lines = [];
        foreach ($rows as $row) {
            $offer = HostingOffers::find($row['plan'], $row['cycle'], $offers);
            $lines[] = self::line($row, $offer, $currency, $tax, $offer === null
                ? HostingOrderRefused::PLAN_NOT_FOR_SALE
                : $this->domains->problem($accountId, $row['domain'], $row['source'], $cartDomains));
        }

        return $lines;
    }

    /**
     * The order lines, or null when a price, the plan or the domain is no longer as the customer saw it.
     *
     * @param list<HostingReviewLine> $seen
     * @param list<string> $orderDomains the names registered by the same order
     * @return list<NewOrderLine>|null
     */
    public function orderLines(string $accountId, array $seen, Currency $currency, TaxRate $tax, array $orderDomains): ?array
    {
        $offers = $seen === [] ? [] : $this->offers->forSaleTo($accountId);
        $lines = [];
        foreach ($seen as $row) {
            $offer = HostingOffers::find($row['plan'], $row['cycle'], $offers);
            $source = DomainSource::tryFrom($row['source']);
            if ($offer === null || $source === null || $this->domains->problem($accountId, $row['domain'], $source, $orderDomains) !== null) {
                return null;
            }
            $fresh = self::line(['source' => $source] + $row, $offer, $currency, $tax, null);
            if ($fresh['price'] !== $row['price'] || $fresh['renew'] !== $row['renew'] || $fresh['tax'] !== $row['tax']) {
                return null;
            }
            $lines[] = new NewOrderLine(
                $row['domain'],
                $fresh['price'],
                $fresh['tax'],
                $fresh['renew'],
                null,
                $offer->cost->minorUnits,
                $offer->cost->currency->value,
                null,
                hosting: new HostingLineChoice($offer->planId, $offer->name, $offer->package, $offer->cycle, $source),
            );
        }

        return $lines;
    }

    /** @param list<string> $domains */
    public function ordered(string $accountId, array $domains): void
    {
        if ($domains !== []) {
            $this->cart->removeDomains($accountId, $domains);
        }
    }

    /**
     * @param array{plan: string, cycle: string, domain: string, source: DomainSource, ...} $row
     * @return HostingReviewLine
     */
    private static function line(array $row, ?HostingOffer $offer, Currency $currency, TaxRate $tax, ?string $problem): array
    {
        $price = $offer?->price($currency);
        $first = $price->firstTerm->minorUnits ?? 0;

        return [
            'plan' => $row['plan'],
            'plan_name' => $offer->name ?? '',
            'cycle' => $row['cycle'],
            'domain' => $row['domain'],
            'source' => $row['source']->value,
            'price' => $first,
            'renew' => $price->renewal->minorUnits ?? 0,
            // Hosting is taxable like domains (BR-06, CD-22; accountant to confirm, CR-7).
            'tax' => $tax->on(new Money($first, $currency))->minorUnits,
            'problem' => $problem,
        ];
    }

    /**
     * A stored review's hosting lines, field by field; null when malformed.
     *
     * @return list<HostingReviewLine>|null
     */
    public static function parse(mixed $rows): ?array
    {
        if (!is_array($rows)) {
            return null;
        }
        $lines = [];
        foreach ($rows as $r) {
            $problem = is_array($r) ? ($r['problem'] ?? null) : null;
            if (!is_array($r) || !is_string($r['plan'] ?? null) || !is_string($r['plan_name'] ?? null) || !is_string($r['cycle'] ?? null) || !is_string($r['domain'] ?? null)
                || !is_string($r['source'] ?? null) || !is_int($r['price'] ?? null) || !is_int($r['renew'] ?? null) || !is_int($r['tax'] ?? null)
                || ($problem !== null && !is_string($problem))) {
                return null;
            }
            $lines[] = ['plan' => $r['plan'], 'plan_name' => $r['plan_name'], 'cycle' => $r['cycle'], 'domain' => $r['domain'], 'source' => $r['source'], 'price' => $r['price'], 'renew' => $r['renew'], 'tax' => $r['tax'], 'problem' => $problem];
        }

        return $lines;
    }
}
