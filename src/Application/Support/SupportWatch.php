<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Support;

use Paxofi\Core\Contracts\Logger;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\Clock;

/** Run by the mail worker: tells staff about missed targets (THREAT-MODEL-SUPPORT.md SU-8) and deletes old tickets (SU-12). */
final readonly class SupportWatch
{
    public const int CHECK_EVERY_SECONDS = 300;
    public const string KEPT = '-3 years';
    private const int BATCH = 50;
    private const int MAX_BATCHES = 40;

    public function __construct(
        private SupportTicketStore $tickets,
        private StaffSupportStore $store,
        private SupportEmails $emails,
        private TransactionManager $transactions,
        private Clock $clock,
        private Logger $logger,
    ) {
    }

    /** @return int how many tickets staff were told about */
    public function checkTargets(): int
    {
        $told = 0;
        foreach ($this->store->overdue($this->clock->now(), self::BATCH) as $id) {
            /** @var int $people */
            $people = $this->transactions->transaction(function () use ($id): int {
                $ticket = $this->tickets->lock(null, $id);
                $now = $this->clock->now();
                // Another worker or an answer may have come first.
                if ($ticket === null || $ticket->alertedAt !== null || !$ticket->overdue($now)) {
                    return 0;
                }
                $this->tickets->save($ticket->alerted($now));

                return $this->emails->toStaff($ticket, 'overdue');
            });
            $told += $people > 0 ? 1 : 0;
        }
        if ($told > 0) {
            $this->logger->warning('support.targets_missed', ['tickets' => $told]);
        }

        return $told;
    }

    /** @return int how many tickets were deleted */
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
            $this->logger->info('support.retention', ['deleted' => $deleted]);
        }

        return $deleted;
    }
}
