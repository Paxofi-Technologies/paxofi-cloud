<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

use PaxofiCloud\Domain\Provisioning\JobState;

/** Registered domains and their privacy change requests (PV-114, PV-116 to PV-118, PV-122). */
interface DomainPrivacyStore
{
    /**
     * The account's domains, newest registration first (PV-114: scoped in SQL).
     *
     * @return list<OwnedDomain>
     */
    public function forAccount(string $accountId, int $limit, int $offset): array;

    /**
     * One domain; `accountId` null only for staff. Another account's domain is null, like an unknown id.
     * Reads the database, so a second call after a write can differ.
     *
     * @phpstan-impure
     */
    public function find(?string $accountId, string $domainId): ?OwnedDomain;

    /** @return list<OwnedDomain> the domains registered from one order (staff order page, PV-123) */
    public function forOrder(string $orderId): array;

    /**
     * Writes the request after checking, under the domain's row lock, that the
     * domain exists (in the account, when given), can be changed, has no open
     * change, and does not already have that privacy; and, for customers, the
     * daily limit (PV-117).
     */
    public function add(NewPrivacyChange $change, int $customerLimit, int $windowSeconds): PrivacyRequestResult;

    /** @return list<ReclaimedPrivacyChange> */
    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array;

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedPrivacyChange;

    /** Records the outcome only while the lease is still ours; false when it was lost. */
    public function finish(ClaimedPrivacyChange $change, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool;
}
