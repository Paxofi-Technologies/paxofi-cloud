<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Email\RetentionBatch;

/**
 * Deletes finished outbox rows in small batches (email threat model E-16).
 * Only `sent` and `dead` rows are ever deleted; `pending` and `sending` rows
 * are never selected. Delivery events go with their row (ON DELETE CASCADE).
 */
interface EmailRetentionStore
{
    /** Most rows one call deletes; a smaller result means nothing older is left. */
    public const int BATCH_SIZE = 500;

    /** Sent rows whose `sent_at` is before the cutoff, oldest first. */
    public function deleteSentBefore(\DateTimeImmutable $cutoff): RetentionBatch;

    /** Notices of the customers' and the staff's bell made before the cutoff, oldest first (THREAT-MODEL-NOTIFICATIONS.md NB-8). */
    public function deleteNoticesBefore(\DateTimeImmutable $cutoff): RetentionBatch;

    /** Dead-lettered rows last changed before the cutoff, oldest first. */
    public function deleteDeadBefore(\DateTimeImmutable $cutoff): RetentionBatch;
}
