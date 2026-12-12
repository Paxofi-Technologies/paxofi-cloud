<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DomainSearchSettingsStore;

/**
 * The daily lookup self-test (THREAT-MODEL-DOMAIN-SEARCH.md DS-27, DS-31,
 * DS-T28). Each call checks up to 6 extensions on sale, starting no new
 * one after 4 seconds because customer searches share the worker loop, with
 * the public name `nic.<extension>` through DNS, the registrar (one bulk call), RDAP
 * and WHOIS; the provider worker calls it about once a minute. A new pass
 * starts 24 hours after the last one started. Per source the verdict is:
 * `works` (said taken), `wrong` (said available while another source said
 * taken), `no_test_name` (every source said available: the test name is not
 * registered), `reserved_name` (DS-34: only the registrar said taken, DNS has
 * no nameservers and RDAP/WHOIS said available: registries often hold back
 * `nic.<extension>` without registering it, so that is not a wrong answer),
 * `no_answer` or `none` (no server, or not set up). An
 * extension that hit a per-server limit is tried once more at the end.
 */
final readonly class LookupSelfTest
{
    public const int BATCH = 6;
    /** Customer searches share the worker loop: stop starting new extensions after this. */
    public const int RUN_BUDGET_MS = 4_000;
    public const int PERIOD_SECONDS = 86_400;
    public const int RESULT_TTL = 3 * 86_400;
    public const string STATE = 'pc:lookupself:state';
    public const array VERDICTS = ['works', 'wrong', 'reserved_name', 'no_test_name', 'no_answer', 'none'];
    private const array RATE_LIMITED = ['rdap.rate_limited', 'whois.rate_limited'];

    /**
     * @param \Closure(): list<string> $extensions the extensions on sale, read when a pass starts
     * @param \Closure(): ?AvailabilityChecker $checker null while the registrar is not connected
     */
    public function __construct(
        private RedisClient $redis,
        private \Closure $extensions,
        private \Closure $checker,
        private LookupProbe $probe,
        private DomainSearchSettingsStore $settings,
        private Clock $clock,
    ) {
    }

    public static function testName(string $tld): string
    {
        return 'nic.' . $tld;
    }

    /** @return int extensions checked in this call */
    public function runIfDue(): int
    {
        $now = $this->clock->now();
        $state = self::state($this->redis);
        if ($state === null || ($state['pending'] === [] && $now->getTimestamp() - $state['started'] >= self::PERIOD_SECONDS)) {
            $tlds = array_values(array_filter(($this->extensions)(), static fn (string $t): bool => DomainLookupTest::isName(self::testName($t))));
            $state = ['started' => $now->getTimestamp(), 'total' => count($tlds), 'pending' => $tlds, 'retried' => []];
        }
        if ($state['pending'] === []) {
            return 0;
        }
        $deadline = hrtime(true) + self::RUN_BUDGET_MS * 1_000_000;
        $batch = array_splice($state['pending'], 0, self::BATCH);
        $lookups = $this->settings->lookups();
        $checker = ($this->checker)();
        $names = array_map(self::testName(...), $batch);
        $registrar = $this->probe->registrar($checker, $names);
        $checked = 0;
        foreach ($batch as $i => $tld) {
            if ($i > 0 && hrtime(true) >= $deadline) {
                // Out of time: the rest go back to the front of the list for the next minute.
                array_unshift($state['pending'], ...array_slice($batch, $i));
                break;
            }
            $checked++;
            $name = self::testName($tld);
            $settings = $lookups[$tld] ?? new LookupSettings($tld);
            $outcomes = [
                'dns' => $this->probe->dns($name),
                'registrar' => $registrar[$name],
                'rdap' => $this->probe->rdap($name),
                'whois' => $this->probe->whois($name, $settings),
            ];
            $limited = array_filter($outcomes, static fn (LookupOutcome $o): bool => in_array($o->reason, self::RATE_LIMITED, true));
            if ($limited !== [] && !in_array($tld, $state['retried'], true)) {
                $state['retried'][] = $tld;
                $state['pending'][] = $tld;
                continue;
            }
            $this->redis->setEx(self::resultKey($tld), self::RESULT_TTL, json_encode([
                'at' => $now->format(\DATE_ATOM),
                'sources' => self::verdicts($outcomes),
            ], JSON_THROW_ON_ERROR));
        }
        $this->redis->setEx(self::STATE, 2 * self::PERIOD_SECONDS, json_encode($state, JSON_THROW_ON_ERROR));

        return $checked;
    }

    /**
     * @param array<string, LookupOutcome> $outcomes by source
     * @return array<string, array{verdict: string, reason: ?string, server: ?string}>
     */
    public static function verdicts(array $outcomes): array
    {
        $anyTaken = false;
        $registryTaken = false;
        foreach ($outcomes as $source => $o) {
            $taken = $o->status === 'taken' || $o->status === 'unavailable';
            $anyTaken = $anyTaken || $taken;
            $registryTaken = $registryTaken || ($taken && $source !== 'registrar');
        }
        // DS-34: only the registrar refuses the name and nothing shows it in use:
        // the registry holds the name back without registering it.
        $reserved = !$registryTaken
            && ($outcomes['dns'] ?? null)?->reason === 'dns.no_ns'
            && in_array(($outcomes['registrar'] ?? null)?->status, ['taken', 'unavailable'], true);
        $verdicts = [];
        foreach ($outcomes as $source => $o) {
            $verdict = match ($o->status) {
                'taken', 'unavailable' => 'works',
                'available' => match (true) {
                    $reserved && ($source === 'rdap' || $source === 'whois') => 'reserved_name',
                    $anyTaken => 'wrong',
                    default => 'no_test_name',
                },
                'not_used' => 'none',
                default => 'no_answer',
            };
            $verdicts[$source] = ['verdict' => $verdict, 'reason' => $o->reason, 'server' => $o->server];
        }

        return $verdicts;
    }

    /**
     * The latest result for one extension, for the coverage report.
     *
     * @return array{at: string, sources: array<string, array{verdict: string, reason: ?string, server: ?string}>}|null
     * @phpstan-impure reads Redis
     */
    public static function result(RedisClient $redis, string $tld): ?array
    {
        if (!DomainLookupTest::isName(self::testName($tld))) {
            return null;
        }
        $raw = $redis->get(self::resultKey($tld));
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !is_string($data['at'] ?? null) || !is_array($data['sources'] ?? null)) {
            return null;
        }
        $sources = [];
        foreach (LookupOutcome::SOURCES as $source) {
            $row = $data['sources'][$source] ?? null;
            if (!is_array($row) || !in_array($row['verdict'] ?? null, self::VERDICTS, true)) {
                continue;
            }
            $reason = $row['reason'] ?? null;
            $server = $row['server'] ?? null;
            $sources[$source] = [
                'verdict' => (string) $row['verdict'],
                'reason' => is_string($reason) && preg_match('/^[a-z0-9_.]{1,48}$/', $reason) === 1 ? $reason : null,
                'server' => is_string($server) && WhoisReplyReader::isValidServer($server) ? $server : null,
            ];
        }

        return ['at' => $data['at'], 'sources' => $sources];
    }

    /**
     * Where the current pass is, for the coverage report.
     *
     * @return array{started: int, total: int, pending: list<string>, retried: list<string>}|null
     * @phpstan-impure reads Redis
     */
    public static function state(RedisClient $redis): ?array
    {
        $raw = $redis->get(self::STATE);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !is_int($data['started'] ?? null) || !is_int($data['total'] ?? null)) {
            return null;
        }
        $list = static fn (mixed $v): array => is_array($v) ? array_values(array_filter($v, 'is_string')) : [];

        return ['started' => $data['started'], 'total' => $data['total'], 'pending' => $list($data['pending'] ?? null), 'retried' => $list($data['retried'] ?? null)];
    }

    private static function resultKey(string $tld): string
    {
        return 'pc:lookupself:tld:' . $tld;
    }
}
