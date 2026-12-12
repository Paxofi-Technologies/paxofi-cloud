<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/**
 * Deletes personal request context from the audit log in small batches
 * (identity threat model T-51, §6.14). Events and their commitments are never
 * touched, so the chain still verifies.
 */
interface AuditContextStore
{
    /** Most rows one call deletes; a smaller result means nothing older is left. */
    public const int BATCH_SIZE = 1000;

    /** Deletes up to BATCH_SIZE context rows recorded before the cutoff, oldest first; returns how many. */
    public function deleteContextBefore(\DateTimeImmutable $cutoff): int;
}
