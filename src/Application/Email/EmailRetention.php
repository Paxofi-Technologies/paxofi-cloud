<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailRetentionStore;

/**
 * Deletes finished outbox rows, and with them their delivery reports, once
 * they are older than the retention period (email threat model E-16,
 * M-25 to M-29). Unsent mail is never touched. The periods are constants on
 * purpose: no setting can shorten them. Work is done in bounded batches, and
 * what was deleted is logged and audited as counts only.
 */
final readonly class EmailRetention
{
    /** Days a sent row (and its delivery reports) is kept after `sent_at`. */
    public const int SENT_DAYS = 90;
    /** Days a dead-lettered row is kept after it was dead-lettered. */
    public const int DEAD_DAYS = 90;
    /** Batches per run; what is left waits for the next run. */
    public const int MAX_BATCHES = 40;
    /** The UTC hour in which the mail worker runs it (01:00 UTC is 02:00 WAT). */
    public const int RUN_HOUR_UTC = 1;

    public function __construct(
        private EmailRetentionStore $store,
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

    public function run(): RetentionRun
    {
        $now = $this->clock->now();
        $sentCutoff = $now->modify('-' . self::SENT_DAYS . ' days');
        $deadCutoff = $now->modify('-' . self::DEAD_DAYS . ' days');

        $sent = 0;
        $dead = 0;
        $notices = 0;
        $events = 0;
        $batches = 0;
        $complete = true;
        $failed = false;
        try {
            foreach ([
                'sent' => fn (): RetentionBatch => $this->store->deleteSentBefore($sentCutoff),
                'dead' => fn (): RetentionBatch => $this->store->deleteDeadBefore($deadCutoff),
                'notices' => fn (): RetentionBatch => $this->store->deleteNoticesBefore($sentCutoff),
            ] as $kind => $next) {
                do {
                    if ($batches >= self::MAX_BATCHES) {
                        $complete = false;

                        break 2;
                    }
                    $batch = $next();
                    $batches++;
                    $events += $batch->events;
                    if ($kind === 'sent') {
                        $sent += $batch->rows;
                    } elseif ($kind === 'notices') {
                        $notices += $batch->rows;
                    } else {
                        $dead += $batch->rows;
                    }
                } while ($batch->rows >= EmailRetentionStore::BATCH_SIZE);
            }
        } catch (\Throwable $e) {
            $complete = false;
            $failed = true;
            $this->logger->error('email.retention_failed', ['error' => $e::class, 'sent' => $sent, 'dead' => $dead, 'events' => $events]);
        }

        $run = new RetentionRun($sent, $dead, $events, $complete, $failed);
        $details = [
            'sent' => $sent,
            'dead' => $dead,
            'events' => $events,
            'notices' => $notices,
            'complete' => $complete,
            'sent_days' => self::SENT_DAYS,
            'dead_days' => self::DEAD_DAYS,
        ];
        $this->logger->info('email.retention', $details + ['batches' => $batches]);
        if ($run->deleted() + $notices > 0) {
            $this->audit->record(
                AuditEventType::EMAIL_RETENTION_PURGED,
                $failed ? AuditEvent::FAILURE : AuditEvent::SUCCESS,
                ClientContext::ip('0.0.0.0'),
                details: $details,
            );
        }

        return $run;
    }
}
