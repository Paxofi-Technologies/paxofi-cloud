<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Monitoring;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\ServiceCallLog;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The Service status page (THREAT-MODEL-SERVICE-STATUS.md SS-5 to SS-7):
 * what real calls saw per service, and the shared Check now run. Needs
 * `reports.view`. Only one run at a time, at most one start a minute and
 * 5 an hour per staff member; every request is audited, refusals too.
 */
final readonly class ServiceStatus
{
    public const string RUN = 'pc:svccheck:run';
    public const string LOCK = 'pc:svccheck:lock';
    public const int RUN_TTL = 86_400;
    public const int MIN_GAP_SECONDS = 60;
    /** A run still unfinished after this long is abandoned, and a new one may start. */
    public const int STALE_SECONDS = 600;
    public const int PER_HOUR = 5;

    public function __construct(
        private StaffAuthorizer $authorizer,
        private ServiceCallLog $log,
        private RedisClient $redis,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
    }

    /**
     * @return array{services: list<array<string, mixed>>, check: array<string, mixed>|null}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::ReportsView, $client);
        $now = $this->clock->now();
        $services = [];
        foreach (MonitoredService::cases() as $service) {
            $s = $this->log->summary($service, $now);
            $services[] = [
                'key' => $service->value,
                'label' => $service->label(),
                'group' => $service->group(),
                'status' => $s->status($now->getTimestamp()),
                'last_at' => self::time($s->lastAt),
                'last_outcome' => $s->lastOutcome?->value,
                'last_code' => $s->lastCode,
                'last_ms' => $s->lastMs,
                'last_ok_at' => self::time($s->lastOkAt),
                'last_fail_at' => self::time($s->lastFailAt),
                'last_fail_outcome' => $s->lastFailOutcome?->value,
                'last_fail_code' => $s->lastFailCode,
                'outages_in_row' => $s->outagesInRow,
                'day' => self::day($s),
            ];
        }

        return ['services' => $services, 'check' => self::publicRun(self::run($this->redis), $now->getTimestamp())];
    }

    /**
     * @return array<string, mixed> the new run, as the overview shows it
     * @throws ServiceCheckRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function requestCheck(string $staffId, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::ReportsView, $client);
        $now = $this->clock->now()->getTimestamp();
        try {
            $run = self::run($this->redis);
            if ($run !== null && $run['pending'] !== [] && $now - $run['started'] < self::STALE_SECONDS) {
                throw new ServiceCheckRefused(ServiceCheckRefused::RUNNING);
            }
            $tooSoon = static fn (): ServiceCheckRefused => new ServiceCheckRefused(ServiceCheckRefused::TOO_SOON, max(1, self::MIN_GAP_SECONDS - ($run !== null ? $now - $run['started'] : 0)));
            // Checked before the hourly limit, so a too-early click does not use up an allowance.
            if ($this->redis->exists(self::LOCK)) {
                throw $tooSoon();
            }
            $retry = $this->limiter->hit('staff:service_check:' . $staffId, self::PER_HOUR, 3_600);
            if ($retry > 0) {
                throw new ServiceCheckRefused(ServiceCheckRefused::THROTTLED, $retry);
            }
            if (!$this->redis->setIfAbsentEx(self::LOCK, self::MIN_GAP_SECONDS, (string) $now)) {
                throw $tooSoon();
            }
        } catch (ServiceCheckRefused $e) {
            $this->audit->record(AuditEventType::SERVICE_STATUS_CHECK_REQUESTED, AuditEvent::FAILURE, $client, details: ['actor' => $staffId, 'reason' => $e->reason]);
            throw $e;
        }
        $run = [
            'id' => bin2hex(random_bytes(8)),
            'started' => $now,
            'pending' => array_column(MonitoredService::overHttps(), 'value'),
            'results' => [],
        ];
        $this->redis->setEx(self::RUN, self::RUN_TTL, json_encode($run, JSON_THROW_ON_ERROR));
        $this->audit->record(AuditEventType::SERVICE_STATUS_CHECK_REQUESTED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId]);

        return self::publicRun($run, $now) ?? [];
    }

    /**
     * The current run, validated field by field (SS-6).
     *
     * @return array{id: string, started: int, pending: list<string>, results: array<string, array{reachable: bool, reason: ?string, ms: int, at: int}>}|null
     * @phpstan-impure reads Redis
     */
    public static function run(RedisClient $redis): ?array
    {
        $raw = $redis->get(self::RUN);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !is_string($data['id'] ?? null) || preg_match('/^[a-f0-9]{16}$/', $data['id']) !== 1 || !is_int($data['started'] ?? null)) {
            return null;
        }
        $pending = [];
        foreach (is_array($data['pending'] ?? null) ? $data['pending'] : [] as $key) {
            if (is_string($key) && MonitoredService::tryFrom($key) !== null && !in_array($key, $pending, true)) {
                $pending[] = $key;
            }
        }
        $results = [];
        foreach (is_array($data['results'] ?? null) ? $data['results'] : [] as $key => $r) {
            $reason = is_array($r) ? ($r['reason'] ?? null) : null;
            if (!is_string($key) || MonitoredService::tryFrom($key) === null || !is_array($r) || !is_bool($r['reachable'] ?? null)
                || !is_int($r['ms'] ?? null) || !is_int($r['at'] ?? null) || ($reason !== null && !in_array($reason, ReachResult::REASONS, true))) {
                continue;
            }
            $results[$key] = ['reachable' => $r['reachable'], 'reason' => $reason, 'ms' => max(0, $r['ms']), 'at' => $r['at']];
        }

        return ['id' => $data['id'], 'started' => $data['started'], 'pending' => $pending, 'results' => $results];
    }

    /**
     * @param array{id: string, started: int, pending: list<string>, results: array<string, array{reachable: bool, reason: ?string, ms: int, at: int}>}|null $run
     * @return array<string, mixed>|null
     */
    private static function publicRun(?array $run, int $now): ?array
    {
        if ($run === null) {
            return null;
        }
        $results = [];
        foreach ($run['results'] as $key => $r) {
            $results[$key] = ['reachable' => $r['reachable'], 'reason' => $r['reason'], 'ms' => $r['ms'], 'at' => self::time($r['at'])];
        }

        return [
            'started_at' => self::time($run['started']),
            'finished' => $run['pending'] === [],
            'abandoned' => $run['pending'] !== [] && $now - $run['started'] >= self::STALE_SECONDS,
            'remaining' => count($run['pending']),
            'results' => $results,
        ];
    }

    /** @return array<string, int> calls per outcome over the last 24 hours, every outcome present */
    private static function day(ServiceCallSummary $s): array
    {
        $day = [];
        foreach (CallOutcome::cases() as $outcome) {
            $day[$outcome->value] = $s->day[$outcome->value] ?? 0;
        }

        return $day;
    }

    private static function time(?int $unix): ?string
    {
        return $unix === null ? null : (new \DateTimeImmutable('@' . $unix))->format(\DATE_ATOM);
    }
}
