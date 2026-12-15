<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Expiry;

/** Expiry reminders (THREAT-MODEL-PROVISIONING.md §4.27). */
interface DomainExpiryReminderStore
{
    /**
     * PV-219, PV-220: domains whose current stage has no reminder yet, with no
     * renewal under way, oldest expiry first.
     *
     * @return list<ExpiringDomain>
     */
    public function due(\DateTimeImmutable $now, int $limit): array;

    /**
     * PV-221: records the stage once and, in the same transaction, runs
     * $email (which queues the outbox row) when given. Returns false, having
     * done nothing, when the stage was already recorded.
     *
     * @param (\Closure(): void)|null $email
     */
    public function record(ExpiringDomain $domain, string $stage, \DateTimeImmutable $now, ?\Closure $email): bool;
}
