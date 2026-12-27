<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\HostingClosure;
use PaxofiCloud\Application\Hosting\HostingRenewal;

/**
 * Ended hosting services whose files are still kept (THREAT-MODEL-HOSTING.md
 * HO-82 to HO-85). HostingSuspensionStore::end() opens one for each service
 * that ends.
 */
interface HostingClosureStore
{
    public const string DONE = 'done';
    public const string NOT_FOUND = 'not_found';
    /** On hold already, or not on hold. */
    public const string ALREADY = 'already';

    public function find(string $accountId, string $serviceId): ?HostingClosure;

    /** Ties the one renewal that can bring the service back to it. False when there is one already or the closure is over. */
    public function comebackAsked(string $closureId, string $renewalId): bool;

    /** Whether this renewal brings back an ended service. */
    public function isComeback(string $renewalId): bool;

    /**
     * Gives an ended service a new period from now, once it is paid, and leaves the server to the worker.
     * Its end, or null when the service is no longer there to bring back.
     */
    public function comeBack(HostingRenewal $renewal, \DateTimeImmutable $now): ?\DateTimeImmutable;

    /** @return list<string> services due for the last warning: not on hold and not coming back */
    public function toNotice(\DateTimeImmutable $now, int $limit): array;

    /** @param \Closure(): void $email queued in the same transaction */
    public function noticed(string $serviceId, \DateTimeImmutable $keptUntil, \DateTimeImmutable $now, \Closure $email): bool;

    /** @return self::DONE|self::NOT_FOUND|self::ALREADY */
    public function hold(string $serviceId, string $note, string $staffId, \DateTimeImmutable $now): string;

    /** @return self::DONE|self::NOT_FOUND|self::ALREADY */
    public function liftHold(string $serviceId, string $note, string $staffId, \DateTimeImmutable $now): string;
}
