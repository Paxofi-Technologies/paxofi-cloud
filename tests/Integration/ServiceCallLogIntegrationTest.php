<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Application\Monitoring\CallOutcome;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Monitoring\RedisServiceCallLog;

/** Real-call outcomes in Redis 7 (THREAT-MODEL-SERVICE-STATUS.md SS-3 to SS-5). */
final class ServiceCallLogIntegrationTest extends IntegrationTestCase
{
    private RedisClient $redis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redis = Resolve::get(AppFactory::create(self::basePath())->container(), RedisClient::class);
        $now = new \DateTimeImmutable('2026-12-12T13:20:00Z');
        foreach (MonitoredService::cases() as $service) {
            $this->redis->delete(RedisServiceCallLog::stateKey($service));
            for ($h = 0; $h < 26; $h++) {
                $this->redis->delete(RedisServiceCallLog::hourKey($service, $now->modify('-' . $h . ' hours')));
            }
        }
    }

    public function testOutcomesAreCountedPerHourAndTheLatestCallsAreKept(): void
    {
        $log = RedisServiceCallLog::on($this->redis);
        $at = new \DateTimeImmutable('2026-12-12T11:59:00Z');
        $log->record(MonitoredService::Paystack, CallOutcome::Ok, 200, 120, $at);
        $log->record(MonitoredService::Paystack, CallOutcome::Answered, 404, 90, $at->modify('+2 minutes'));
        $log->record(MonitoredService::Paystack, CallOutcome::ServerError, 502, 800, $at->modify('+70 minutes'));
        $log->record(MonitoredService::Paystack, CallOutcome::NoResponse, 0, 3000, $at->modify('+71 minutes'));
        $log->record(MonitoredService::Paystack, CallOutcome::NoResponse, 0, 3000, $at->modify('+72 minutes'));
        // Another service is kept apart.
        $log->record(MonitoredService::Brevo, CallOutcome::AuthRefused, 401, 50, $at);

        $now = new \DateTimeImmutable('2026-12-12T13:20:00Z');
        $s = $log->summary(MonitoredService::Paystack, $now);

        self::assertSame($at->modify('+72 minutes')->getTimestamp(), $s->lastAt);
        self::assertSame(CallOutcome::NoResponse, $s->lastOutcome);
        self::assertSame(3000, $s->lastMs);
        self::assertSame($at->modify('+2 minutes')->getTimestamp(), $s->lastOkAt);
        self::assertSame(CallOutcome::NoResponse, $s->lastFailOutcome);
        self::assertSame(3, $s->outagesInRow);
        $day = $s->day;
        ksort($day);
        self::assertSame(['answered' => 1, 'no_response' => 2, 'ok' => 1, 'server_error' => 1], $day);
        self::assertSame('down', $s->status($now->getTimestamp()));

        $log->record(MonitoredService::Paystack, CallOutcome::Ok, 200, 100, $now);
        $s = $log->summary(MonitoredService::Paystack, $now);
        self::assertSame(0, $s->outagesInRow, 'a success ends the outage');
        self::assertSame('errors', $s->status($now->getTimestamp()), 'failures in the last hour still show');

        $brevo = $log->summary(MonitoredService::Brevo, $now);
        self::assertSame(CallOutcome::AuthRefused, $brevo->lastOutcome);
        self::assertSame(401, $brevo->lastFailCode);
        self::assertSame('access_refused', $brevo->status($now->getTimestamp()));
        self::assertNull($log->summary(MonitoredService::Resend, $now)->lastAt);
    }

    public function testKeysExpire(): void
    {
        $log = RedisServiceCallLog::on($this->redis);
        $at = new \DateTimeImmutable('2026-12-12T13:00:00Z');
        $log->record(MonitoredService::Go54, CallOutcome::Ok, 200, 10, $at);

        $ttl = static fn (RedisClient $r, string $key): mixed => $r->evaluate("return redis.call('TTL', KEYS[1])", [$key], []);
        self::assertGreaterThan(RedisServiceCallLog::STATE_TTL - 10, $ttl($this->redis, RedisServiceCallLog::stateKey(MonitoredService::Go54)));
        self::assertGreaterThan(RedisServiceCallLog::HOUR_TTL - 10, $ttl($this->redis, RedisServiceCallLog::hourKey(MonitoredService::Go54, $at)));
    }
}
