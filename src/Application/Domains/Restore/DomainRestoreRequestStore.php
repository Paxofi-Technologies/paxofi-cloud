<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Restore;

/** Restore requests (THREAT-MODEL-PROVISIONING.md PV-230): written once, one per domain and expiry. */
interface DomainRestoreRequestStore
{
    /** False when a request for this domain and expiry already exists. */
    public function add(string $id, string $domainId, string $accountId, string $actorId, \DateTimeImmutable $expiresAt, \DateTimeImmutable $requestedAt): bool;
}
