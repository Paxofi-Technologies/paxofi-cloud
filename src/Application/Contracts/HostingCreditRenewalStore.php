<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\HostingCreditCandidate;

/** "Renew from account credit" for hosting (THREAT-MODEL-HOSTING.md HO-46, HO-74). A choice counts only for the account that made it. */
interface HostingCreditRenewalStore
{
    /**
     * The account's services that are not over.
     *
     * @return array<string, array{enabled: bool, renews: bool, last_outcome: ?string}> by service ID; the outcome is of the present paid period
     */
    public function forAccount(string $accountId): array;

    public function record(string $serviceId, string $accountId, string $actorId, bool $enabled, string $termsVersion, \DateTimeImmutable $at): void;

    /**
     * Unpaid renewal invoices from 7 days before the period ends, where it is on, no payment is under
     * way, staff have not stopped the service and nothing was tried today.
     *
     * @return list<HostingCreditCandidate>
     */
    public function due(\DateTimeImmutable $now, int $limit): array;

    /** @return string|null the run's ID, or null when another worker has today's try */
    public function claim(HostingCreditCandidate $candidate, \DateTimeImmutable $now): ?string;

    /** @param (\Closure(): void)|null $email queued in the same transaction */
    public function finish(string $runId, string $outcome, \DateTimeImmutable $now, ?\Closure $email): void;

    /** Whether another try for this paid period ended the same way. */
    public function hadOutcome(string $serviceId, \DateTimeImmutable $termEnd, string $outcome, string $exceptRunId): bool;
}
