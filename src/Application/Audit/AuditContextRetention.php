<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Audit;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\AuditContextStore;
use PaxofiCloud\Application\Contracts\Clock;

/**
 * Deletes audit request context (IP, location, user agent) once it is older
 * than the retention period (identity threat model T-51, §6.14). The period
 * is a constant on purpose: no setting can shorten it. Work is done in
 * bounded batches, and what was deleted is logged and audited as counts only.
 */
final readonly class AuditContextRetention
{
    /** Days request context is kept after it was recorded. */
    public const int RETENTION_DAYS = 180;
    /** Batches per run; what is left waits for the next run. */
    public const int MAX_BATCHES = 50;
    /** The UTC hour in which the mail worker runs it (01:00 UTC is 02:00 WAT). */
    public const int RUN_HOUR_UTC = 1;

    public function __construct(
        private AuditContextStore $store,
        private AuditTrail $audit,
        private Clock $clock,
        private Logger $logger,
    ) {
    }

    /** True during the daily run hour; the mail worker calls run() at most once per process when this holds. */
    public function isDue(): bool
    {
        return (int) $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('G') === self::RUN_HOUR_UTC;
    }

    public function run(): ContextPurgeRun
    {
        $cutoff = $this->clock->now()->modify('-' . self::RETENTION_DAYS . ' days');
        $rows = 0;
        $batches = 0;
        $complete = true;
        $failed = false;
        try {
            do {
                if ($batches >= self::MAX_BATCHES) {
                    $complete = false;

                    break;
                }
                $deleted = $this->store->deleteContextBefore($cutoff);
                $batches++;
                $rows += $deleted;
            } while ($deleted >= AuditContextStore::BATCH_SIZE);
        } catch (\Throwable $e) {
            $complete = false;
            $failed = true;
            $this->logger->error('audit.context_retention_failed', ['error' => $e::class, 'rows' => $rows]);
        }

        $details = ['rows' => $rows, 'complete' => $complete, 'days' => self::RETENTION_DAYS];
        $this->logger->info('audit.context_retention', $details + ['batches' => $batches]);
        if ($rows > 0) {
            $this->audit->record(
                AuditEventType::AUDIT_CONTEXT_PURGED,
                $failed ? AuditEvent::FAILURE : AuditEvent::SUCCESS,
                ClientContext::ip('0.0.0.0'),
                details: $details,
            );
        }

        return new ContextPurgeRun($rows, $batches, $complete, $failed);
    }
}
