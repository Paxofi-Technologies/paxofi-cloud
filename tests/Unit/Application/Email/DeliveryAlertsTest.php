<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Email;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Contracts\EmailDeliveryStats;
use PaxofiCloud\Application\Contracts\EmailQuota;
use PaxofiCloud\Application\Email\DeliveryAlerts;
use PaxofiCloud\Application\Email\DeliveryCounts;
use PaxofiCloud\Application\Email\DeliveryFailureKind;
use PaxofiCloud\Application\Email\EmailDeliveryFailed;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Email\QuotaReading;
use PaxofiCloud\Application\Staff\StaffManagerAlerts;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\FailingRedis;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PHPUnit\Framework\TestCase;

/** Email threat model E-17, E-18; M-30 to M-33, M-35 to M-38. */
final class DeliveryAlertsTest extends TestCase
{
    private RecordingOutbox $outbox;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private RecordingLogger $logger;
    /** @var array<string, DeliveryCounts> */
    private array $counts = [];
    private ?\DateTimeImmutable $asked = null;

    protected function setUp(): void
    {
        $this->outbox = new RecordingOutbox();
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-12T10:00:00Z'));
        $this->logger = new RecordingLogger();
    }

    private function alerts(?RedisClient $redis = null, bool $statsFail = false, ?EmailQuota $quota = null): DeliveryAlerts
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(str_repeat('m1', 16), 'active', StaffRole::SecurityAdmin);
        $directory->profiles[str_repeat('m1', 16)] = ['email' => 'manager@example.test', 'full_name' => 'Ada Manager'];
        $directory->add(str_repeat('s1', 16), 'active', StaffRole::Support);
        $directory->profiles[str_repeat('s1', 16)] = ['email' => 'support@example.test', 'full_name' => 'Sam Support'];
        $stats = new class ($this, $statsFail) implements EmailDeliveryStats {
            public function __construct(private DeliveryAlertsTest $test, private bool $fail)
            {
            }

            public function since(\DateTimeImmutable $since): array
            {
                if ($this->fail) {
                    throw new \RuntimeException('database gone');
                }

                return $this->test->stats($since);
            }
        };

        return new DeliveryAlerts($stats, $redis ?? new InMemoryRedis(), new StaffManagerAlerts($directory, $this->outbox, $this->logger), new AuditTrail($this->audit, $this->clock, $this->logger), $this->clock, $this->logger, $quota);
    }

    /** @return array<string, DeliveryCounts> */
    public function stats(\DateTimeImmutable $since): array
    {
        $this->asked = $since;

        return $this->counts;
    }

    public function testAHardBounceRateAtTheLimitAlertsTheManagersOnly(): void
    {
        $this->counts = ['brevo' => new DeliveryCounts(100, 5, 0)];

        self::assertSame(1, $this->alerts()->checkRates());
        self::assertEquals(new \DateTimeImmutable('2026-12-11T10:00:00Z'), $this->asked, 'the last 24 hours');
        self::assertCount(1, $this->outbox->queued, 'staff managers only, not Support');
        self::assertSame('manager@example.test', $this->outbox->queued[0]['to']);
        self::assertSame(EmailTemplates::EMAIL_DELIVERY_PROBLEM, $this->outbox->queued[0]['template']);
        self::assertSame(['name' => 'Ada Manager', 'problem' => 'hard_bounces', 'source' => 'brevo', 'affected' => '5', 'sent' => '100', 'time' => '2026-12-12T10:00:00Z'], $this->outbox->queued[0]['parameters']);
        $event = $this->audit->events[0];
        self::assertSame(AuditEventType::EMAIL_DELIVERY_ALERT, $event->type);
        self::assertSame(['problem' => 'hard_bounces', 'source' => 'brevo', 'affected' => 5, 'sent' => 100, 'window_hours' => 24], $event->details);
    }

    public function testBelowEitherThresholdNothingHappens(): void
    {
        $this->counts = [
            'brevo' => new DeliveryCounts(101, 5, 0),      // 4.95 %
            'postmark' => new DeliveryCounts(10, 4, 0),    // 40 % but only 4
            'resend' => new DeliveryCounts(1000, 0, 2),    // 0.2 %
        ];

        self::assertSame(0, $this->alerts()->checkRates());
        self::assertSame([], $this->outbox->queued);
        self::assertSame([], $this->audit->events);
    }

    public function testComplaintsAlertAtPointThreePercentAndAtLeastTwo(): void
    {
        $this->counts = ['postmark' => new DeliveryCounts(600, 0, 2), 'resend' => new DeliveryCounts(10, 0, 1)];

        self::assertSame(1, $this->alerts()->checkRates());
        self::assertSame('complaints', $this->outbox->queued[0]['parameters']['problem']);
        self::assertSame('postmark', $this->outbox->queued[0]['parameters']['source']);
    }

    public function testEachProblemAlertsAtMostOnceADayPerSource(): void
    {
        $redis = new InMemoryRedis();
        $this->counts = ['brevo' => new DeliveryCounts(50, 10, 3)];
        $alerts = $this->alerts($redis);

        self::assertSame(2, $alerts->checkRates(), 'bounces and complaints are separate problems');
        self::assertSame(0, $alerts->checkRates());
        $this->clock->advance('+13 hours');
        self::assertSame(0, $alerts->checkRates(), 'same UTC day');
        $this->clock->advance('+2 hours');
        self::assertSame(2, $alerts->checkRates(), 'the next UTC day');
        self::assertCount(4, $this->outbox->queued);
    }

    public function testWithoutTheDailyClaimNothingIsQueued(): void
    {
        $redis = new FailingRedis();
        $this->counts = ['brevo' => new DeliveryCounts(50, 10, 0)];

        self::assertSame(0, $this->alerts($redis)->checkRates());
        self::assertSame([], $this->outbox->queued);
        self::assertSame([], $this->audit->events);
        self::assertContains('email.delivery_alert_failed', array_column($this->logger->records, 'message'));
    }

    public function testAStatsFailureIsLoggedNotThrown(): void
    {
        self::assertSame(0, $this->alerts(statsFail: true)->checkRates());
        self::assertContains('email.delivery_alert_failed', array_column($this->logger->records, 'message'));
    }

    public function testABrevoQuotaRefusalAlertsOnceAndOtherFailuresDoNot(): void
    {
        $alerts = $this->alerts();
        $alerts->providerFailed(new EmailDeliveryFailed(DeliveryFailureKind::Transient, 'brevo', 'HTTP 503'));
        self::assertSame([], $this->outbox->queued);

        $quota = new EmailDeliveryFailed(DeliveryFailureKind::Transient, 'brevo', 'out of credits', alertCode: DeliveryAlerts::QUOTA_EXHAUSTED);
        $alerts->providerFailed($quota);
        $alerts->providerFailed($quota);
        self::assertCount(1, $this->outbox->queued);
        self::assertSame(['name' => 'Ada Manager', 'problem' => 'quota_exhausted', 'source' => 'brevo', 'affected' => '0', 'sent' => '0', 'time' => '2026-12-12T10:00:00Z'], $this->outbox->queued[0]['parameters']);

        // The relay is the same Brevo account, so it is the same alert.
        $alerts->providerFailed(new EmailDeliveryFailed(DeliveryFailureKind::Transient, 'brevo-smtp', 'x', alertCode: DeliveryAlerts::QUOTA_EXHAUSTED));
        self::assertCount(1, $this->outbox->queued);
    }

    private static function quota(?QuotaReading $reading, bool $throws = false): EmailQuota
    {
        return new class ($reading, $throws) implements EmailQuota {
            public int $reads = 0;

            public function __construct(private ?QuotaReading $reading, private bool $throws)
            {
            }

            public function remaining(): ?QuotaReading
            {
                $this->reads++;
                if ($this->throws) {
                    throw new \RuntimeException('bug');
                }

                return $this->reading;
            }
        };
    }

    public function testLowBrevoCreditsAlertAtTheLineOncePerDay(): void
    {
        $redis = new InMemoryRedis();
        $alerts = $this->alerts($redis, quota: self::quota(new QuotaReading(DeliveryAlerts::QUOTA_LOW_CREDITS, false)));

        self::assertSame(1, $alerts->checkQuota());
        self::assertSame(0, $alerts->checkQuota(), 'once a day');
        self::assertCount(1, $this->outbox->queued);
        self::assertSame(['name' => 'Ada Manager', 'problem' => 'quota_low', 'source' => 'brevo', 'affected' => '1000', 'sent' => '0', 'time' => '2026-12-12T10:00:00Z'], $this->outbox->queued[0]['parameters']);
        self::assertSame(['problem' => 'quota_low', 'source' => 'brevo', 'affected' => 1000, 'sent' => 0, 'window_hours' => 24], $this->audit->events[0]->details);

        // A quota refusal later the same day is a different problem and still alerts.
        $alerts->providerFailed(new EmailDeliveryFailed(DeliveryFailureKind::Transient, 'brevo', 'x', alertCode: DeliveryAlerts::QUOTA_EXHAUSTED));
        self::assertCount(2, $this->outbox->queued);
    }

    public function testCreditsAboveTheLineRaiseNothing(): void
    {
        self::assertSame(0, $this->alerts(quota: self::quota(new QuotaReading(DeliveryAlerts::QUOTA_LOW_CREDITS + 1, false)))->checkQuota());
        self::assertSame(0, $this->alerts(quota: self::quota(new QuotaReading(DeliveryAlerts::QUOTA_LOW_FREE_CREDITS + 1, true)))->checkQuota());
        self::assertSame([], $this->outbox->queued);
        self::assertSame([], $this->audit->events);
    }

    public function testAFreePlanUsesTheLowerLine(): void
    {
        self::assertSame(0, $this->alerts(quota: self::quota(new QuotaReading(500, true)))->checkQuota());
        self::assertSame(1, $this->alerts(quota: self::quota(new QuotaReading(DeliveryAlerts::QUOTA_LOW_FREE_CREDITS, true)))->checkQuota());
        self::assertSame('100', $this->outbox->queued[0]['parameters']['affected']);
    }

    public function testZeroCreditsAlert(): void
    {
        self::assertSame(1, $this->alerts(quota: self::quota(new QuotaReading(0, false)))->checkQuota());
    }

    public function testUnknownCreditsOrNoBrevoRaiseNothingAndAFaultIsLogged(): void
    {
        self::assertSame(0, $this->alerts(quota: self::quota(null))->checkQuota());
        self::assertSame(0, $this->alerts()->checkQuota(), 'no BREVO_API_KEY, no check');
        self::assertSame(0, $this->alerts(quota: self::quota(null, throws: true))->checkQuota());
        self::assertSame([], $this->outbox->queued);
        self::assertContains('email.delivery_alert_failed', array_column($this->logger->records, 'message'));
    }

    public function testLowCreditsWithoutTheDailyClaimQueueNothing(): void
    {
        self::assertSame(0, $this->alerts(new FailingRedis(), quota: self::quota(new QuotaReading(0, false)))->checkQuota());
        self::assertSame([], $this->outbox->queued);
    }

    public function testThresholdArithmetic(): void
    {
        self::assertTrue(DeliveryAlerts::over(5, 100, 5, 500));
        self::assertFalse(DeliveryAlerts::over(5, 101, 5, 500));
        self::assertFalse(DeliveryAlerts::over(4, 4, 5, 500));
        self::assertTrue(DeliveryAlerts::over(5, 0, 5, 500), 'reports for mail sent before the window still count against itself');
        self::assertTrue(DeliveryAlerts::over(3, 1000, 2, 30));
        self::assertFalse(DeliveryAlerts::over(2, 1000, 2, 30));
        self::assertSame('brevo', DeliveryAlerts::source('brevo-smtp'));
        self::assertNull(DeliveryAlerts::source('smtp'), 'our own SMTP server sends no reports');
    }
}
