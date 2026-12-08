<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Contracts\DomainSearchSettingsStore;

/**
 * The worker side of "Test a lookup" (THREAT-MODEL-DOMAIN-SEARCH.md DS-28):
 * takes a staff test from Redis, asks DNS, the registrar, RDAP and WHOIS
 * whatever the extension's mode, and writes each answer, server, reason and
 * time, plus the WHOIS reply as plain text, back under the same random ID
 * for at most 2 minutes. Nothing here is logged; the reply is never kept
 * anywhere else.
 */
final readonly class DomainLookupTestWorker
{
    /** One test per worker loop, so customer searches never wait behind several. */
    public const int MAX_PER_RUN = 1;

    /** @param \Closure(): ?AvailabilityChecker $checker null while the registrar is not connected */
    public function __construct(
        private RedisClient $redis,
        private \Closure $checker,
        private LookupProbe $probe,
        private DomainSearchSettingsStore $settings,
    ) {
    }

    /** @return int tests answered */
    public function runOnce(): int
    {
        $handled = 0;
        $checker = null;
        $loaded = false;
        while ($handled < self::MAX_PER_RUN) {
            $id = $this->redis->popRight(DomainLookupTest::QUEUE);
            if ($id === null) {
                break;
            }
            if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
                continue;
            }
            $job = json_decode((string) $this->redis->get(DomainLookupTest::jobKey($id)), true);
            $this->redis->delete(DomainLookupTest::jobKey($id));
            $domain = is_array($job) ? ($job['domain'] ?? null) : null;
            $staff = is_array($job) ? ($job['staff'] ?? null) : null;
            if (!is_string($domain) || !is_string($staff) || !DomainLookupTest::isName($domain)) {
                continue;
            }
            if (!$loaded) {
                $loaded = true;
                $checker = ($this->checker)();
            }
            $tld = explode('.', $domain, 2)[1];
            $lookup = $this->settings->lookups()[$tld] ?? new LookupSettings($tld);
            $outcomes = [
                $this->probe->dns($domain),
                $this->probe->registrar($checker, [$domain])[$domain],
                $this->probe->rdap($domain),
                $this->probe->whois($domain, $lookup, true),
            ];
            $this->redis->setEx(DomainLookupTest::resultKey($id), DomainLookupTest::TTL_SECONDS, json_encode([
                'staff' => $staff,
                'domain' => $domain,
                'mode' => $lookup->mode,
                'sources' => array_map(static fn (LookupOutcome $o): array => [
                    'source' => $o->source,
                    'status' => $o->status,
                    'server' => $o->server,
                    'reason' => $o->reason,
                    'ms' => $o->milliseconds,
                    'reply' => $o->reply,
                ], $outcomes),
            ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            $handled++;
        }

        return $handled;
    }
}
