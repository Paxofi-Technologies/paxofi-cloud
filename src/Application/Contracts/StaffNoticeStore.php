<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/**
 * The notices behind the staff bell (THREAT-MODEL-NOTIFICATIONS.md NB-9).
 * Every read and change names the staff member and the kinds their current
 * roles may see; with no kinds, nothing is found.
 */
interface StaffNoticeStore
{
    /** For the active staff member with this email address (its hash); when there is none, nothing is written. */
    public function add(string $emailLookup, string $kind, string $title, \DateTimeImmutable $now): void;

    /**
     * Newest first.
     *
     * @param list<string> $kinds
     *
     * @return list<array{id: string, kind: string, title: string, created_at: \DateTimeImmutable, read: bool}>
     */
    public function recent(string $staffId, array $kinds, \DateTimeImmutable $since): array;

    /** @param list<string> $kinds */
    public function unread(string $staffId, array $kinds, \DateTimeImmutable $since): int;

    /**
     * Marks this notice, or it and everything older, as read. False when this member may see no such notice.
     *
     * @param list<string> $kinds
     */
    public function read(string $staffId, array $kinds, string $id, bool $older, \DateTimeImmutable $now): bool;
}
