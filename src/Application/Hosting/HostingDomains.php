<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingDomainStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Domain\Hosting\DomainSource;

/**
 * Which domain a hosting plan may be ordered for (THREAT-MODEL-HOSTING.md
 * HO-7 to HO-9, H-05): one in the same cart, one the account has with us, or
 * one held elsewhere whose DNS shows our value.
 */
final readonly class HostingDomains
{
    public const int CHECKS_PER_HOUR = 30;
    public const int MAX_PROOFS = 50;
    private const string NAME = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D';

    /** @param list<string> $reserved our own names; they and everything under them are refused */
    public function __construct(
        private HostingDomainStore $domains,
        private ExtensionQuotes $extensions,
        private RateLimiter $limiter,
        private Clock $clock,
        private array $reserved,
    ) {
    }

    /** @throws HostingOrderRefused */
    public static function name(mixed $domain): string
    {
        $name = is_string($domain) ? rtrim(strtolower(trim($domain)), '.') : '';
        if (preg_match(self::NAME, $name) !== 1 || preg_match('/\.\d+$/D', $name) === 1) {
            throw new HostingOrderRefused(HostingOrderRefused::INVALID_DOMAIN);
        }

        return $name;
    }

    /**
     * Why hosting cannot be ordered for the name now, or null.
     *
     * @param list<string> $cart the names being registered in the same cart
     * @phpstan-impure
     */
    public function problem(string $accountId, string $domain, DomainSource $source, array $cart): ?string
    {
        if ($this->refusedName($domain)) {
            return HostingOrderRefused::DOMAIN_NOT_ALLOWED;
        }
        $problem = match ($source) {
            DomainSource::Cart => in_array($domain, $cart, true) ? null : HostingOrderRefused::NOT_IN_CART,
            DomainSource::Account => in_array($domain, $this->domains->owned($accountId, $this->clock->now()), true) ? null : HostingOrderRefused::NOT_YOURS,
            DomainSource::Outside => $this->domains->proof($accountId, $domain)?->holds($this->clock->now()) === true ? null : HostingOrderRefused::UNPROVEN,
        };

        // Said only to someone who has shown the name is theirs (H-05).
        return $problem ?? ($this->domains->hosted($domain, $accountId) ? HostingOrderRefused::ALREADY_HOSTED : null);
    }

    /** @return list<string> */
    public function owned(string $accountId): array
    {
        return $this->domains->owned($accountId, $this->clock->now());
    }

    /**
     * The TXT record to add for a domain held elsewhere, and a new reading when `$check` is asked for.
     *
     * @return array{domain: string, record: array{type: string, name: string, value: string}, state: string, checked_at: ?string}
     * @throws HostingOrderRefused
     */
    public function prove(string $accountId, mixed $domain, bool $check): array
    {
        $name = self::name($domain);
        if ($this->refusedName($name)) {
            throw new HostingOrderRefused(HostingOrderRefused::DOMAIN_NOT_ALLOWED);
        }
        $retry = $this->limiter->hit('hosting:proof:' . hash('sha256', $accountId), self::CHECKS_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new HostingOrderRefused(HostingOrderRefused::TOO_MANY, $retry);
        }
        $now = $this->clock->now();
        $proof = $this->domains->proof($accountId, $name);
        if ($proof === null) {
            if ($this->domains->countProofs($accountId) >= self::MAX_PROOFS) {
                throw new HostingOrderRefused(HostingOrderRefused::TOO_MANY, 3600);
            }
            $this->domains->addProof(new HostingDomainProof(bin2hex(random_bytes(16)), $accountId, $name, bin2hex(random_bytes(16))), $now);
            // Read back: a second tab may have been first, and its value is the one that counts.
            $proof = $this->domains->proof($accountId, $name) ?? throw new \LogicException('The proof was not stored.');
        }
        if ($check && $proof->checkRequestedAt === null) {
            $this->domains->requestCheck($proof->id, $now);
            $proof = $this->domains->proof($accountId, $name) ?? $proof;
        }

        return $proof->toArray($now);
    }

    /**
     * @return array{domain: string, record: array{type: string, name: string, value: string}, state: string, checked_at: ?string}|null
     * @throws HostingOrderRefused
     */
    public function proof(string $accountId, mixed $domain): ?array
    {
        return $this->domains->proof($accountId, self::name($domain))?->toArray($this->clock->now());
    }

    /** A public extension such as com.ng, or a name of ours. */
    private function refusedName(string $domain): bool
    {
        foreach ($this->reserved as $ours) {
            if ($domain === $ours || str_ends_with($domain, '.' . $ours)) {
                return true;
            }
        }

        return $this->extensions->quote($domain) !== null;
    }
}
