<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

use PaxofiCloud\Domain\Provisioning\JobState;

/** Lock requests and transfers out (PV-275 to PV-282). */
interface DomainLockStore
{
    /** The account's own domain that has not left us, or null. */
    public function state(string $accountId, string $domainId, \DateTimeImmutable $now): ?DomainLockState;

    /**
     * Writes the request after checking, under the lock of the domain's order,
     * that the domain is in the account, has not left and is not past grace,
     * has no open request of the same family, the lock is not already in that
     * state, and the daily limit for the kind.
     *
     * @param list<string> $available "registrar:simulated|real" keys with lock calls here (PV-284)
     */
    public function add(NewLockRequest $request, array $available, int $limit, int $windowSeconds): LockRequestResult;

    /** The first active owner of the account, by identity id. */
    public function ownerOf(string $accountId): ?string;

    /** @return list<ReclaimedLockRequest> */
    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array;

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedLockRequest;

    /** Records the outcome only while the lease is still ours; false when it was lost. */
    public function finish(ClaimedLockRequest $request, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool;

    /**
     * PV-280: domains at a registrar with a lock call here that have never had a lock or unlock request.
     *
     * @param list<string> $available "registrar:simulated|real" keys
     * @return list<WatchedDomain>
     */
    public function neverLocked(array $available, int $limit): array;

    /**
     * PV-281: domains whose latest succeeded lock request is an unlock, not left,
     * not checked since $checkedBefore.
     *
     * @return list<WatchedDomain>
     */
    public function unlockedDue(\DateTimeImmutable $checkedBefore, int $limit): array;

    /** PV-280: queues a lock with no person as requester, unless a lock or unlock request is open. */
    public function queueLock(string $domainId, string $accountId, \DateTimeImmutable $now): bool;

    /** PV-281: records the check, and the start or departure; returns true only when this call changed the start or departure. */
    public function checked(string $domainId, string $accountId, string $status, \DateTimeImmutable $now): bool;
}
