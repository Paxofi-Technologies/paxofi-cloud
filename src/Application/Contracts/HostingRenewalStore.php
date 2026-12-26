<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\HostingRenewal;
use PaxofiCloud\Application\Hosting\HostingRenewalDue;
use PaxofiCloud\Application\Hosting\UnpaidHostingRenewal;

/** Renewals of hosting services (THREAT-MODEL-HOSTING.md HO-44 to HO-49, HO-57). */
interface HostingRenewalStore
{
    /**
     * Services whose paid period ends within 14 days, or ended less than 30
     * days ago, with no invoice for the next one and no plan change waiting
     * for payment or being applied; soonest first.
     *
     * @return list<HostingRenewalDue>
     */
    public function due(\DateTimeImmutable $now, int $limit, ?string $serviceId = null): array;

    /** Takes the only place for this service and term; one whose order ended unpaid makes room. Null when it is taken. */
    public function reserve(string $serviceId, \DateTimeImmutable $termStart, \DateTimeImmutable $now): ?string;

    /** From making to invoiced, once. */
    public function invoiced(string $renewalId, string $orderId, int $lineNo, int $priceMinor): bool;

    /** The renewal the service is waiting for now: being made, or with an invoice that can still be paid. */
    public function open(string $serviceId): ?HostingRenewal;

    public function forLine(string $orderId, int $lineNo): ?HostingRenewal;

    /** Gives the service its next term, once, with the time it was suspended for this invoice; closes that reason. Its end, or null when the service no longer ends where the renewal starts. */
    public function book(HostingRenewal $renewal, \DateTimeImmutable $now): ?\DateTimeImmutable;

    /**
     * HO-57: takes back every term that was refunded in full before it started.
     *
     * @return list<HostingRenewal>
     */
    public function takeBackRefunded(): array;

    /**
     * Unpaid renewals, with no payment under way, whose latest stage has not been sent.
     *
     * @return list<UnpaidHostingRenewal>
     */
    public function toRemind(\DateTimeImmutable $now, int $limit): array;

    /**
     * Records the stage and queues the email in one transaction. False when it was already sent.
     *
     * @param (\Closure(): void)|null $email
     */
    public function reminded(string $renewalId, string $stage, \DateTimeImmutable $now, ?\Closure $email): bool;
}
