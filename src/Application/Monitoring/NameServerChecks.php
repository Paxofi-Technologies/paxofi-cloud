<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Monitoring;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\NameServerProbe;
use PaxofiCloud\Application\Contracts\ServiceCallLog;

/**
 * One check of ns1 to ns3 and of the DNS backup (THREAT-MODEL-SERVICE-STATUS.md
 * SS-14, SS-15). The results join the outcomes of real calls, so the status
 * page and the down alerts treat a name server like any other service.
 */
final readonly class NameServerChecks
{
    /** The primary writes the test zone every minute; the rollout check allows the same age. */
    public const int CANARY_MAX_AGE_SECONDS = 300;
    /** Backups run once a night; two hours late is missed. */
    public const int BACKUP_MAX_AGE_SECONDS = 93_600;

    /** @param array<string, string> $addresses IPv4 address by MonitoredService value, empty while there are no servers (SS-16) */
    public function __construct(
        private NameServerProbe $probe,
        private ServiceCallLog $log,
        private Clock $clock,
        private array $addresses,
    ) {
    }

    /** @return int name servers checked */
    public function run(): int
    {
        if ($this->addresses === []) {
            return 0;
        }
        $answers = $this->probe->ask($this->addresses);
        $now = $this->clock->now();
        $checked = 0;
        $freshest = null;
        foreach (array_keys($this->addresses) as $key) {
            $service = MonitoredService::from($key);
            $answer = $answers[$key] ?? null;
            $outcome = match (true) {
                $answer === null => CallOutcome::NoResponse,
                $answer->canaryAt === null => CallOutcome::ServerError,
                abs($now->getTimestamp() - $answer->canaryAt) > self::CANARY_MAX_AGE_SECONDS => CallOutcome::OldData,
                default => CallOutcome::Ok,
            };
            $this->log->record($service, $outcome, 0, $answer->milliseconds ?? 0, $now);
            if ($outcome === CallOutcome::Ok && $answer?->backupAt !== null && ($freshest === null || $answer->canaryAt > $freshest->canaryAt)) {
                $freshest = $answer;
            }
            ++$checked;
        }
        if ($freshest !== null) {
            // Only a server with fresh data can say when the last backup was made.
            $late = $now->getTimestamp() - (int) $freshest->backupAt > self::BACKUP_MAX_AGE_SECONDS;
            $this->log->record(MonitoredService::DnsBackup, $late ? CallOutcome::OldData : CallOutcome::Ok, 0, $freshest->milliseconds, $now);
        }

        return $checked;
    }
}
