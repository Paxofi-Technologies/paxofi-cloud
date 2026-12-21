<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Sync;

/** The daily sync's reads and writes (PV-303, PV-304). */
interface DomainSyncStore
{
    /**
     * Domains due a read, read longest ago first (never-read first): not read
     * since $readBefore, or, once gone, not since $goneReadBefore. Domains that
     * have left us by transfer, or whose expiry is before $expiredBefore, are
     * not read.
     *
     * @param list<string> $keys the reader keys (SyncDomain::readerKey) that can be read
     * @return list<SyncDomain>
     */
    public function due(array $keys, \DateTimeImmutable $readBefore, \DateTimeImmutable $goneReadBefore, \DateTimeImmutable $expiredBefore, int $limit): array;

    /** Keeps the newest read for the domain, replacing the one before. */
    public function save(RegistryRead $read): void;
}
