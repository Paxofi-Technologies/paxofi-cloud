<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

use PaxofiCloud\Domain\Provisioning\JobState;

/** Registrant contact changes (PV-322 to PV-327). */
interface DomainContactStore
{
    /** The account's own domain, if it is still with us; null otherwise. */
    public function state(string $accountId, string $domainId): ?DomainContactState;

    /**
     * Writes the job and its contact after checking, under the lock of the
     * domain's order, that the domain is in the account and still with us,
     * is not on hold, has a confirmed call, has no open change, would really
     * change, and the daily limit.
     */
    public function add(NewContactChange $change, int $limit, int $windowSeconds): ContactChangeRequestResult;

    /** @return list<ReclaimedContactChange> */
    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array;

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedContactChange;

    /** Records the outcome only while the lease is still ours; false when it was lost. */
    public function finish(ClaimedContactChange $change, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool;
}
