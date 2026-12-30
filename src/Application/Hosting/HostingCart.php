<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Cart\DomainCart;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Domain\Money\Currency;

/**
 * The hosting plans in a customer's cart (THREAT-MODEL-HOSTING.md HO-7), next
 * to the domains in DomainCart. A line is a plan, a period and a domain; no
 * price is stored, and price and domain are checked again on every read.
 *
 * @phpstan-type CartRow array{id: string, plan: string, cycle: string, domain: string, source: DomainSource}
 */
final readonly class HostingCart
{
    public const int MAX_LINES = 5;

    public function __construct(private RedisClient $redis, private HostingOffers $offers, private HostingDomains $domains, private RateLimiter $limiter)
    {
    }

    public static function key(string $accountId): string
    {
        return 'pc:cart:hosting:' . hash('sha256', $accountId);
    }

    /**
     * @param list<string> $cartDomains
     * @return list<array{id: string, plan: string, plan_name: ?string, cycle: string, domain: string, source: string, problem: ?string, price: ?array{usd: int, ngn: int}}>
     */
    public function view(string $accountId, array $cartDomains): array
    {
        $rows = $this->rows($accountId);
        $offers = $rows === [] ? [] : $this->offers->forSaleTo($accountId);
        $lines = [];
        foreach ($rows as $row) {
            $offer = HostingOffers::find($row['plan'], $row['cycle'], $offers);
            $lines[] = [
                'id' => $row['id'],
                'plan' => $row['plan'],
                'plan_name' => $offer?->name,
                'cycle' => $row['cycle'],
                'domain' => $row['domain'],
                'source' => $row['source']->value,
                'problem' => $offer === null ? HostingOrderRefused::PLAN_NOT_FOR_SALE : $this->domains->problem($accountId, $row['domain'], $row['source'], $cartDomains),
                'price' => $offer === null ? null : ['usd' => $offer->price(Currency::USD)->firstTerm->minorUnits, 'ngn' => $offer->price(Currency::NGN)->firstTerm->minorUnits],
            ];
        }

        return $lines;
    }

    /**
     * Adds a plan, or replaces the one already chosen for the domain.
     *
     * @param list<string> $cartDomains
     * @throws HostingOrderRefused
     */
    public function add(string $accountId, string $plan, string $cycle, mixed $domain, DomainSource $source, array $cartDomains): void
    {
        $retry = $this->limiter->hit('cart:add:' . hash('sha256', $accountId), DomainCart::ADDS_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new HostingOrderRefused(HostingOrderRefused::TOO_MANY, $retry);
        }
        if (!$this->offers->openTo($accountId)) {
            throw new HostingOrderRefused(HostingOrderRefused::UNAVAILABLE);
        }
        if (HostingOffers::find($plan, $cycle, $this->offers->all()) === null) {
            throw new HostingOrderRefused(HostingOrderRefused::PLAN_NOT_FOR_SALE);
        }
        $name = HostingDomains::name($domain);
        $problem = $this->domains->problem($accountId, $name, $source, $cartDomains);
        if ($problem !== null) {
            throw new HostingOrderRefused($problem);
        }
        $rows = array_values(array_filter($this->rows($accountId), static fn (array $r): bool => $r['domain'] !== $name));
        if (count($rows) >= self::MAX_LINES || count($rows) + count($cartDomains) >= DomainCart::MAX_LINES) {
            throw new HostingOrderRefused(HostingOrderRefused::CART_FULL);
        }
        $rows[] = ['id' => bin2hex(random_bytes(8)), 'plan' => $plan, 'cycle' => $cycle, 'domain' => $name, 'source' => $source];
        $this->save($accountId, $rows);
    }

    /** False when the line is not a hosting line of this account. */
    public function remove(string $accountId, mixed $lineId): bool
    {
        $rows = $this->rows($accountId);
        $kept = array_values(array_filter($rows, static fn (array $r): bool => !is_string($lineId) || !hash_equals($r['id'], $lineId)));
        if (count($kept) === count($rows)) {
            return false;
        }
        $this->save($accountId, $kept);

        return true;
    }

    /** @param list<string> $domains removes ordered plans after checkout */
    public function removeDomains(string $accountId, array $domains): void
    {
        $this->save($accountId, array_values(array_filter($this->rows($accountId), static fn (array $r): bool => !in_array($r['domain'], $domains, true))));
    }

    /**
     * Stored lines, each checked again on read; anything malformed is dropped.
     *
     * @return list<CartRow>
     * @phpstan-impure
     */
    public function rows(string $accountId): array
    {
        $raw = $this->redis->get(self::key($accountId));
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $rows = [];
        foreach (is_array($data) ? $data : [] as $row) {
            $source = is_array($row) && is_string($row['source'] ?? null) ? DomainSource::tryFrom($row['source']) : null;
            if (!is_array($row) || $source === null || !is_string($row['id'] ?? null) || preg_match('/^[0-9a-f]{16}$/D', $row['id']) !== 1
                || !is_string($row['plan'] ?? null) || !is_string($row['cycle'] ?? null) || !is_string($row['domain'] ?? null)) {
                continue;
            }
            try {
                $domain = HostingDomains::name($row['domain']);
            } catch (HostingOrderRefused) {
                continue;
            }
            $rows[] = ['id' => $row['id'], 'plan' => $row['plan'], 'cycle' => $row['cycle'], 'domain' => $domain, 'source' => $source];
        }

        return array_slice($rows, 0, self::MAX_LINES);
    }

    /** @param list<CartRow> $rows */
    private function save(string $accountId, array $rows): void
    {
        if ($rows === []) {
            $this->redis->delete(self::key($accountId));

            return;
        }
        $this->redis->setEx(self::key($accountId), DomainCart::TTL_SECONDS, json_encode($rows, JSON_THROW_ON_ERROR));
    }
}
