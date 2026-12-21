<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Verification;

/** Registrant verification reminders (THREAT-MODEL-PROVISIONING.md PV-330). */
interface VerificationReminderStore
{
    /**
     * Non-.ng domains started in the last 15 days whose current stage has no
     * reminder yet, oldest first.
     *
     * @return list<UnverifiedDomain>
     */
    public function due(\DateTimeImmutable $now, int $limit): array;

    /**
     * Records the stage once and, in the same transaction, runs $email
     * (which queues the outbox row) when given. Returns false, having done
     * nothing, when the stage was already recorded.
     *
     * @param (\Closure(): void)|null $email
     */
    public function record(UnverifiedDomain $domain, string $stage, \DateTimeImmutable $now, ?\Closure $email): bool;
}
