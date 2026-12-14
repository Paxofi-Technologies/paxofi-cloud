<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\NameServers;

use PaxofiCloud\Domain\Provisioning\JobState;

/** Name server change requests (PV-165, PV-168 to PV-170). Domains themselves are read through DomainPrivacyStore. */
interface DomainNameServerStore
{
    /**
     * Writes the request after checking, under the lock of the domain's order,
     * that the domain is in the account, can be changed and is not past grace,
     * has no open change, does not already have these hosts, and the daily limit.
     */
    public function add(NewNameServerChange $change, int $limit, int $windowSeconds): NameServerRequestResult;

    /** @return list<ReclaimedNameServerChange> */
    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array;

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedNameServerChange;

    /** Records the outcome only while the lease is still ours; false when it was lost. */
    public function finish(ClaimedNameServerChange $change, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool;
}
