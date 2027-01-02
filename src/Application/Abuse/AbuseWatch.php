<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Abuse;

use Paxofi\Core\Contracts\Logger;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\Clock;

/** Run by the mail worker: tells staff about missed targets (THREAT-MODEL-ABUSE-REPORTS.md AB-10) and deletes old reports (AB-15). */
final readonly class AbuseWatch
{
    public const string KEPT = '-3 years';
    private const int BATCH = 50;
    private const int MAX_BATCHES = 40;

    public function __construct(private AbuseReportStore $store, private AbuseEmails $emails, private TransactionManager $transactions, private Clock $clock, private Logger $logger)
    {
    }

    /** @return int how many reports staff were told about */
    public function checkTargets(): int
    {
        /** @var int $missed */
        $missed = $this->transactions->transaction(function (): int {
            $missed = $this->store->markMissed($this->clock->now());
            if ($missed > 0) {
                $this->emails->missed($missed);
            }

            return $missed;
        });
        if ($missed > 0) {
            $this->logger->warning('abuse.targets_missed', ['reports' => $missed]);
        }

        return $missed;
    }

    /** @return int how many reports were deleted */
    public function deleteOld(): int
    {
        $cutoff = $this->clock->now()->modify(self::KEPT);
        $deleted = 0;
        for ($i = 0; $i < self::MAX_BATCHES; ++$i) {
            $batch = $this->store->deleteClosedBefore($cutoff, self::BATCH);
            $deleted += $batch;
            if ($batch < self::BATCH) {
                break;
            }
        }
        if ($deleted > 0) {
            $this->logger->info('abuse.retention', ['deleted' => $deleted]);
        }

        return $deleted;
    }
}
