<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

use Paxofi\Core\Contracts\RedisClient;

/**
 * Lookup health and the last answer per extension (THREAT-MODEL-DOMAIN-SEARCH.md
 * DS-20, DS-29, DS-30). Per hour, for each source and server host: answered,
 * unknown and failed counts, and the last failure code and time; one JSON
 * value per hour, kept 25 hours. Per extension: the source that gave the
 * last conclusive answer, kept 30 days. Only sources, hosts, counts and
 * fixed codes are kept, never a name or a reply. The provider worker is the
 * only writer, so a read and a write per job is enough.
 */
final readonly class LookupHealth
{
    public const int HOURS = 24;
    public const int HOUR_TTL = 25 * 3600;
    public const int LAST_TTL = 30 * 86_400;
    private const string TLD = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?){0,2}$/';

    public function __construct(private RedisClient $redis)
    {
    }

    /** @param list<array{0: string, 1: LookupOutcome}> $entries extension and outcome; outcomes of unused sources are skipped */
    public function record(array $entries, \DateTimeImmutable $now): void
    {
        if ($entries === []) {
            return;
        }
        $utc = $now->setTimezone(new \DateTimeZone('UTC'));
        $key = self::hourKey($utc);
        $rows = self::decodeHour($this->redis->get($key));
        $last = [];
        foreach ($entries as [$tld, $outcome]) {
            $bucket = $outcome->bucket();
            if ($bucket === null) {
                continue;
            }
            $id = $outcome->source . '|' . ($outcome->server ?? '');
            $row = $rows[$id] ?? ['source' => $outcome->source, 'server' => $outcome->server, 'answered' => 0, 'unknown' => 0, 'failed' => 0, 'last_failure' => null, 'last_failure_at' => null];
            match ($bucket) {
                'answered' => $row['answered']++,
                'unknown' => $row['unknown']++,
                default => $row['failed']++,
            };
            if ($bucket !== 'answered' && $outcome->reason !== null) {
                $row['last_failure'] = $outcome->reason;
                $row['last_failure_at'] = $utc->format(\DATE_ATOM);
            }
            $rows[$id] = $row;
            if ($outcome->conclusive() && preg_match(self::TLD, $tld) === 1) {
                $last[$tld] = ['source' => $outcome->source, 'server' => $outcome->server, 'at' => $utc->format(\DATE_ATOM)];
            }
        }
        $this->redis->setEx($key, self::HOUR_TTL, json_encode($rows, JSON_THROW_ON_ERROR));
        foreach ($last as $tld => $answer) {
            $this->redis->setEx(self::lastKey($tld), self::LAST_TTL, json_encode($answer, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * The last 24 hours, per source and server.
     *
     * @return list<array{source: string, server: ?string, answered: int, unknown: int, failed: int, last_failure: ?string, last_failure_at: ?string}>
     * @phpstan-impure
     */
    public function summary(\DateTimeImmutable $now): array
    {
        $utc = $now->setTimezone(new \DateTimeZone('UTC'));
        $sum = [];
        for ($i = 0; $i < self::HOURS; $i++) {
            foreach (self::decodeHour($this->redis->get(self::hourKey($utc->modify("-{$i} hours")))) as $id => $row) {
                if (!isset($sum[$id])) {
                    $sum[$id] = $row;
                    continue;
                }
                foreach (['answered', 'unknown', 'failed'] as $count) {
                    $sum[$id][$count] += $row[$count];
                }
                if ($row['last_failure_at'] !== null && ($sum[$id]['last_failure_at'] === null || $row['last_failure_at'] > $sum[$id]['last_failure_at'])) {
                    $sum[$id]['last_failure'] = $row['last_failure'];
                    $sum[$id]['last_failure_at'] = $row['last_failure_at'];
                }
            }
        }
        $rows = array_values($sum);
        $order = array_flip(LookupOutcome::SOURCES);
        usort($rows, static fn (array $a, array $b): int => [$order[$a['source']] ?? 9, $a['server'] ?? ''] <=> [$order[$b['source']] ?? 9, $b['server'] ?? '']);

        return $rows;
    }

    /**
     * @return array{source: string, server: ?string, at: string}|null
     * @phpstan-impure
     */
    public function lastAnswer(string $tld): ?array
    {
        if (preg_match(self::TLD, $tld) !== 1) {
            return null;
        }
        $raw = $this->redis->get(self::lastKey($tld));
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !in_array($data['source'] ?? null, LookupOutcome::SOURCES, true) || !is_string($data['at'] ?? null)) {
            return null;
        }
        $server = $data['server'] ?? null;

        return [
            'source' => (string) $data['source'],
            'server' => is_string($server) && WhoisReplyReader::isValidServer($server) ? $server : null,
            'at' => $data['at'],
        ];
    }

    private static function hourKey(\DateTimeImmutable $utc): string
    {
        return 'pc:lookup:health:' . $utc->format('YmdH');
    }

    private static function lastKey(string $tld): string
    {
        return 'pc:lookup:last:' . $tld;
    }

    /** @return array<string, array{source: string, server: ?string, answered: int, unknown: int, failed: int, last_failure: ?string, last_failure_at: ?string}> */
    private static function decodeHour(?string $raw): array
    {
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $rows = [];
        foreach (is_array($data) ? $data : [] as $id => $row) {
            if (!is_string($id) || !is_array($row) || !in_array($row['source'] ?? null, LookupOutcome::SOURCES, true)) {
                continue;
            }
            $server = $row['server'] ?? null;
            $failure = $row['last_failure'] ?? null;
            $failureAt = $row['last_failure_at'] ?? null;
            $rows[$id] = [
                'source' => (string) $row['source'],
                'server' => is_string($server) && WhoisReplyReader::isValidServer($server) ? $server : null,
                'answered' => max(0, is_int($row['answered'] ?? null) ? $row['answered'] : 0),
                'unknown' => max(0, is_int($row['unknown'] ?? null) ? $row['unknown'] : 0),
                'failed' => max(0, is_int($row['failed'] ?? null) ? $row['failed'] : 0),
                'last_failure' => is_string($failure) && preg_match('/^[a-z0-9_.]{1,48}$/', $failure) === 1 ? $failure : null,
                'last_failure_at' => is_string($failureAt) ? $failureAt : null,
            ];
        }

        return $rows;
    }
}
