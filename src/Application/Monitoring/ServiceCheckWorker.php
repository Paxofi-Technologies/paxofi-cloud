<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Monitoring;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ServiceReachability;

/**
 * The provider worker's side of Check now (THREAT-MODEL-SERVICE-STATUS.md
 * SS-7): up to 3 services a loop, so customer availability checks never
 * wait long. Each service's host is fixed in code (SS-1); a service with no
 * host on this deployment answers `not_set_up`. A result is written only if
 * the run is still the one that was read.
 */
final readonly class ServiceCheckWorker
{
    public const int PER_RUN = 3;

    /** @param array<string, string> $hosts host by MonitoredService value */
    public function __construct(
        private RedisClient $redis,
        private ServiceReachability $reachability,
        private Clock $clock,
        private array $hosts,
    ) {
    }

    /** @return int services checked */
    public function runOnce(): int
    {
        $run = ServiceStatus::run($this->redis);
        if ($run === null || $run['pending'] === [] || $this->clock->now()->getTimestamp() - $run['started'] >= ServiceStatus::STALE_SECONDS) {
            return 0;
        }
        $batch = array_slice($run['pending'], 0, self::PER_RUN);
        foreach ($batch as $key) {
            $host = $this->hosts[$key] ?? null;
            $result = $host === null ? new ReachResult(false, 'not_set_up', 0) : $this->reachability->reach($host);
            $run['results'][$key] = ['reachable' => $result->reachable, 'reason' => $result->reason, 'ms' => $result->milliseconds, 'at' => $this->clock->now()->getTimestamp()];
        }
        $run['pending'] = array_values(array_diff($run['pending'], $batch));
        if ((ServiceStatus::run($this->redis)['id'] ?? null) !== $run['id']) {
            return count($batch); // a new run started meanwhile: leave it alone
        }
        $this->redis->setEx(ServiceStatus::RUN, ServiceStatus::RUN_TTL, json_encode($run, JSON_THROW_ON_ERROR));

        return count($batch);
    }
}
