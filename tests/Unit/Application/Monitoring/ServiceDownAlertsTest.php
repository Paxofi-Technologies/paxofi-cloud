<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Monitoring;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Monitoring\CallOutcome;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Application\Monitoring\ServiceCallSummary;
use PaxofiCloud\Application\Monitoring\ServiceDownAlerts;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\FailingRedis;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\InMemoryServiceCallLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Service down alerts (THREAT-MODEL-SERVICE-STATUS.md SS-9 to SS-13; SS-T9 to SS-T13). */
final class ServiceDownAlertsTest extends TestCase
{
    private const int NOW = 1_797_084_000; // 2026-12-12T14:00:00Z

    private InMemoryServiceCallLog $log;
    private InMemoryStaffDirectory $directory;
    private RecordingOutbox $outbox;
    private InMemoryRedis $redis;
    private ScriptedRateLimiter $limiter;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->log = new InMemoryServiceCallLog();
        $this->directory = new InMemoryStaffDirectory();
        $this->member('op', 'operator@example.test', 'Olu Operator', StaffRole::ProvisioningOperator);
        $this->member('ma', 'manager@example.test', 'Ada Manager', StaffRole::SecurityAdmin);
        $this->member('bi', 'billing@example.test', 'Bola Billing', StaffRole::Billing);
        $this->member('su', 'support@example.test', 'Sam Support', StaffRole::Support);
        $this->member('ol', 'old@example.test', 'Old Operator', StaffRole::ProvisioningOperator, 'disabled');
        $this->outbox = new RecordingOutbox();
        $this->redis = new InMemoryRedis();
        $this->limiter = new ScriptedRateLimiter();
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('@' . self::NOW));
        $this->logger = new RecordingLogger();
    }

    private function member(string $id, string $email, string $name, StaffRole $role, string $status = 'active'): void
    {
        $staffId = str_repeat($id, 16);
        $this->directory->add($staffId, $status, $role);
        $this->directory->profiles[$staffId] = ['email' => $email, 'full_name' => $name];
    }

    private function alerts(?RedisClient $redis = null): ServiceDownAlerts
    {
        return new ServiceDownAlerts(
            $this->log,
            $this->directory,
            $this->outbox,
            $redis ?? $this->redis,
            $this->limiter,
            new AuditTrail($this->audit, $this->clock, $this->logger),
            $this->clock,
            $this->logger,
        );
    }

    private function down(MonitoredService $service, int $failures = 3, CallOutcome $outcome = CallOutcome::ServerError, int $code = 503): void
    {
        $at = $this->clock->now()->getTimestamp() - 30;
        $this->log->summaries[$service->value] = new ServiceCallSummary(
            lastAt: $at,
            lastOutcome: $outcome,
            lastCode: $code,
            lastMs: 120,
            lastOkAt: $at - 600,
            lastFailAt: $at,
            lastFailOutcome: $outcome,
            lastFailCode: $code,
            outagesInRow: $failures,
        );
    }

    private function up(MonitoredService $service): void
    {
        $at = $this->clock->now()->getTimestamp() - 10;
        $this->log->summaries[$service->value] = new ServiceCallSummary(
            lastAt: $at,
            lastOutcome: CallOutcome::Ok,
            lastCode: 200,
            lastMs: 90,
            lastOkAt: $at,
            lastFailAt: $at - 60,
            lastFailOutcome: CallOutcome::ServerError,
            lastFailCode: 503,
            outagesInRow: 0,
        );
    }

    private function later(int $seconds): void
    {
        $this->clock->advance('+' . $seconds . ' seconds');
    }

    /** @return list<string> */
    private function recipients(): array
    {
        $to = array_column($this->outbox->queued, 'to');
        sort($to);

        return $to;
    }

    public function testADownServiceEmailsOperatorsAndManagersWithFixedValuesOnly(): void
    {
        $this->down(MonitoredService::Paystack, 4);

        self::assertSame(1, $this->alerts()->check());

        self::assertSame(['manager@example.test', 'operator@example.test'], $this->recipients(), 'SS-12: not Billing, not Support, not disabled staff');
        self::assertSame(EmailTemplates::SERVICE_DOWN, $this->outbox->queued[0]['template']);
        $parameters = $this->outbox->queued[0]['parameters'];
        unset($parameters['name']);
        self::assertSame([
            'service' => 'paystack',
            'outcome' => 'server_error',
            'code' => '503',
            'failures' => '4',
            'time' => '2026-12-12T14:00:00Z',
        ], $parameters, 'SS-T10: enum key, class, integers and time only');

        self::assertSame(ServiceDownAlerts::EPISODE_SECONDS, $this->redis->ttl[ServiceDownAlerts::episodeKey(MonitoredService::Paystack)]);
        $event = $this->audit->events[0] ?? null;
        self::assertNotNull($event);
        self::assertSame(AuditEventType::SERVICE_STATUS_ALERT, $event->type);
        self::assertSame(['service' => 'paystack', 'kind' => 'down', 'outages_in_row' => 4, 'members' => 2], $event->details, 'SS-T13');
    }

    public function testAServiceThatStaysDownIsReportedOnce(): void
    {
        $this->down(MonitoredService::Brevo);
        self::assertSame(1, $this->alerts()->check());

        for ($i = 0; $i < 5; $i++) {
            $this->later(3_600 * 2);
            $this->down(MonitoredService::Brevo, 3 + $i);
            self::assertSame(0, $this->alerts()->check(), 'SS-10: one alert per outage, however long it lasts');
        }
        self::assertCount(2, $this->outbox->queued);
    }

    public function testRecoverySendsOneNoteWithWhenItWentDown(): void
    {
        $this->down(MonitoredService::Go54, 3, CallOutcome::NoResponse, 0);
        $this->alerts()->check();
        self::assertSame('0', $this->outbox->queued[0]['parameters']['code']);
        $this->outbox->queued = [];

        $this->later(900);
        $this->up(MonitoredService::Go54);
        self::assertSame(1, $this->alerts()->check());
        self::assertSame(0, $this->alerts()->check(), 'one recovery note');

        self::assertSame(EmailTemplates::SERVICE_RECOVERED, $this->outbox->queued[0]['template']);
        $parameters = $this->outbox->queued[0]['parameters'];
        unset($parameters['name']);
        self::assertSame(['service' => 'go54', 'since' => '2026-12-12T14:00:00Z', 'time' => '2026-12-12T14:15:00Z'], $parameters);
        self::assertCount(2, $this->outbox->queued);
        self::assertFalse($this->redis->exists(ServiceDownAlerts::episodeKey(MonitoredService::Go54)));
    }

    public function testAFlappingServiceSendsOneDownAndOneRecoveryPerCooldown(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->down(MonitoredService::Namecheap);
            $this->alerts()->check();
            $this->later(600);
            $this->up(MonitoredService::Namecheap);
            $this->alerts()->check();
            $this->later(600);
        }

        self::assertSame(
            [EmailTemplates::SERVICE_DOWN, EmailTemplates::SERVICE_DOWN, EmailTemplates::SERVICE_RECOVERED, EmailTemplates::SERVICE_RECOVERED],
            array_column($this->outbox->queued, 'template'),
            'SS-T9: within 6 hours, one down alert and one recovery note (2 staff each)',
        );

        $cooldown = 'pc:svcalert:cooldown:namecheap';
        self::assertSame(ServiceDownAlerts::COOLDOWN_SECONDS, $this->redis->ttl[$cooldown]);
        $this->later(ServiceDownAlerts::COOLDOWN_SECONDS);
        $this->redis->delete($cooldown); // the fake records expiry but does not enforce it
        $this->down(MonitoredService::Namecheap);
        self::assertSame(1, $this->alerts()->check(), 'a new outage after the cooldown is reported');
    }

    public function testAQuietOutageSendsNoRecoveryNote(): void
    {
        $this->down(MonitoredService::Dynadot);
        $this->alerts()->check();
        $this->later(600);
        $this->up(MonitoredService::Dynadot);
        $this->alerts()->check();
        $this->outbox->queued = [];

        $this->later(600);
        $this->down(MonitoredService::Dynadot);
        self::assertSame(0, $this->alerts()->check(), 'inside the cooldown');
        $this->later(600);
        $this->up(MonitoredService::Dynadot);
        self::assertSame(0, $this->alerts()->check(), 'staff were not told it was down, so no "back up" note');
        self::assertSame([], $this->outbox->queued);
    }

    public function testAnOutageThatGoesQuietEndsWithoutAnEmail(): void
    {
        $this->down(MonitoredService::Postmark);
        $this->alerts()->check();
        $this->outbox->queued = [];

        $this->later(86_400 + 60);
        self::assertSame(0, $this->alerts()->check());
        self::assertSame([], $this->outbox->queued, 'not used for 24 hours is not "back up"');
        self::assertFalse($this->redis->exists(ServiceDownAlerts::episodeKey(MonitoredService::Postmark)));
    }

    public function testOtherFailuresKeepTheEpisodeOpen(): void
    {
        $this->down(MonitoredService::Flutterwave);
        $this->alerts()->check();
        $this->outbox->queued = [];

        $at = $this->clock->now()->getTimestamp();
        $this->log->summaries['flutterwave'] = new ServiceCallSummary(lastAt: $at, lastOutcome: CallOutcome::AuthRefused, lastCode: 401, lastFailAt: $at, lastFailOutcome: CallOutcome::AuthRefused, lastFailCode: 401);
        self::assertSame(0, $this->alerts()->check());
        self::assertTrue($this->redis->exists(ServiceDownAlerts::episodeKey(MonitoredService::Flutterwave)), 'refused keys are not a recovery');
    }

    public function testFewerThanThreeFailuresAndOtherStatesSendNothing(): void
    {
        $this->down(MonitoredService::Spaceship, 2);
        $at = $this->clock->now()->getTimestamp();
        $this->log->summaries['resend'] = new ServiceCallSummary(lastAt: $at, lastOutcome: CallOutcome::RateLimited, lastCode: 429, lastFailAt: $at, lastFailOutcome: CallOutcome::RateLimited, lastFailCode: 429);
        $this->up(MonitoredService::Turnstile);

        self::assertSame(0, $this->alerts()->check());
        self::assertSame([], $this->outbox->queued, 'SS-9 / SS-R5: only Down alerts');
    }

    public function testTheHourlyCapHoldsAcrossServices(): void
    {
        foreach (MonitoredService::cases() as $service) {
            $this->down($service);
        }

        self::assertSame(ServiceDownAlerts::HOURLY_CAP, $this->alerts()->check());
        self::assertContains('service_status.alert_suppressed', array_column($this->logger->records, 'message'));
    }

    public function testRedisFailureSendsNothingAndNeverThrows(): void
    {
        $this->down(MonitoredService::Paystack);

        self::assertSame(0, $this->alerts(new FailingRedis())->check());
        self::assertSame([], $this->outbox->queued, 'SS-T11: no claim, no email');
        self::assertContains('service_status.alert_failed', array_column($this->logger->records, 'message'));
    }

    public function testChecksRunAtMostOnceAMinute(): void
    {
        $alerts = $this->alerts();
        self::assertSame(0, $alerts->checkIfDue());
        $this->down(MonitoredService::Paystack);
        $this->later(30);
        self::assertSame(0, $alerts->checkIfDue(), 'not due yet');
        $this->later(30);
        self::assertSame(1, $alerts->checkIfDue());
    }
}
