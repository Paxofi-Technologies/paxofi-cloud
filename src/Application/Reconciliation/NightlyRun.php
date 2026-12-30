<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Domain\Reconciliation\Area;
use PaxofiCloud\Domain\Reconciliation\Source;

/** When a source is compared, and what is written down about it (THREAT-MODEL-RECONCILIATION.md RC-8, RC-11, RC-12). */
final class NightlyRun
{
    /** 02:00 in Lagos. */
    public const int HOUR_UTC = 1;
    public const int RETRY_SECONDS = 3600;
    private const int LOOK_EVERY_SECONDS = 60;

    /** @var array<string, \DateTimeImmutable> area => last look */
    private array $looked = [];

    public function __construct(
        private readonly ReconciliationStore $store,
        private readonly ReconciliationAlerts $alerts,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    /** At most once a minute, because the workers ask every second. */
    public function looks(Area $area): bool
    {
        $now = $this->clock->now();
        $last = $this->looked[$area->value] ?? null;
        if ($last !== null && $now->getTimestamp() - $last->getTimestamp() < self::LOOK_EVERY_SECONDS) {
            return false;
        }
        $this->looked[$area->value] = $now;

        return true;
    }

    /**
     * @param list<Source> $sources all of the area
     * @return Source|null one that is due
     */
    public function due(Area $area, array $sources): ?Source
    {
        $this->store->setSources($area, $sources);
        $rows = array_column($this->store->sources(), null, 'source');
        $now = $this->clock->now();
        $night = $now->setTimezone(new \DateTimeZone('UTC'))->setTime(self::HOUR_UTC, 0);
        if ($night > $now) {
            $night = $night->modify('-1 day');
        }
        foreach ($sources as $source) {
            $row = $rows[$source->id] ?? null;
            $tried = $row['tried_at'] ?? null;
            $completed = $row['completed_at'] ?? null;
            if ($tried === null || ($row['requested_at'] ?? null) !== null
                || (($completed === null || $completed < $night) && $now->getTimestamp() - $tried->getTimestamp() >= self::RETRY_SECONDS)) {
                return $source;
            }
        }

        return null;
    }

    public function failed(Source $source, string $code): void
    {
        $this->store->failed($source, $code, $this->clock->now());
        $this->logger->warning('reconciliation.not_checked', ['source' => $source->id, 'code' => $code]);
        $this->record($source, AuditEvent::FAILURE, ['reason' => $code]);
    }

    public function completed(Source $source, Comparison $comparison, \DateTimeImmutable $startedAt): void
    {
        $now = $this->clock->now();
        $this->store->completed($source, $comparison, $startedAt, $now);
        $this->record($source, AuditEvent::SUCCESS, ['compared' => $comparison->compared, 'differences' => count($comparison->differences)]);
        $this->alerts->tell($source, $this->store->tell($source, $now));
    }

    /** @param array<string, string|int> $details */
    private function record(Source $source, string $outcome, array $details): void
    {
        $this->audit->record(AuditEventType::RECONCILIATION_COMPARED, $outcome, ClientContext::ip('0.0.0.0'), details: ['source' => strtr($source->id, ':', '.')] + $details);
    }
}
