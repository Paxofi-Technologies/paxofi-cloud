<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Monitoring;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Contracts\ServiceCallLog;
use PaxofiCloud\Application\Monitoring\CallOutcome;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Application\Monitoring\ServiceCallSummary;
use PaxofiCloud\Infrastructure\Time\SystemClock;
use PaxofiCloud\Integration\Provider\Http\MonitoredTransport;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;

/**
 * Real-call outcomes in Redis (THREAT-MODEL-SERVICE-STATUS.md SS-3, SS-4):
 * one hash per service with the latest call, success and failure and the
 * outages in a row (30 days), plus one counter hash per service per UTC hour
 * (26 hours). One Lua call per record, so concurrent workers never lose a
 * count.
 */
final readonly class RedisServiceCallLog implements ServiceCallLog
{
    public const int STATE_TTL = 30 * 86_400;
    public const int HOUR_TTL = 26 * 3_600;

    private const string RECORD = <<<'LUA'
        local s, b = KEYS[1], KEYS[2]
        local outcome, at, code, ms = ARGV[1], ARGV[2], ARGV[3], ARGV[4]
        redis.call('HSET', s, 'last_at', at, 'last_outcome', outcome, 'last_code', code, 'last_ms', ms)
        if ARGV[5] == '1' then
          redis.call('HSET', s, 'last_ok_at', at)
        else
          redis.call('HSET', s, 'last_fail_at', at, 'last_fail_outcome', outcome, 'last_fail_code', code)
        end
        if ARGV[6] == '1' then
          redis.call('HINCRBY', s, 'outages_in_row', 1)
        else
          redis.call('HSET', s, 'outages_in_row', 0)
        end
        redis.call('EXPIRE', s, tonumber(ARGV[7]))
        redis.call('HINCRBY', b, outcome, 1)
        redis.call('EXPIRE', b, tonumber(ARGV[8]))
        return 1
        LUA;

    private const string READ = <<<'LUA'
        local out = {redis.call('HGETALL', KEYS[1])}
        for i = 2, #KEYS do
          out[#out + 1] = redis.call('HGETALL', KEYS[i])
        end
        return out
        LUA;

    /** @param \Closure(): RedisClient $redis resolved on first use, so a worker without Redis still starts (SS-3) */
    public function __construct(private \Closure $redis)
    {
    }

    public static function on(RedisClient $redis): self
    {
        return new self(static fn (): RedisClient => $redis);
    }

    /**
     * Wraps a transport so its calls to these endpoints are recorded (SS-2).
     *
     * @param list<array{0: ProviderEndpoint, 1: MonitoredService}> $services
     */
    public function watch(ProviderTransport $transport, array $services): ProviderTransport
    {
        return new MonitoredTransport($transport, $this, new SystemClock(), $services);
    }

    public static function stateKey(MonitoredService $service): string
    {
        return 'pc:svc:' . $service->value;
    }

    public static function hourKey(MonitoredService $service, \DateTimeImmutable $at): string
    {
        return 'pc:svc:' . $service->value . ':h:' . $at->setTimezone(new \DateTimeZone('UTC'))->format('YmdH');
    }

    public function record(MonitoredService $service, CallOutcome $outcome, int $httpCode, int $milliseconds, \DateTimeImmutable $at): void
    {
        try {
            ($this->redis)()->evaluate(self::RECORD, [self::stateKey($service), self::hourKey($service, $at)], [
                $outcome->value,
                (string) $at->getTimestamp(),
                (string) max(0, min(999, $httpCode)),
                (string) max(0, $milliseconds),
                $outcome->isSuccess() ? '1' : '0',
                $outcome->isOutage() ? '1' : '0',
                (string) self::STATE_TTL,
                (string) self::HOUR_TTL,
            ]);
        } catch (\Throwable) {
            // SS-3: Redis trouble never reaches the call being recorded.
        }
    }

    public function summary(MonitoredService $service, \DateTimeImmutable $now): ServiceCallSummary
    {
        $keys = [self::stateKey($service)];
        for ($h = 0; $h < 24; $h++) {
            $keys[] = self::hourKey($service, $now->modify('-' . $h . ' hours'));
        }
        $reply = ($this->redis)()->evaluate(self::READ, $keys);
        if (!is_array($reply) || $reply === []) {
            return new ServiceCallSummary();
        }
        $state = self::pairs($reply[0] ?? null);
        $day = [];
        foreach (array_slice($reply, 1) as $bucket) {
            foreach (self::pairs($bucket) as $field => $count) {
                $outcome = CallOutcome::tryFrom($field);
                if ($outcome !== null && ctype_digit($count)) {
                    $day[$outcome->value] = ($day[$outcome->value] ?? 0) + (int) $count;
                }
            }
        }

        return new ServiceCallSummary(
            lastAt: self::int($state['last_at'] ?? null),
            lastOutcome: CallOutcome::tryFrom($state['last_outcome'] ?? ''),
            lastCode: self::int($state['last_code'] ?? null) ?? 0,
            lastMs: self::int($state['last_ms'] ?? null) ?? 0,
            lastOkAt: self::int($state['last_ok_at'] ?? null),
            lastFailAt: self::int($state['last_fail_at'] ?? null),
            lastFailOutcome: CallOutcome::tryFrom($state['last_fail_outcome'] ?? ''),
            lastFailCode: self::int($state['last_fail_code'] ?? null) ?? 0,
            outagesInRow: self::int($state['outages_in_row'] ?? null) ?? 0,
            day: $day,
        );
    }

    /** @return array<string, string> a flat HGETALL reply, or a map (some clients convert it) */
    private static function pairs(mixed $reply): array
    {
        if (!is_array($reply)) {
            return [];
        }
        $pairs = [];
        if (array_is_list($reply)) {
            for ($i = 0; $i + 1 < count($reply); $i += 2) {
                if (is_string($reply[$i]) && (is_string($reply[$i + 1]) || is_int($reply[$i + 1]))) {
                    $pairs[$reply[$i]] = (string) $reply[$i + 1];
                }
            }

            return $pairs;
        }
        foreach ($reply as $k => $v) {
            if (is_string($v) || is_int($v)) {
                $pairs[(string) $k] = (string) $v;
            }
        }

        return $pairs;
    }

    private static function int(?string $value): ?int
    {
        return $value !== null && ctype_digit($value) && strlen($value) <= 12 ? (int) $value : null;
    }
}
