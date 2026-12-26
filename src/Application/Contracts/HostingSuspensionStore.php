<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\HostingStateFacts;
use PaxofiCloud\Application\Hosting\HostingSync;
use PaxofiCloud\Domain\Hosting\StopCause;

/**
 * Why hosting services are off, and which are due to be (THREAT-MODEL-HOSTING.md
 * HO-50 to HO-53, HO-55, HO-56). A reason is opened or closed here first; the
 * worker then makes the server match (HO-64).
 */
interface HostingSuspensionStore
{
    public const string BILLING = 'billing';
    public const string DONE = 'done';
    public const string NOT_FOUND = 'not_found';
    /** Stopped, lifted or given already. */
    public const string ALREADY = 'already';
    /** No renewal invoice that can still be paid. */
    public const string NOTHING_DUE = 'nothing_due';

    /**
     * Running services that are due to be stopped: unpaid for 3 days with no
     * payment under way and a reminder at least 2 days old, or not renewed
     * and over.
     *
     * @return list<string> service IDs
     */
    public function due(\DateTimeImmutable $now): array;

    /**
     * Opens the billing reason if, read again with the service locked, it is still due.
     */
    public function open(string $serviceId, \DateTimeImmutable $now): bool;

    /** The same check just before the server is told; when it no longer holds, the reason is withdrawn. */
    public function stillDue(string $serviceId, \DateTimeImmutable $now): bool;

    /**
     * For the brake (HO-51): services stopped for billing since then, without those on a released list,
     * and how many were running then.
     *
     * @return array{stopped: int, running: int}
     */
    public function countsSince(\DateTimeImmutable $since): array;

    /** @return list<string> services on a list that staff released since then */
    public function releasedSince(\DateTimeImmutable $since): array;

    public function heldOn(string $day): bool;

    /** @param non-empty-list<string> $serviceIds */
    public function hold(string $day, array $serviceIds, int $wanted, int $running, \DateTimeImmutable $now): void;

    /** @return array{day: string, wanted: int, running: int, services: list<array{domain: string, paid_until: \DateTimeImmutable}>}|null the newest list since that day, unless it was released */
    public function waitingHold(string $sinceDay): ?array;

    /** @return int|null how many services are on the list, or null when there is no such list waiting */
    public function release(string $day, string $staffId, \DateTimeImmutable $now): ?int;

    /**
     * The next service to make the server match: those staff stopped first, then those to bring back.
     *
     * @phpstan-impure
     */
    public function nextSync(\DateTimeImmutable $now): ?HostingSync;

    /**
     * Records what the server was seen to have. When the reasons changed meanwhile, the service stays
     * due and nothing is emailed. True when the service changed state and matches.
     *
     * @param (\Closure(): void)|null $email queued in the same transaction
     * @param bool $tellsStop the email says that staff stopped it, which is sent even when it was suspended already
     */
    public function settled(string $serviceId, bool $suspended, \DateTimeImmutable $now, ?\Closure $email, bool $tellsStop = false): bool;

    /** @param string|null $code why it did not work; counted as a try only when $counts */
    public function postpone(string $serviceId, \DateTimeImmutable $until, ?string $code, bool $counts): void;

    /**
     * Suspended services that are over: 30 days after the due date with no invoice left to pay, or not renewed.
     *
     * @return list<string> service IDs
     */
    public function toEnd(\DateTimeImmutable $now, int $limit): array;

    /** @param (\Closure(): void)|null $email queued in the same transaction */
    public function end(string $serviceId, \DateTimeImmutable $now, ?\Closure $email): bool;

    /** @return list<string> services not renewed that end within a week and whose customer was not told */
    public function toWarn(\DateTimeImmutable $now, int $limit): array;

    /** @param (\Closure(): void)|null $email queued in the same transaction */
    public function warned(string $serviceId, \DateTimeImmutable $termEnd, \DateTimeImmutable $now, ?\Closure $email): bool;

    public function facts(string $serviceId): ?HostingStateFacts;

    /**
     * HO-54, HO-70: staff stop it, for one reason at a time.
     *
     * @return self::DONE|self::NOT_FOUND|self::ALREADY
     */
    public function stop(string $serviceId, StopCause $cause, string $note, string $staffId, \DateTimeImmutable $now): string;

    /**
     * Closes the stop by staff. An unpaid invoice keeps it suspended.
     *
     * @return self::DONE|self::NOT_FOUND|self::ALREADY
     */
    public function lift(string $serviceId, string $note, string $staffId, \DateTimeImmutable $now): string;

    /**
     * HO-54, HO-72: more time to pay the renewal, once per paid period.
     *
     * @param \Closure(bool): void $email queued in the same transaction; true when the hosting runs in that time
     * @return self::DONE|self::NOT_FOUND|self::ALREADY|self::NOTHING_DUE
     */
    public function giveDays(string $serviceId, int $days, string $note, string $staffId, \DateTimeImmutable $now, \Closure $email): string;

    /** HO-56: only while the paid period runs. */
    public function setRenew(string $accountId, string $serviceId, bool $renew, \DateTimeImmutable $now): bool;
}
