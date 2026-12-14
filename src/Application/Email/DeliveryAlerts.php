<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email;

use Paxofi\Core\Contracts\Logger;
use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailDeliveryStats;
use PaxofiCloud\Application\Contracts\EmailQuota;
use PaxofiCloud\Application\Staff\StaffManagerAlerts;

/**
 * Tells staff managers about a delivery problem before a provider suspends
 * the account (email threat model E-17, M-30 to M-34): a high hard-bounce or
 * complaint rate over the last 24 hours, Brevo's quota running out, or
 * Brevo's remaining credits running low (E-18, M-35 to M-38). At
 * most one alert per problem per source per UTC day, claimed in Redis; if
 * the claim cannot be made, nothing is queued. Codes and counts only.
 * Alerts never change how mail is sent.
 */
final readonly class DeliveryAlerts
{
    public const int WINDOW_HOURS = 24;
    /** The mail worker checks the rates at most this often. */
    public const int CHECK_EVERY_SECONDS = 900;
    public const int HARD_BOUNCE_MIN = 5;
    /** 5 % in basis points. */
    public const int HARD_BOUNCE_BASIS_POINTS = 500;
    public const int COMPLAINT_MIN = 2;
    /** 0.3 % in basis points: the mailbox providers' published ceiling. */
    public const int COMPLAINT_BASIS_POINTS = 30;
    public const array SOURCES = ['brevo', 'postmark', 'resend'];
    public const array PROBLEMS = ['hard_bounces', 'complaints', 'quota_exhausted', 'quota_low'];
    /** The code the Brevo adapter puts on an HTTP 402 refusal. */
    public const string QUOTA_EXHAUSTED = 'quota_exhausted';
    public const string QUOTA_LOW = 'quota_low';
    /** The mail worker reads the remaining credits at most this often (E-18). */
    public const int QUOTA_CHECK_EVERY_SECONDS = 3600;
    /** Brevo's free plan resets each day, so its warning line is lower. */
    public const int QUOTA_LOW_FREE_CREDITS = 100;
    public const int QUOTA_LOW_CREDITS = 1_000;
    private const int CLAIM_SECONDS = 93_600;
    private const string KEY_PREFIX = 'pc:email:alert:';

    public function __construct(
        private EmailDeliveryStats $stats,
        private RedisClient $redis,
        private StaffManagerAlerts $alerts,
        private AuditTrail $audit,
        private Clock $clock,
        private Logger $logger,
        private ?EmailQuota $brevoQuota = null,
    ) {
    }

    /**
     * Warns when Brevo's remaining credits are at or below the line (E-18).
     * Unknown credits raise nothing. Never throws: sending must go on.
     *
     * @return int alerts raised
     */
    public function checkQuota(): int
    {
        if ($this->brevoQuota === null) {
            return 0;
        }
        try {
            $reading = $this->brevoQuota->remaining();
            if ($reading === null || $reading->credits > self::quotaLine($reading->freePlan)) {
                return 0;
            }

            return $this->raise(self::QUOTA_LOW, 'brevo', $reading->credits, 0) ? 1 : 0;
        } catch (\Throwable $e) {
            $this->logger->error('email.delivery_alert_failed', ['stage' => 'quota_low', 'error' => $e::class]);

            return 0;
        }
    }

    public static function quotaLine(bool $freePlan): int
    {
        return $freePlan ? self::QUOTA_LOW_FREE_CREDITS : self::QUOTA_LOW_CREDITS;
    }

    /** @return int alerts raised */
    public function checkRates(): int
    {
        $since = $this->clock->now()->modify('-' . self::WINDOW_HOURS . ' hours');
        try {
            $counts = $this->stats->since($since);
        } catch (\Throwable $e) {
            $this->logger->error('email.delivery_alert_failed', ['stage' => 'stats', 'error' => $e::class]);

            return 0;
        }
        $raised = 0;
        foreach (self::SOURCES as $source) {
            $c = $counts[$source] ?? null;
            if ($c === null) {
                continue;
            }
            if (self::over($c->hardBounced, $c->sent, self::HARD_BOUNCE_MIN, self::HARD_BOUNCE_BASIS_POINTS)
                && $this->raise('hard_bounces', $source, $c->hardBounced, $c->sent)) {
                $raised++;
            }
            if (self::over($c->complained, $c->sent, self::COMPLAINT_MIN, self::COMPLAINT_BASIS_POINTS)
                && $this->raise('complaints', $source, $c->complained, $c->sent)) {
                $raised++;
            }
        }

        return $raised;
    }

    /**
     * Called by the failover sender for every provider failure (E-17 c). Only
     * a quota refusal raises an alert. Never throws: sending must go on.
     */
    public function providerFailed(EmailDeliveryFailed $failure): void
    {
        if ($failure->alertCode !== self::QUOTA_EXHAUSTED) {
            return;
        }
        $source = self::source($failure->provider);
        if ($source === null) {
            return;
        }
        try {
            $this->raise(self::QUOTA_EXHAUSTED, $source, 0, 0);
        } catch (\Throwable $e) {
            $this->logger->error('email.delivery_alert_failed', ['stage' => 'quota', 'error' => $e::class]);
        }
    }

    /** At least $min affected and at least $basisPoints / 10,000 of the messages. */
    public static function over(int $affected, int $sent, int $min, int $basisPoints): bool
    {
        if ($affected < $min) {
            return false;
        }

        return $affected * 10_000 >= max($sent, $affected) * $basisPoints;
    }

    /** The report source a sender name belongs to: Brevo's API and relay are one account. */
    public static function source(string $provider): ?string
    {
        return match ($provider) {
            'brevo', 'brevo-smtp' => 'brevo',
            'postmark' => 'postmark',
            'resend' => 'resend',
            default => null,
        };
    }

    private function raise(string $problem, string $source, int $affected, int $sent): bool
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        try {
            $claimed = $this->redis->setIfAbsentEx(self::KEY_PREFIX . $problem . ':' . $source . ':' . $now->format('Ymd'), self::CLAIM_SECONDS, '1');
        } catch (\Throwable $e) {
            // M-32: without the once-a-day claim nothing is queued.
            $this->logger->error('email.delivery_alert_failed', ['stage' => 'claim', 'problem' => $problem, 'source' => $source, 'error' => $e::class]);

            return false;
        }
        if (!$claimed) {
            return false;
        }
        $details = [
            'problem' => $problem,
            'source' => $source,
            'affected' => $affected,
            'sent' => $sent,
            'window_hours' => self::WINDOW_HOURS,
        ];
        $this->logger->warning('email.delivery_alert', $details);
        try {
            $this->audit->record(AuditEventType::EMAIL_DELIVERY_ALERT, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), details: $details);
        } catch (\Throwable $e) {
            $this->logger->error('email.delivery_alert_failed', ['stage' => 'audit', 'error' => $e::class]);
        }
        $this->alerts->send(EmailTemplates::EMAIL_DELIVERY_PROBLEM, [
            'problem' => $problem,
            'source' => $source,
            'affected' => (string) $affected,
            'sent' => (string) $sent,
            'time' => $now->format('Y-m-d\TH:i:s\Z'),
        ]);

        return true;
    }
}
