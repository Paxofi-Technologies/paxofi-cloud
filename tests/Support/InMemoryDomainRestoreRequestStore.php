<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Restore\DomainRestoreRequestStore;

/** PV-230 in memory: one request per domain and expiry, seen through InMemoryDomainPrivacyStore. */
final class InMemoryDomainRestoreRequestStore implements DomainRestoreRequestStore
{
    /** @var array<string, true> domain id and expiry */
    private array $keys = [];

    public function __construct(private readonly InMemoryDomainPrivacyStore $domains)
    {
    }

    public function add(string $id, string $domainId, string $accountId, string $actorId, \DateTimeImmutable $expiresAt, \DateTimeImmutable $requestedAt): bool
    {
        $key = $domainId . '|' . $expiresAt->format('U.u');
        if (isset($this->keys[$key])) {
            return false;
        }
        $this->keys[$key] = true;
        $this->domains->restoreRequests[$domainId] = ['expires' => $expiresAt, 'at' => $requestedAt, 'actor' => $actorId, 'account' => $accountId];

        return true;
    }
}
