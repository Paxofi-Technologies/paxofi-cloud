<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

/** What staff read about a customer's DNS, and the one thing they can do to it (THREAT-MODEL-PROVISIONING.md PV-359 to PV-365). */
interface StaffDnsStore
{
    /** PV-360: the newest domain of exactly this name that has not been transferred away; its id. */
    public function domainNamed(string $name): ?string;

    /** @return array{order_number: ?string, owner_name: ?string, owner_email: ?string} */
    public function holder(string $domainId): array;

    /**
     * PV-361: the newest changes, and any older one still waiting for staff, newest first.
     *
     * @return list<StaffDnsChange>
     */
    public function changes(string $domainId, int $limit): array;

    /**
     * PV-363: puts one change that needs staff back in the queue, checked
     * under the lock of the domain's order. The records are not touched.
     */
    public function resend(string $changeId, \DateTimeImmutable $now): DnsResendResult;
}
