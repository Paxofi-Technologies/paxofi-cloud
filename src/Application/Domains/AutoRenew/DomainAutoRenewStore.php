<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\AutoRenew;

/** Auto-renew choices and runs (THREAT-MODEL-PROVISIONING.md §4.29). */
interface DomainAutoRenewStore
{
    /** PV-235: the newest choice for the domain, or null when it was never turned on. */
    public function current(string $domainId): ?AutoRenewChoice;

    /** PV-235: appends a choice; rows are never changed or deleted. */
    public function record(string $id, string $domainId, string $accountId, string $actorId, bool $enabled, string $termsVersion, \DateTimeImmutable $at): void;

    /**
     * PV-243: the status of each of the account's domains named; domains of
     * another account are left out.
     *
     * @param list<string> $domainIds
     * @return array<string, AutoRenewStatus> by domain id
     */
    public function statuses(string $accountId, array $domainIds): array;

    /**
     * PV-237: domains whose newest choice is on and whose current expiry is
     * within `$withinDays`, still in their grace period at most, with no
     * renewal order for this term pending payment or under way, and with no
     * run yet today for this term; soonest expiry first.
     *
     * @return list<AutoRenewCandidate>
     */
    public function due(\DateTimeImmutable $now, int $withinDays, int $limit): array;

    /** PV-237: claims today's run for the domain and term; null when it is already claimed. */
    public function claim(string $domainId, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now): ?string;

    /**
     * Finishes a claimed run once with its outcome and, in the same
     * transaction, runs `$email` (which queues the outbox row) when given.
     *
     * @param (\Closure(): void)|null $email
     */
    public function finish(string $runId, string $outcome, ?string $orderId, \DateTimeImmutable $now, ?\Closure $email): void;

    /** PV-241, PV-238: whether an earlier run for this domain and term already finished with the outcome (once-per-term emails). */
    public function hadOutcome(string $domainId, \DateTimeImmutable $expiresAt, string $outcome, string $exceptRunId): bool;
}
