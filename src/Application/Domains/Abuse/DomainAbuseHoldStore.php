<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Abuse;

/** Abuse holds on registered domains (THREAT-MODEL-PROVISIONING.md PV-336 to PV-340). */
interface DomainAbuseHoldStore
{
    /**
     * Places a hold and stops the domain's waiting customer changes that a
     * hold forbids (unlock, transfer code, name servers, privacy), under the
     * lock of the domain's order.
     */
    public function place(string $domainId, string $category, string $reason, string $staffId, \DateTimeImmutable $now): AbuseHoldResult;

    /** PV-337: records that staff put the hold on at the registrar too. */
    public function recordRegistrarHold(string $domainId, string $staffId, \DateTimeImmutable $now): AbuseHoldResult;

    /** PV-338: lifts the open hold; never by the member who placed it. */
    public function release(string $domainId, string $reason, string $staffId, \DateTimeImmutable $now): AbuseHoldResult;

    public function open(string $domainId): ?AbuseHoldView;
}
