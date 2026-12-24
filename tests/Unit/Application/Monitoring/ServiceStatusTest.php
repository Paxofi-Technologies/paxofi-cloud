<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Monitoring;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Monitoring\CallOutcome;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Application\Monitoring\ServiceCallSummary;
use PaxofiCloud\Application\Monitoring\ServiceCheckRefused;
use PaxofiCloud\Application\Monitoring\ServiceStatus;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\InMemoryServiceCallLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The Service status page and Check now (THREAT-MODEL-SERVICE-STATUS.md SS-5 to SS-7; SS-T4 to SS-T8). */
final class ServiceStatusTest extends TestCase
{
    private const string FINANCE = 'f1000000000000000000000000000001';
    private const string SUPPORT = 's1000000000000000000000000000001';
    private const int NOW = 1_797_084_000; // 2026-12-12T13:20:00Z

    private InMemoryServiceCallLog $log;
    private InMemoryRedis $redis;
    private InMemoryAuditLog $audit;
    private ScriptedRateLimiter $limiter;
    private MutableClock $clock;

    protected function setUp(): void
    {
        $this->log = new InMemoryServiceCallLog();
        $this->redis = new InMemoryRedis();
        $this->audit = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
        $this->clock = new MutableClock(new \DateTimeImmutable('@' . self::NOW));
    }

    private function service(): ServiceStatus
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::FINANCE, 'active', StaffRole::Finance);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $trail = AuditFixtures::trail($this->audit);

        return new ServiceStatus(new StaffAuthorizer($directory, $trail), $this->log, $this->redis, $this->limiter, $trail, $this->clock);
    }

    /** @return iterable<string, array{ServiceCallSummary, string}> */
    public static function summaries(): iterable
    {
        $now = self::NOW;
        yield 'never called' => [new ServiceCallSummary(), 'idle'];
        yield 'last call over a day ago' => [new ServiceCallSummary(lastAt: $now - 90_000, lastOutcome: CallOutcome::Ok, lastOkAt: $now - 90_000), 'idle'];
        yield 'three outages in a row' => [new ServiceCallSummary(lastAt: $now - 60, lastOutcome: CallOutcome::NoResponse, lastFailAt: $now - 60, outagesInRow: 3), 'down'];
        yield 'key refused' => [new ServiceCallSummary(lastAt: $now - 60, lastOutcome: CallOutcome::AuthRefused, lastCode: 401, lastFailAt: $now - 60), 'access_refused'];
        yield 'rate limited' => [new ServiceCallSummary(lastAt: $now - 60, lastOutcome: CallOutcome::RateLimited, lastCode: 429, lastFailAt: $now - 60), 'rate_limited'];
        yield 'one outage' => [new ServiceCallSummary(lastAt: $now - 60, lastOutcome: CallOutcome::ServerError, lastFailAt: $now - 60, outagesInRow: 1), 'errors'];
        yield 'recovered within the hour' => [new ServiceCallSummary(lastAt: $now - 60, lastOutcome: CallOutcome::Ok, lastOkAt: $now - 60, lastFailAt: $now - 1_800), 'errors'];
        yield 'working' => [new ServiceCallSummary(lastAt: $now - 60, lastOutcome: CallOutcome::Ok, lastOkAt: $now - 60, lastFailAt: $now - 7_200), 'working'];
        yield 'a 404 answer is working' => [new ServiceCallSummary(lastAt: $now - 60, lastOutcome: CallOutcome::Answered, lastCode: 404, lastOkAt: $now - 60), 'working'];
    }

    #[DataProvider('summaries')]
    public function testStatusRules(ServiceCallSummary $summary, string $status): void
    {
        self::assertSame($status, $summary->status(self::NOW));
    }

    public function testTheOverviewListsEveryServiceWithAllowListedValuesOnly(): void
    {
        $this->log->summaries['paystack'] = new ServiceCallSummary(lastAt: self::NOW - 30, lastOutcome: CallOutcome::ServerError, lastCode: 502, lastMs: 812, lastOkAt: self::NOW - 600, lastFailAt: self::NOW - 30, lastFailOutcome: CallOutcome::ServerError, lastFailCode: 502, outagesInRow: 4, day: ['ok' => 40, 'server_error' => 4]);

        $overview = $this->service()->overview(self::FINANCE, AuditFixtures::client());

        self::assertCount(count(MonitoredService::cases()), $overview['services']);
        $paystack = array_values(array_filter($overview['services'], static fn (array $s): bool => $s['key'] === 'paystack'))[0];
        self::assertSame('down', $paystack['status']);
        self::assertSame('payments', $paystack['group']);
        self::assertSame(502, $paystack['last_code']);
        self::assertSame(['ok' => 40, 'answered' => 0, 'auth_refused' => 0, 'rate_limited' => 0, 'server_error' => 4, 'no_response' => 0, 'old_data' => 0], $paystack['day']);
        self::assertSame(gmdate(\DATE_ATOM, self::NOW - 30), $paystack['last_at']);
        self::assertNull($overview['check']);
    }

    public function testStaffWithoutReportsViewAreRefused(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        $this->service()->overview(self::SUPPORT, AuditFixtures::client());
    }

    public function testStaffWithoutReportsViewCannotStartACheck(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        $this->service()->requestCheck(self::SUPPORT, AuditFixtures::client());
    }

    public function testCheckNowStartsOneSharedRunOverEveryServiceAndIsAudited(): void
    {
        $check = $this->service()->requestCheck(self::FINANCE, AuditFixtures::client());

        self::assertFalse($check['finished']);
        self::assertSame(count(MonitoredService::overHttps()), $check['remaining']);
        $run = ServiceStatus::run($this->redis);
        self::assertNotNull($run);
        self::assertSame(array_column(MonitoredService::overHttps(), 'value'), $run['pending']);
        self::assertNotContains('ns1', $run['pending'], 'SS-18: name servers do not speak HTTPS');
        self::assertSame(ServiceStatus::RUN_TTL, $this->redis->ttl[ServiceStatus::RUN]);
        $event = $this->audit->events[0];
        self::assertSame(AuditEventType::SERVICE_STATUS_CHECK_REQUESTED, $event->type);
        self::assertSame(AuditEvent::SUCCESS, $event->outcome);
    }

    public function testASecondCheckWhileOneIsRunningIsRefusedAndAudited(): void
    {
        $this->service()->requestCheck(self::FINANCE, AuditFixtures::client());

        self::assertSame(ServiceCheckRefused::RUNNING, $this->refusal());
        self::assertSame(AuditEvent::FAILURE, $this->audit->events[1]->outcome);
        self::assertSame(['actor' => self::FINANCE, 'reason' => 'check_running'], $this->audit->events[1]->details);
    }

    public function testAFinishedRunCanBeFollowedOnlyAfterAMinute(): void
    {
        $this->service()->requestCheck(self::FINANCE, AuditFixtures::client());
        $this->finishRun();
        $this->clock->advance('+20 seconds');

        try {
            $this->service()->requestCheck(self::FINANCE, AuditFixtures::client());
            self::fail('Expected a refusal.');
        } catch (ServiceCheckRefused $e) {
            self::assertSame(ServiceCheckRefused::TOO_SOON, $e->reason);
            self::assertSame(40, $e->retryAfter);
        }
        // A too-early click does not use up the hourly allowance.
        self::assertSame(1, array_sum($this->limiter->hits));

        $this->redis->delete(ServiceStatus::LOCK); // the lock's minute has passed
        $this->service()->requestCheck(self::FINANCE, AuditFixtures::client());
        self::assertSame(2, array_sum($this->limiter->hits));
    }

    public function testAnAbandonedRunDoesNotBlockANewOne(): void
    {
        $this->service()->requestCheck(self::FINANCE, AuditFixtures::client());
        $this->redis->delete(ServiceStatus::LOCK);
        $this->clock->advance('+11 minutes');

        $check = $this->service()->requestCheck(self::FINANCE, AuditFixtures::client());

        self::assertSame(count(MonitoredService::overHttps()), $check['remaining']);
    }

    public function testMoreThanFiveChecksAnHourPerStaffMemberAreRefused(): void
    {
        for ($i = 0; $i < ServiceStatus::PER_HOUR; $i++) {
            $this->service()->requestCheck(self::FINANCE, AuditFixtures::client());
            $this->finishRun();
            $this->redis->delete(ServiceStatus::LOCK);
        }

        self::assertSame(ServiceCheckRefused::THROTTLED, $this->refusal());
    }

    public function testAMalformedRunInRedisIsIgnored(): void
    {
        $this->redis->set(ServiceStatus::RUN, json_encode(['id' => '<script>', 'started' => self::NOW, 'pending' => ['paystack'], 'results' => []], JSON_THROW_ON_ERROR));
        self::assertNull(ServiceStatus::run($this->redis));

        $this->redis->set(ServiceStatus::RUN, json_encode([
            'id' => 'aaaaaaaaaaaaaaaa',
            'started' => self::NOW,
            'pending' => ['paystack', 'internal-host', 'paystack'],
            'results' => [
                'brevo' => ['reachable' => true, 'reason' => null, 'ms' => 40, 'at' => self::NOW],
                'evil' => ['reachable' => true, 'reason' => null, 'ms' => 1, 'at' => self::NOW],
                'resend' => ['reachable' => false, 'reason' => '<b>boom</b>', 'ms' => 1, 'at' => self::NOW],
            ],
        ], JSON_THROW_ON_ERROR));
        $run = ServiceStatus::run($this->redis);

        self::assertNotNull($run);
        self::assertSame(['paystack'], $run['pending']);
        self::assertSame(['brevo'], array_keys($run['results']));
    }

    private function finishRun(): void
    {
        $run = ServiceStatus::run($this->redis);
        self::assertNotNull($run);
        $run['pending'] = [];
        $this->redis->set(ServiceStatus::RUN, json_encode($run, JSON_THROW_ON_ERROR));
    }

    private function refusal(): string
    {
        try {
            $this->service()->requestCheck(self::FINANCE, AuditFixtures::client());
        } catch (ServiceCheckRefused $e) {
            return $e->reason;
        }
        self::fail('Expected a refusal.');
    }
}
