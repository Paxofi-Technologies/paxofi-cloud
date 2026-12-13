<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Monitoring;

use Paxofi\Core\Contracts\Logger;
use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\ServiceCallLog;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/**
 * Emails staff when a monitored service turns Down, and once more when it
 * answers again (THREAT-MODEL-SERVICE-STATUS.md SS-9 to SS-13). Runs in the
 * provider worker, at most once a minute, off the call path. One alert per
 * outage (an "episode"), a 6-hour cooldown per service and 10 alerts an hour
 * in all. Best effort: it never throws and never changes the status data.
 *
 * Not readonly: it remembers when it last ran, so the worker loop does not
 * read Redis every second.
 */
final class ServiceDownAlerts
{
    public const int CHECK_EVERY_SECONDS = 60;
    public const int COOLDOWN_SECONDS = 21_600;
    public const int EPISODE_SECONDS = 604_800;
    public const int HOURLY_CAP = 10;
    public const string DOWN = 'down';
    public const string RECOVERED = 'recovered';
    private const string KEY_PREFIX = 'pc:svcalert:';
    private const string LIMIT_KEY = 'service-down-alerts';
    /** The format EmailTemplates reads times in. */
    private const string TIME_FORMAT = 'Y-m-d\TH:i:s\Z';

    private ?int $lastRun = null;

    public function __construct(
        private readonly ServiceCallLog $log,
        private readonly StaffDirectory $staff,
        private readonly EmailOutbox $outbox,
        private readonly RedisClient $redis,
        private readonly RateLimiter $limiter,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    /** @return int alerts sent by this call (0 when it is not yet due) */
    public function checkIfDue(): int
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->lastRun !== null && $now - $this->lastRun < self::CHECK_EVERY_SECONDS) {
            return 0;
        }
        $this->lastRun = $now;

        return $this->check();
    }

    /** @return int alerts sent */
    public function check(): int
    {
        $sent = 0;
        foreach (MonitoredService::cases() as $service) {
            try {
                if ($this->checkService($service)) {
                    ++$sent;
                }
            } catch (\Throwable $e) {
                // SS-13: one service's failure never stops the others, or the worker.
                $this->logger->error('service_status.alert_failed', ['service' => $service->value, 'error' => $e::class]);
            }
        }

        return $sent;
    }

    public static function episodeKey(MonitoredService $service): string
    {
        return self::KEY_PREFIX . 'episode:' . $service->value;
    }

    private function checkService(MonitoredService $service): bool
    {
        $at = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $now = $at->getTimestamp();
        $summary = $this->log->summary($service, $at);
        $status = $summary->status($now);
        $episode = self::episodeKey($service);

        if ($status === 'down') {
            if ($this->redis->exists($episode)) {
                return false; // SS-10: already told about this outage
            }
            // Only the call that opens the episode may send; another worker may have opened it meanwhile.
            if (!$this->redis->setIfAbsentEx($episode, self::EPISODE_SECONDS, 'q:' . $now)) {
                return false;
            }
            if (!$this->redis->setIfAbsentEx(self::KEY_PREFIX . 'cooldown:' . $service->value, self::COOLDOWN_SECONDS, (string) $now)
                || !$this->withinCap($service, self::DOWN)) {
                return false; // quiet episode: no down alert, so no recovery note either
            }
            $this->redis->setEx($episode, self::EPISODE_SECONDS, 'a:' . $now);
            // Down means the last 3+ calls were outages, so the last failure is one of them.
            $outcome = $summary->lastFailOutcome ?? CallOutcome::NoResponse;
            $members = $this->send(EmailTemplates::SERVICE_DOWN, [
                'service' => $service->value,
                'outcome' => $outcome->value,
                'code' => (string) max(0, $summary->lastFailCode),
                'failures' => (string) max(3, $summary->outagesInRow),
                'time' => $at->format(self::TIME_FORMAT),
            ]);
            $this->record($service, self::DOWN, $summary->outagesInRow, $members);

            return true;
        }

        $recovered = $summary->outagesInRow === 0 && $summary->lastOutcome?->isSuccess() === true;
        if (!$recovered && $status !== 'idle') {
            return false; // still failing in some other way: keep the episode open
        }
        $value = $this->redis->get($episode);
        if ($value === null) {
            return false;
        }
        $this->redis->delete($episode);
        if (!$recovered || preg_match('/^a:(\d{1,12})$/', $value, $m) !== 1) {
            return false; // ended without a success, or staff were never told it was down
        }
        if (!$this->redis->setIfAbsentEx(self::KEY_PREFIX . 'recovered:' . $service->value . ':' . $m[1], self::EPISODE_SECONDS, '1')
            || !$this->withinCap($service, self::RECOVERED)) {
            return false;
        }
        $members = $this->send(EmailTemplates::SERVICE_RECOVERED, [
            'service' => $service->value,
            'since' => (new \DateTimeImmutable('@' . $m[1]))->format(self::TIME_FORMAT),
            'time' => $at->format(self::TIME_FORMAT),
        ]);
        $this->record($service, self::RECOVERED, 0, $members);

        return true;
    }

    private function withinCap(MonitoredService $service, string $kind): bool
    {
        if ($this->limiter->hit(self::LIMIT_KEY, self::HOURLY_CAP, 3_600) === 0) {
            return true;
        }
        $this->logger->warning('service_status.alert_suppressed', ['service' => $service->value, 'kind' => $kind]);

        return false;
    }

    /**
     * SS-12: active Provisioning Operators and staff managers.
     *
     * @param array<string, string> $parameters
     */
    private function send(string $template, array $parameters): int
    {
        $roles = array_values(array_filter(
            StaffRole::cases(),
            static fn (StaffRole $r): bool => in_array(Permission::ProvisioningJobManage, $r->permissions(), true)
                || in_array(Permission::StaffManage, $r->permissions(), true),
        ));
        $sent = 0;
        foreach ($this->staff->activeHoldersOf($roles) as $member) {
            try {
                $this->outbox->enqueue(new EmailAddress($member['email']), $template, ['name' => $member['full_name']] + $parameters);
                ++$sent;
            } catch (\Throwable $e) {
                $this->logger->error('service_status.alert_failed', ['template' => $template, 'error' => $e::class]);
            }
        }

        return $sent;
    }

    /** SS-13: log and audit, keys and counts only. */
    private function record(MonitoredService $service, string $kind, int $failures, int $members): void
    {
        $details = ['service' => $service->value, 'kind' => $kind, 'outages_in_row' => $failures, 'members' => $members];
        $this->logger->warning('service_status.alert', $details);
        try {
            $this->audit->record(AuditEventType::SERVICE_STATUS_ALERT, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), details: $details);
        } catch (\Throwable $e) {
            $this->logger->error('service_status.alert_failed', ['stage' => 'audit', 'error' => $e::class]);
        }
    }
}
