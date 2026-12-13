<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Contracts\DomainLookup;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\RdapDirectory;

/**
 * Private extensions (THREAT-MODEL-DOMAIN-SEARCH.md DS-33, DS-T30, DS-T31).
 * `br.com`, `us.com` or `co.no` are ordinary domains at the parent registry,
 * which therefore says "not found" for every name under them. For an
 * extension of two or more labels, the parent's RDAP server is asked once
 * about the extension itself: registered means private, and names under it
 * are never asked of the parent. Cached 7 days; an unanswered check counts
 * as private for 5 minutes (a false unknown is safe, a false available is
 * not). Only the extension is ever sent.
 */
final readonly class PrivateExtensions
{
    public const int KNOWN_TTL = 7 * 86_400;
    public const int UNKNOWN_TTL = 300;

    public function __construct(
        private RdapDirectory $directory,
        private DomainLookup $lookup,
        private RedisClient $redis,
        private RateLimiter $limiter,
    ) {
    }

    public static function key(string $tld): string
    {
        return 'pc:privext:' . $tld;
    }

    /**
     * What is already known, without asking anyone (for the coverage report).
     *
     * @phpstan-impure reads Redis
     */
    public static function known(RedisClient $redis, string $tld): ?bool
    {
        if (!str_contains($tld, '.')) {
            return false;
        }

        return match ($redis->get(self::key($tld))) {
            '1' => true,
            '0' => false,
            default => null,
        };
    }

    /** True when the parent registry cannot answer for names under this extension. */
    public function isPrivate(string $tld): bool
    {
        $tld = strtolower($tld);
        if (!str_contains($tld, '.')) {
            return false;
        }
        $cached = $this->redis->get(self::key($tld));
        if ($cached === '1' || $cached === '?') {
            return true;
        }
        if ($cached === '0') {
            return false;
        }
        $server = $this->directory->serverFor(WhoisServerDirectory::zone($tld));
        if ($server === null) {
            // No parent RDAP: nothing to ask; the registry's own WHOIS (e.g. TRABIS for .com.tr) keeps answering.
            return false;
        }
        if ($this->limiter->hit('domain_search:server:' . hash('sha256', $server), RdapAvailability::SERVER_PER_10_SECONDS, 10) > 0) {
            return true; // not decided now, and not cached: asked again on a later lookup
        }
        $status = $this->lookup->check($tld, $server);
        $this->redis->setEx(self::key($tld), $status === 'unknown' ? self::UNKNOWN_TTL : self::KNOWN_TTL, match ($status) {
            'taken' => '1',
            'available' => '0',
            default => '?',
        });

        return $status !== 'available';
    }
}
