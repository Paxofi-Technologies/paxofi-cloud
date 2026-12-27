<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/** The notices behind the customer's bell (THREAT-MODEL-NOTIFICATIONS.md NB-4, NB-5). Every read and change names the identity. */
interface CustomerNoticeStore
{
    /** For the active identity with this email address (its hash); when there is none, nothing is written. */
    public function add(string $emailLookup, string $area, string $title, \DateTimeImmutable $now): void;

    /**
     * Newest first.
     *
     * @return list<array{id: string, area: string, title: string, created_at: \DateTimeImmutable, read: bool}>
     */
    public function recent(string $identityId, \DateTimeImmutable $since, int $limit): array;

    public function unread(string $identityId, \DateTimeImmutable $since): int;

    /** Marks this notice, or it and everything older, as read. False when this identity has no such notice. */
    public function read(string $identityId, string $id, bool $older, \DateTimeImmutable $now): bool;
}
