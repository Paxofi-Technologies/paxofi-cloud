<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\HostingDeletion;

/**
 * Ended hosting whose files may be deleted, the approvals of staff and how
 * far each is (THREAT-MODEL-HOSTING.md HO-83 to HO-91). Nothing here calls a
 * server.
 */
interface HostingDeletionStore
{
    public const string DONE = 'done';
    /** One of them is no longer ready: held, coming back, or approved already. */
    public const string CHANGED = 'changed';
    /** Staff may not approve the deletion of an account they stopped. */
    public const string OWN_STOP = 'own_stop';
    public const string DAILY_LIMIT = 'daily_limit';

    /**
     * Ready to delete, the longest waiting first. `last_code` is why the last approval was stopped.
     *
     * @return list<array{service_id: string, domain: string, plan: string, server: string, ended_at: \DateTimeImmutable, kept_until: \DateTimeImmutable, noticed_at: \DateTimeImmutable, backup_on: ?\DateTimeImmutable, last_code: ?string, own_stop: bool}>
     */
    public function ready(string $staffId, \DateTimeImmutable $now, int $limit): array;

    /** How many were approved since then, also those that a hold made void. */
    public function approvedSince(\DateTimeImmutable $from): int;

    /**
     * All of them or none, in one transaction that reads each again.
     *
     * @param non-empty-list<string> $serviceIds
     * @param \DateTimeImmutable $dayStart from when the company's daily limit counts
     * @return self::DONE|self::CHANGED|self::OWN_STOP|self::DAILY_LIMIT
     */
    public function approve(array $serviceIds, string $staffId, \DateTimeImmutable $now, \DateTimeImmutable $dayStart, int $perDay): string;

    /**
     * Approved, sent, and those deleted lately, the newest first.
     *
     * @return list<array{domain: string, state: string, approved_at: \DateTimeImmutable, approved_by: ?string, changed_at: \DateTimeImmutable}>
     */
    public function recent(int $limit): array;

    /**
     * Servers with accounts that are, or will soon be, ready to delete, and whose backups were not read since then.
     *
     * @return list<string>
     */
    public function backupsToRead(\DateTimeImmutable $now, \DateTimeImmutable $readBefore): array;

    /** @param array<string, \DateTimeImmutable>|null $byUser the newest backup of each account, null when the server gave no answer */
    public function backupsRead(string $serverId, ?array $byUser, \DateTimeImmutable $now): void;

    /**
     * The one the server was asked to delete and that is not known to be gone.
     *
     * @phpstan-impure
     */
    public function sent(): ?HostingDeletion;

    /**
     * Whether a deletion was stopped for staff since then.
     *
     * @phpstan-impure
     */
    public function stoppedSince(\DateTimeImmutable $from): bool;

    /**
     * The oldest approval.
     *
     * @phpstan-impure
     */
    public function next(): ?HostingDeletion;

    /** HO-86: reads every condition again; an approval that no longer holds becomes void. */
    public function stillDue(string $id, \DateTimeImmutable $now): bool;

    /** The same, and stores that the server is asked now. Only a true answer allows the call. */
    public function send(string $id, \DateTimeImmutable $backupOn, \DateTimeImmutable $now): bool;

    public function needsStaff(string $id, string $code, \DateTimeImmutable $now): bool;

    /** HO-91: closes the service for good, frees its domain and removes its readings. @param (\Closure(): void)|null $email written in the same transaction */
    public function deleted(string $id, \DateTimeImmutable $now, ?\Closure $email): bool;
}
